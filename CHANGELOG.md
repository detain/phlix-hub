# Changelog

All notable changes to `detain/phlix-hub` are documented here.

This project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Convention (declared 2026-11-10, for future entries): release headings use
`## [<version>] — YYYY-MM-DD` (em dash), and each entry under `[Unreleased]` closes its
heading with ` — YYYY-MM-DD` naming the day the work was written — never a projected
date. Deviations already in the history below are recorded, not rewritten, in the
2026-11-10 hygiene errata entry.

## [Unreleased]

- Dependency-wave absorb + toolchain cures (dep-wave 2026-12-16). The
  `updated libs` carrier (`7ac73447`, lock-only) landed phpstan 2.4.0,
  psalm 6.21.5 and phpunit 12.5.50 with zero companion code; this entry
  covers the absorb across the three new-leg conviction families:
  phpstan (3) — `@phpstan-impure` on `PasswordHasher::verify` (the burn
  call is a deliberate CPU-timing side effect; the pure model made its
  bare call a `resultUnused`), `Narrow::string()` on the TLS handshake
  probe's always-present `protocol` key, and a stronger
  `assertArrayHasKey('0-1', snapshot)` pin replacing two trivially-true
  `assertNotEmpty` re-calls in `MetricsRegistryTest`; psalm src/scripts
  (172) — 123 `#[\Override]` attributes, `ClassMustBeFinal` resolved as
  7 classes final + 30 test seams declared public API via `@api` (their
  test doubles createMock/subclass them, so `final` would break the
  corpus and stripping the seams would rewrite ~170 mock sites), 13
  `InvalidOperand` strict-operands rewrites as explicit float casts
  (hrtime/percentile/throttle/timer math, values unchanged), and the
  `Router` handler params typed `callable(Request, array<string,string>):
  Response|array{...}` so the `__invoke` call site stops arity-flagging
  single-arg closures (psalm 6.21 `TooManyArguments`); psalm tests
  corpus (579) — 588 `#[\Override]` across 253 files plus an explicit
  `\PDOStatement|false` return on the poison-smoke fixture's throwing
  `prepare()` override. PHPUnit 12.5.50 itself is honest-zero for hub:
  no snake_case test names, no `@dataProvider` docblocks (attributes
  already used). phpstan/psalm/phpcs-corpus all re-verified rc0 in the
  CI-faithful venue (PHP_INI_SCAN_DIR minus swoole/ast per leg).
  Simultaneously: web-ui `vite ^8.4.0 → ^8.4.4` (registry latest,
  superseding dependabot #327's target), the `@phlix/contracts`
  `0.5.8`/`@phlix/syncplay` `0.1.7` hoisted nodes re-resolved to the
  tag peels `#v0.5.9`(`a7ec45cc`)/`#v0.1.10`(`c2fbc3e8`) (their lock
  metadata had rotated in the v1.1.0 wave while stale nodes persisted
  through npm's git-dep committish cache), `@phlix/ui` stays pinned at
  the `#v1.1.0` tag, the committed `/app` SPA bundle was regenerated
  deterministically x2 under the new rolldown 1.5.1 toolchain (356→232
  tracked files = pure chunk consolidation; all non-logical renames,
  CSS byte-identical, manifest import/file refs proven self-consistent),
  and `tests/E2E/Mcp` cross-spawn `7.0.6 → 7.1.2` — the lawful ceiling
  under `@modelcontextprotocol/sdk 1.32.2`'s `^7.0.5` (registry 8.0.0
  is out of range; recorded, not forced). `composer` pins needed no
  change (`phlix-shared ^0.60.0` already current in lock) and CI action
  seats were already canonical (checkout v7.0.1 / setup-node v7.2.0 /
  setup-php 2.40.0 pins; hub carries no codeql seats).
  — 2026-12-16

- Re-vendored the web-ui `@phlix/ui` pin `v1.0.3` → `v1.1.0`
  (tarball `refs/tags/v1.1.0.tar.gz`, peel `ad76a8b5`), rebuilt the committed
  `/app` SPA, and migrated the hub shell to the v1.1.0 lazy locale-loader
  surface. The lock diff is the seven-line re-pin shape (`package.json` 1,
  root-echo spec, ui node version/resolved/integrity, and the ui-deps retypes
  `contracts #v0.5.8 → #v0.5.9` + `syncplay #v0.1.7 → #v0.1.10`); the hoisted
  `@phlix/contracts 0.5.8` / `@phlix/syncplay 0.1.7` nodes did NOT re-resolve
  — npm hoist-dedup leaves one copy per version under the shallower requirement
  (identical posture to the server's `a32b9f46`-era re-vendor, and inert here:
  `grep` proves zero direct imports of either package from `web-ui/src` — they
  are ui-internal graph only). v1.1.0 retired the static `LOCALE_MESSAGES`
  barrel export for `loadLocaleMessages` + `LOCALE_CODES` (phlix-ui-shell-009
  chunked locales), which the previously-pinned barrel could not compile
  against, so the shell migrated with it: `src/i18n/index.ts` catalog arms are
  now async loader wrappers (fail-soft English boot, same law as before),
  `src/main.ts` gained an `async boot()` wrapper around the app creation
  (locale resolution and `setHubLocale` stay synchronous pre-boot; the menu
  `t()` capture unchanged), and `messages: await messagesForLocale(bootLocale)`
  is the new wiring shape the hub-umbrella, menu-catalog and i18n-seam pins
  were rotated to in-step. The i18n-seam baseline test adopts the upstream
  `phlix-ui-player-032` r1 M-1 mirror law at v1.1.0 (the loader seam now
  honors an injected `window.__PHLIX__.locale`, so the "omitting messages" arm
  deletes the global around the baseline build and restores it in `finally`).
  M-HUB-12 coordinate stamps rotated `v1.0.3` → `v1.1.0` across the five
  stamped files red-first; the `d.ts` coordinates moved +1 (hubRelay export
  line `16 → 17`, PageHint `30 → 31`) because v1.1.0's hubRelay barrel gained
  the custody-starve pair (`setHubRelayCustodyStarveListener`,
  `isHubRelayCustodyStarved`) — the seam test's exact export-list pin was
  extended accordingly, and the watch-party `indexOf` closing-brace needle was
  made indent-flexible for the async-boot re-indent. Barrel surface
  re-verified against the live install (`PageHint`/`buildHubRelayUrl`/
  `HUB_SYNC_PLAY_PORT`/`safeHref`/`loadLocaleMessages`/`LOCALE_CODES` present,
  `LOCALE_MESSAGES` gone). `vue-tsc --noEmit && vite build` green on node
  24.20.0 (the CI web-ui job's pin); `/app` rebuilt twice byte-identical
  (aggregate md5 `2c9096588f3d41a10b185b565cb87e82`; 200 → 356 tracked files —
  the chunk rehash plus the lazy locale chunks v1.1.0 now code-splits; key
  fingerprints `index.html d6eedfa3…`, `.vite/manifest.json 39397007…`, entry
  `index-2Uqthsss.js d49f0e2d…`). The node test battery is base-vs-head
  SET-EQUAL (246 pass / 5 fail both sides, identical failing names; the five
  reds are pre-existing PHP-drift cross-language tripwires in
  security-settings-page/share-create/watch-party — named-not-chased here,
  their inputs untouched by this commit, and CI never runs `npm test` for the
  web-ui job: it gates on `npm ci` + build + committed-`/app` freshness, which
  this regen satisfies).
  — 2026-12-12

- Refreshed the vendored `@phlix/tokens` palette snapshot
  (`tests/Unit/Http/Controllers/Fixtures/phlix-tokens-palette.json`) to the true
  `v0.2.4` tag (`9b210f98`, package `dist/tokens.json` sha256 `bb195020…`),
  regenerated with `Fixtures/dump-phlix-tokens-palette.php` against a clean tag
  checkout per the vendored-snapshot ritual (finding phlix-tokens-015). The
  regeneration diff is header-only: the committed snapshot was stamped
  `source_sha 43d096f0` / `source_tag v0.2.3` but had been generated from a
  tokens master commit thirty past the `v0.2.3` peel (`describe` resolves
  `v0.2.3-30-g43d096f`, whose nearest tag was still `v0.2.3`), so the TOK-S03
  contrast-matrix value lifts were already vendored — every one of the 159
  served `theme x token` pairs equals the tag-true `v0.2.4` bytes and
  `ThemesController::PAYLOADS` needed zero corrections (verified: a direct
  `v0.2.3`-peel-to-`v0.2.4` package diff moves 17 of the served pairs plus the
  12 new non-served keys, none of which the committed snapshot carried). The
  gate token rotated `@159-b1bf6434` → `@159-bb195020` from measured red in the
  same commit (the provenance lock-step pin is the sole conviction; value and
  pair-count arms stayed green throughout, which is exactly what a zero-value-
  drift re-vendor looks like). No composer leg: the hub carries no
  `detain/phlix-tokens` requirement (`grep -c` of `composer.json` and
  `composer.lock` is 0/0) — the vendored palette is the only tokens surface the
  hub consumes.
  — 2026-12-12
- Bumped the `detain/phlix-shared` pin `^0.59.0` → `^0.60.0` (S-shared-19
  cipher-promote release: `TokenCipherInterface`/`SodiumTokenCipher` land in
  `Phlix\Shared\Security` and `Envelope::classify` in the HTTP kernel, neither
  yet called from hub src; the `composer.lock` diff is proven to carry exactly
  the shared node). The hub's M-32 codec guards rotated from measured reds to
  the kernel's new strict-arm law: off-vocabulary `value_type` now owes an
  `InvalidArgumentException` in both directions, and malformed or beyond-
  ceiling json decode owes a `JsonException` where the retired arms nulled —
  the hub's override reads accept the loud-fail posture the kernel discloses,
  and the strict legs pin the measured corpus (88 encode / 84 decode off-
  vocab rejections, 9 silent-null-to-rejection json docs, depth ceiling 512).
  — 2026-12-11
- Hardened buffered relay-proxy replies: an upstream `Content-Type` now passes
  only under an explicit allow-list (JSON, octet-stream, plain, `text/vtt`,
  HLS mpegurl, and the `video/`, `audio/`, `image/` families with `image/svg`
  carved out as scriptable); everything else is relabeled
  `text/plain; charset=utf-8` with the body bytes untouched, closing the
  same-origin HTML execution path through proxied responses. `Set-Cookie`,
  `WWW-Authenticate` and `Proxy-Authenticate` are now stripped from relayed
  replies alongside the hop-by-hop set, so upstream credentials and auth
  challenges can no longer ride the hub's origin. The forwarded
  `X-Forwarded-For` sent to servers now carries the trusted-proxy-resolved
  client IP (`Request::getTrustedClientIp()`) instead of the raw socket peer,
  so behind a loopback-terminating proxy the server sees the real client
  rather than `127.0.0.1`, while untrusted peers still cannot forge the chain.
  Residual for a follow-up step: the streaming path
  (`ConnectionResponseSink::STRIPPED_HEADERS`) still copies reply headers
  with the smaller hop-by-hop-only set and no `Content-Type` allow-list;
  it serves `/hls`, `/dash` and `/media/{id}/stream` GETs only.


### Fixed
- Coroutine-safe Arr transport injection: the hub's effective-config factory
  rebuild in `RequestManager::effectiveArrFactory()` dropped any transport,
  and the stale S425 adjudication in `HubServicesProvider` rested on a false
  premise (`start.php` enables the CURATED `SwooleRuntime::resolveHookFlags()`
  mask, which excludes the curl hooks) — so every live-resolver auto-approval
  paid a blocking-curl worker STALL. New hub-local
  `Phlix\Hub\Common\Http\CoroutineArrTransport` (Swoole\Coroutine\Http\Client,
  coroutine-native regardless of hook flags; always-verified TLS with pinned
  host name, real-file CA bundle only; fail-closed `allow_insecure`; no
  redirects) is registered as a memoized container entry and injected into
  BOTH the boot `ArrClientFactory` and the `RequestManager` rebuild seam
  (new optional `arrTransport` constructor parameter). Degraded no-swoole
  hosts now fail loud before any socket; the approval stays best-effort
  (row pending + warning), never a silent stall. The superseded S425
  adjudication block was rewritten with the corrected law. No new wire
  error codes.


- hub: capped the per-worker realpath() memo at STATIC_FILE_MEMO_MAX with the same clear-on-overflow posture as the stat memo — a flood of distinct 404 candidate paths no longer grows the hit+miss map without limit in a resident worker (phlix-hub-edge-003; the memo is now a class property so the resident bound is unit-pinned).


- Security (requests): `GET /api/v1/me/requests?status=available` is now scoped to the authenticated member — previously the arm dialed the unscoped fulfilled-requests queue and leaked every other member's requested titles. `RequestManager::listAvailableRequests()` gained an optional user-id scope mirroring `listPendingRequests()`; the admin queue (`GET /api/v1/admin/requests?status=available`) keeps its deliberate unscoped view (S-hub-edge-04).


- Boot DB-ceiling probe now reads `max_connections` THROUGH the admission-gated `config/database.php` (the credential policy runs first, so a production posture without `PHLIX_HUB_ALLOW_DEFAULT_DB_PASSWORD` abstains instead of dialing the published `phlix_hub`/`phlix_hub` pair), opens no private `mysqli` handle of its own (AGENTS.md DB convention: Workerman\MySQL\Connection only), and the old warn-only report became an admission law: worst-case demand (workers x 3 names x pool) above `max_connections - DB_CEILING_RESERVE` (default 10) CLAMPS `DB_POOL_SIZE` to the measured headroom — binding through the env channel each worker's lazy config include reads — or refuses boot with a one-line STDERR diagnosis when not even a one-connection pool fits. [phlix-hub-edge-005, phlix-hub-edge-032]


### Fixed
- Edge-controller error frames now carry a registered machine-readable code on the
  `code` channel: heartbeat `Bad Request` arms (parse + library-list violation) →
  `invalid_payload`; hub/admin settings `Invalid payload` → `invalid_payload` and
  `Validation failed` → `validation_failed`; admin updates `Validation failed`
  wrong-type arm → `validation_failed`. All codes pre-exist in the @phlix/contracts
  registry (v0.5.5 fixture) — no new wire vocabulary; the `code` key is additive so
  existing consumers reading `error`/`errors` keep working byte-identically.
- `ServerController::heartbeat()`, `SubdomainController` (allocate auth/404,
  refresh-cert 501, revoke auth) and `RelayController` signpost no longer echo raw
  exception text in client-facing wire fields: each catch arm returns a constant
  wire message and threads the exception detail to the operator log (HTTP channel),
  matching the `HubRestartController` Throwable exemplar. Visible behavior change
  where an exception message previously leaked (e.g. the 404 `message` now says
  `Server not found.` instead of `Server {id} not found`).
- Report-only disposition: the six restart-arm tokens in `HubRestartController`
  stay code-less per the in-repo spec ruling (openapi restart-500 schema is closed,
  `additionalProperties: false`); promoting them requires a contracts registry row +
  release cascade — prerequisite outside this step.


- hub: RateLimiter at-cap eviction is now observable-behavior different under load — inserting a brand-new key into a full map first reclaims the fully-expired head run via an amortized O(1) sweep over a reset_at-ordered bucket map (replacing two full O(cap) scans per insert), and if every bucket is still live the victim is the LEAST-RECENTLY-HIT bucket via a recency index, never the soonest-resetting one — a fresh-key flood can no longer evict a victim bucket whose window has nearly elapsed (phlix-hub-edge-010, phlix-hub-edge-028; S-hub-edge-08).


- Router dispatch now scans only the candidate pattern set for the request path (first-segment buckets + wildcard arm, registration order preserved) instead of the full table, and OPTIONS preflight matching shares it; class-string handlers are now resolved to one instance per router (per worker) instead of re-instantiated per request. Match outcomes are pinned identical to the legacy full-table scan across the full route manifest corpus. [phlix-hub-edge-011, phlix-hub-edge-031]


- hub: Request::getTrustedClientIp()'s default arm no longer constructs a fresh TrustedProxyResolver per call — it resolves TrustedProxyResolver::shared(), one memoized instance per worker; the memo rebuilds when the TRUSTED_PROXIES environment value differs from the snapshot taken at build time (deployment changes env only at boot; mid-process test suites keep per-call semantics), and resetShared() is the explicit injectable seam (phlix-hub-edge-013; S-hub-edge-11).
- hub: TrustedProxyResolver gains a public isTrustedPeer(string): bool gate (sanitize + validateIp belt + the existing range match), the single authority for "may this direct peer's forwarding headers be consulted at all" (phlix-hub-edge-041; S-hub-edge-11).
- hub: Request gains getTrustedForwardedProto() — returns the X-Forwarded-Proto header only when the shared resolver trusts $remoteIp as a direct peer, null otherwise (null = no evidence of TLS termination) (phlix-hub-edge-041; S-hub-edge-11).
- hub: HSTS eligibility now passes through the trusted-proxy gate — Application::hstsEligibleFromForwardedProto() gained a second, nullable $peerIp parameter and returns false for any non-empty proto asserted by an untrusted direct peer; the onMessage closure wires $connection->getRemoteIp() (?: '0.0.0.0' fail-closed coercion) into it, pinned verbatim by the wiring test (phlix-hub-edge-041; S-hub-edge-11).
- hub: the cookie-auth scheme decision is gated the same way — AuthController::classifyRequest() consults getTrustedForwardedProto() instead of the raw header, so a forged x-forwarded-proto: https from a direct non-proxy peer can no longer mint Secure+session cookies on a plaintext connection; the peer-agnostic localhost-Host leg is untouched (phlix-hub-edge-041; S-hub-edge-11).
- hub: cookie-surface test helpers now model a real TLS front (trusted loopback peer + X-Forwarded-For carrying 203.0.113.7) instead of a bare forged header, plus new red-first pins: forged-proto-from-untrusted-peer carries no cookies, HSTS seam peer-arms matrix, shared-resolver identity + env-keyed rebuild + reset seam, getTrustedForwardedProto trust arms, and a source pin that Request.php never news a resolver (phlix-hub-edge-013, phlix-hub-edge-041; S-hub-edge-11).


- Performance (auth hot path): `DbRateLimiter::hit()` no longer runs the expired-row `DELETE ... LIMIT` sweep inline on every login/signup attempt — the bounded reclaim moved to a maintenance tick (`DEFAULT_SWEEP_INTERVAL_SECONDS = 60`, armed on the count=1 maintenance worker beside the IdleReaper/ServerReaper/federation reapers via `HubServicesProvider::startDbMaintenanceTimers()`; one timer is table-wide, so login/MCP/signup rows all get reclaimed). The request path keeps exactly its upsert + read-back (statement-shape pinned); a row can now be briefly visible past `reset_at` before the tick reaps it, and the next `hit()` restarts the window over it — same admission semantics, no more write-amplification in the auth path (phlix-hub-edge-016).


- **HTTP header-phase idle guard (slow-loris cure) — S-hub-edge-15.** Every HTTP
  worker connection now arms a one-shot deadline at TCP-accept through the new
  `src/Http/HeaderPhaseGuard.php` (the `InboundHandshakeGuard` family's TIME-domain
  twin of the M-HUB-30 size cap): a client that trickles headers or falls silent
  after connect is force-closed at the window with ONE WARN line
  (`reason=header_phase_timeout`, transport counters only — never payload), instead
  of holding a worker slot and the vendor reassembly buffer indefinitely. The first
  complete request dispatch cancels the deadline, so keep-alive idle between
  requests and every successful client are byte-identical (wire law: no close
  codes, no envelopes, zero new error codes); `onClose` is a belt.
  Knob `HUB_HTTP_HEADER_TIMEOUT_SECONDS` (`config/server.php`
  `http_header_timeout_seconds`, default 30.0 — family value; `0` = off, negative
  falls back to default), documented in the README Configuration reference
  (env-vocabulary parity) with a law note beside the M-HUB-30 cap block.
  New suite `tests/Unit/Http/HeaderPhaseGuardTest.php` (16 tests) pins the full
  lifecycle — scripted silent close, redaction field-set pin, cancel/identity
  inertness, double-fire, closing-status silence, contained close/log throws,
  off-switch, boundary table, arm-failure degrade — plus the acceptance
  half-request executed end-to-end on a real socket pair (partial head written,
  deadline fired, socket proven destroyed at kernel level) and its
  cancel-before-fire counterpart. Blessed into
  `scripts/parallel/test-durations.json` (0.058 s measured).
  Findings: phlix-hub-edge-017.


### Changed — request approval idempotency: the hub now banks the accepted arr item id and distinguishes refused adds from transport-deaf ones (migration 067_requests_arr_dedup) (S-hub-edge-16)
- Approving a request now persists the Radarr/Sonarr item id returned by the accepted add
  (`requests.arr_item_id`, migration 067) and re-approving a row that already carries an id is a
  no-op that dials the arr backend zero times — the duplicate-approval window between a
  successful add and a later state write is closed.
- An add whose answer the hub could not read (raw transport death with no HTTP status) now banks
  the row in the new `unknown` state instead of reverting it to `pending`; a definite refusal
  (an HTTP answer) still reverts to `pending` exactly as before. Banked rows stay frozen for
  admin review: re-approve and reject answer 409, and the availability sweep never touches them.
- Request row JSON now carries the additive nullable `arr_item_id` field.
- fix1 (review r1 MINOR): the undecodable-2xx classifier leg (add accepted, item id unreadable -> lands approved
  without a dedup key, no revert, no unknown bank) gained its single-leg test pin (mutation-proven teeth):
  Applied result, exactly the pending->approved claim, no persist statement, empty warning/error channels,
  and the exact 'Radarr addMovie accepted with an unreadable body' info witness (capture logger gained the
  info channel).


- Test hardening (no behavior change): `tests/Support/StubArrTransport.php`
  now answers the Sonarr series arms (`GET /api/v3/series` → empty listing,
  `POST /api/v3/series` → 201, plus a `failAddSeries` 500 arm and
  `addSeriesCalled()`), closing finding phlix-hub-edge-021 — before this the
  stub covered only the three movie-approval calls and every series request
  fell into the `{}` catch-all. `tests/Unit/Requests/RequestManagerTest.php`
  gained the end-to-end Sonarr approval pins: the Applied arm dialing exactly
  profile-probe → listing → add in order with the wire body pinned
  (`tvdbId`, `qualityProfileId`, `rootFolderPath`, `monitored`,
  `addOptions`), the claim-then-revert mirror on a failed add (three
  statements, exactly one POST, the one `Sonarr addSeries failed` warning
  named), and the profile-guard symmetry pair — with an intentionally-absent
  quality profile both the movie arm and its series twin silently refuse:
  Failed, reverted, folder probe and add never dialed, zero warnings
  (S-hub-edge-19).


- Alexa cert-chain fetch moved to async transport: `CurlCertChainFetcher::startFetch()` (workerman/http-client, strict TLS, single-shot latch) with cold-cache deferral answered as a 429 + jittered Retry-After (S91 retry semantics) instead of a blocking https call on the worker; verified-chain cache kept, refresh jittered (new `cacheJitterSeconds` seam), CACHE_CAPACITY eviction and failures-never-cached invariants unchanged [phlix-hub-edge-022]


- Signup domain rejections (400 `validation_failed`) now answer with one constant user-visible sentence; the specific reason (taken username, taken email, input-policy miss) rides log-side on the `auth` channel only — a prober can no longer learn which identity already has an account from the signup response (closes the account-enumeration oracle, S-hub-edge-21 / phlix-hub-edge-024).


- Security/consistency (phlix-hub-edge-025, low): uniform byte-identical 404 on `/me` object surfaces. The delete/rename (`ServerManageController`), detail (`ServerDetailController`), relay-token mint (`ClientRelayTokenController`), and get/delete (`RequestController`) arms previously answered unknown ids with 404 and foreign-owned ids with a distinguishable 403 — an existence oracle over server/request UUIDs for any authenticated member. All six surfaces now fold both cases into the same 404 frame (`server.not_found` / `request_not_found`), adopting the `ServerProxyController` M-HUB-27 law; `relay_token.mint` permission-denied auditing for known-foreign probes is retained and stays wire-invisible. No contracts registry change: `server.not_owned` and `not_request_owner` remain registered (openapi `Error.code` enum byte-pinned 205 codes) but no longer emitted by hub; openapi 403 response blocks for the six operations removed and the orphaned `NotServerOwner` component deleted; the `HttpEnvelopeAdoptionTest` rest-sweep bare-frame census re-derived from grep (27 → 23 sites; the old hand-sum under-counted `server.not_found` by one even pre-change). Per-surface differential pins added: foreign-uuid response is byte-identical to unknown-uuid response (status + body). Admin approve/deny surfaces unaffected. Note for the contracts cite-currency wave (WAVE-3 CONTRACTS-01): errors.ts cite coords for `server.not_owned`/`not_request_owner` in these hub files now point at removed emission sites — re-anchor there, not here.
- Fix round 1 (review majors): the same uniform-404 law extended to the remaining /me object surfaces that r1 left out — share create now answers the `server.not_found` 404 frame for unknown AND foreign-owned servers (`not_server_owner` stays registered, no longer emitted here), share delete/patch fold their `not_share_owner` 403 into the byte-identical `share_not_found` 404, and invite-link create/delete fold `not_server_owner`/`not_link_owner` into the `server.not_found`/`invite_link_not_found` 404s. The capability-scoped `{token}/redeem` surface is deliberately unchanged. Handler layer still distinguishes the internal cases (library/handler tests stay truthful); folds are wire-layer only, with per-surface differential pins asserting foreign-id responses byte-equal unknown-id responses. The openapi spec already declared no 403 on these operations, so no spec rows moved; `Application.php` relay-token mount comment updated to the uniform-404 law.
- Fix round 2 (review r2 major): rotated the five MemberErrorProseTest dataset rows that still asserted the pre-fold 403 wire frames after fix1 landed — the prose harness now pins the folded 404s (share create and invite create → `server.not_found`, share delete/rename → `share_not_found`, invite delete → `invite_link_not_found`), with a wireStatus() helper documenting the fold mapping and the capability-scoped redeem rows deliberately untouched; targeted gate went 57 tests/5 failures → 57 tests/0 failures.


| S-hub-edge-27 | Fixed | auth_token_sessions cleanup (migration 068): the redundant standalone `idx_ats_user` is dropped — user-scoped reads ride the `idx_ats_user_status`/`idx_ats_user_status_last` composites (the FK keeps its leftmost-prefix index) — and `auth_refresh_grants.jti` is widened CHAR(32) to VARCHAR(64), the width 047 already declares for the revoked-token ledger, so the hub reads its two refresh ledgers with one shape. Both legs ride guarded information_schema probes replay-safe in every direction; the pre-cleanup shape stays fully migratable and the healthy shape no-ops (067 was taken by S-hub-edge-16 mid-lane — renumbered 068 in the origin replay; landed as ea994c6b atop 6b2d9cc0). |


- The `relay_sessions` retention prune that rides the stale-session reaper tick
  is now a configurable window instead of a hardcoded seven days. The reaper
  default re-grounds to a conservative keep-90-days policy (recording closed
  relay-session rows for ninety days before batched deletion), overridable per
  deployment via `HUB_RELAY_SESSION_RETENTION_DAYS` surfaced as
  `config/server.php['relay_session_retention_days']` and threaded through the
  DI factory into `RelaySessionManager`. The config file stays a raw forwarder
  (any numeric env value passes verbatim, zero/negative included); the consumer
  clamps through the estate's shared `ServerReaper::normalizeRetentionDays`
  rule — non-positive falls back to the shipped default, oversized values cap
  at the shared 36500-day ceiling — and logs a warning naming the rejected
  value and the effective window. An explicit `reapStaleSessions()` second
  argument still wins over the instance window (also clamped). Deletion shape
  is unchanged: bounded batches of expired CLOSED rows keyed on migration 057's
  `closed_at` index; OPEN sessions (`closed_at IS NULL`) are never touched.
  Owner policy row: window length and delete-vs-archive were the two open
  decisions — this ships delete-not-archive with the window as a config flip,
  so the owner's final choice lands as an env change, not a code change.


- Migrations guard (phlix-hub-edge-039): `MigrationFileTest` now polices index names — every created index/constraint name must be table-scoped (`idx_<table>_<cols>`, `uq_<table>_<cols>` and the family prefixes); the early generic names (`idx_owner` x2, `idx_status` x2, `idx_user`, `idx_collaborator`, `idx_event` in 009/010/011/028/029) ride a closed enumerated grandfather list with a pinned census of 7 that moves only when a cleanup migration renames a legacy index forward. New migrations creating a bare single-word index name fail the suite; stale allow-list entries fail too (both directions mutation-proven).


- feat(hub): operator hardening checklist + consolidated boot-posture advisory (docs/operator-hardening.md records bind table, four TLS trios + require_tls mandates, signups close options, JWT secrets posture, edge-15/edge-29 timing rows, journalctl read-back; a single stderr BOOT-POSTURE line is emitted once in the master process at boot when binds, plaintext listener surfaces, or the signup door sit in default posture, beside the RateLimiter::multiWorkerNotice() precedent — advisory by construction, no listener gated or reconfigured; pure class src/Runtime/BootPosture.php with WARNING_TOKEN 'BOOT-POSTURE', openItems()/warning(), missing-keys-read-open defaults; emission wired in Application::boot(); config/server.php and config/auth.php gain comment-only pointer lines; tests/Unit/Runtime/BootPostureTest.php 6 tests/29 assertions blessed into scripts/parallel/test-durations.json same-commit at 0.003; disclosed pre-existing AlexaAsyncCertChainFetcherTest bless debt verified outside this step) [S-hub-edge-34]

### fix1 (r1 MINOR) — VERIFIED-CURED, zero writes this round
The sole r1 MINOR (docs/operator-hardening.md:37 phantom port `:8801` for the HTTP front door) is already cured on GitHub origin/master by chain-head `cdf2365927e7a382299cf61cb0ddbb1d2a22e987` — subject 'docs(hub): correct boot-posture doc coordinates and mechanism attribution [S-hub-edge-34 r2 fix]', docs-only (1 file, +10/−4), authored atop carrier 1be94047 (merge-base --is-ancestor proven; §3d Haiku trailer per AGENT-RULES.md:85 disk rulebook, matching the carrier). Line 37 now reads 'HTTP front door — the single listener, on HUB_PORT default :8800' (truth: config/server.php:9 `$envInt('HUB_PORT', 8800)`, sole HTTP port — reviewer's own coordinate citation). `git grep 8801` at tip: zero hits. The commit additionally folds two precision corrections (JWT refusal attribution start.php-pre-flight vs container-build MissingJwtSecretException; boot-env-vs-live-row note on the signups item) — both verified true against landed code (Application.php:2667 emit site, src/Runtime/BootPosture.php).
Provenance (honest): this fixer seat found the cure already landed when it woke (twin-cure class; between the r1 verdict, which recorded tip b716da69, and this dispatch). No duplicate commit authored — count-once law. Fix-round verification performed by this seat: detached gate worktree at cdf23659 in own clone (vendor cp -a, removed after), `vendor/bin/phpunit --no-coverage tests/Unit/Runtime < /dev/null` → RC=0, 47 tests / 180 assertions / 1 sanctioned CoroutineHooks swoole-present skip (doc-guard needle at BootPostureTest.php:55 checks only 'docs/operator-hardening.md' presence — unaffected by the doc edit; zero 8801 needles anywhere). INFO rows untouched per brief: Alexa bless-debt row NOT modified; shared-tree staleness is the orchestrator pointer-sync row. Self-verify pre-reply: cat-file -t cdf23659 = commit; ls-remote master == cdf23659 (tip at check).


### Fixed / Changed
- `POST /api/v1/me/requests` now admits `poster_url` only as a valid absolute
  http(s) URL of at most 500 characters (the `requests.poster_url`
  VARCHAR(500) column truth, migrations/011). Values that are not URL-shaped,
  carry a non-web scheme (`data:`, `javascript:`, `ftp:`, `file:` …), or exceed
  the character cap now refuse with a flat 400 `{error, code, message}` frame
  riding the already-registered `invalid_url` code — previously any string was
  stored verbatim and oversized values truncated or errored at the database
  depending on strict mode. **Behavior change disclosed:** clients that sent
  such values receive 400 instead of a silent 201-with-truncation. Admitted
  values are stored verbatim (admission never mutates); non-string values keep
  the pre-existing null coercion. Admission runs before the create-budget is
  spent and before any queue read. `openapi.yaml` gains `maxLength: 500` and
  the `invalid_url` entry on the operation's 400.
- fix1 (r1 MINOR-1): test-only — added
  `testMalformedWebSchemePosterUrlsConvictTheShapeArmAlone` as the unique
  conviction pin for the filter_var shape arm (space-in-host and raw
  non-ASCII path witnesses: pass the cap + allowlist arms, fail only
  shape; mutation M1 arm-stripped now fails exactly that test), and
  corrected the section comment attribution (bare prose → missing-scheme
  arm; single-slash `data:` → allowlist arm). Admission logic unchanged.


### Changed
- `src/Requests/RequestManager.php`, `src/Common/Container/Providers/HubServicesProvider.php`,
  `config/server.php` (phlix-hub-edge-046): Radarr/Sonarr add-targets (root folder and quality
  profile) are now explicit configuration instead of silent invention. Four new hub-local boot
  knobs — `HUB_SONARR_ROOT_FOLDER`, `HUB_SONARR_PROFILE_ID`, `HUB_RADARR_ROOT_FOLDER`,
  `HUB_RADARR_PROFILE_ID` — thread through `config/server.php` and the effective-arr-config
  resolver into approvals. A configured root folder or profile id is used VERBATIM: the
  existing-library listing (`getMovies()`/`getSeries()`) and the quality-profile listing are
  never dialed when the value is configured (call-count pins). Every fallback now logs a
  NOTICE naming itself and its config key: `inferred-path` (folder inferred from the existing
  library), `first-advertised-profile` (first advertised quality profile), and
  `documented-default` (`DEFAULT_RADARR_ROOT_FOLDER` `/movies`, `DEFAULT_SONARR_ROOT_FOLDER`
  `/tv`, `DEFAULT_QUALITY_PROFILE_ID` `1` — the previously hard-coded literals, now named and
  documented consts). Zero/negative profile ids and empty-string folders are treated as not
  configured; the empty-advertised-profiles silent refusal and the historical profile-before-
  folder resolution order are preserved.
- Leg choice: the admin-settings surface (new `server.arr.*.root_folder`/`quality_profile_id`
  keys in `HubSettingsRepository`) was HELD pending its phlix-shared schema-registration duty;
  the hub-local boot-config/env leg is what shipped. Client-facing config crossing into
  phlix-shared's `ArrClientFactory` is curated to the factory's own `url`/`api_key`/`enabled`
  vocabulary (`clientFacingArrConfig()`); hub-side preferences never leak into the shared
  client layer.
- Tests: new `tests/Unit/Requests/RequestManagerArrPreferencesTest.php` (10 pins: verbatim-
  configured zero-dial approvals both providers, probe-only arms, named-fallback notices,
  boot-only posture, inferred-path arm, junk-id/empty-folder rejection, silent empty-profile
  refusal, configured-profile survives empty advertised list), new
  `tests/Unit/Common/Container/Providers/HubServicesProviderArrPreferencesWiringTest.php`
  (env-knob threading through `config/server.php` + provider forwarding pins), new
  `tests/Support/EmptyProfileArrTransport.php`; `RequestManagerTest.php` HUB-S47 pins updated
  for the configured-verbatim signatures plus const pins.


### Fixed
- `src/Http/ConnectionResponseSink.php` (phlix-hub-edge-051): stale drain wakes on
  a replaced stream can no longer re-arm back-pressure interest. The `onBufferFull`
  / `onBufferDrain` hooks installed by `head()` now run a cand-identity assertion
  (the repo's TunnelManager carrier-check family) against a process-wide
  `WeakMap<TcpConnection, ConnectionResponseSink>` ownership registry before doing
  anything: a wake queued for a sink that was closed or superseded on that
  connection is a no-op, and `detach()` is identity-gated so a late repeat detach
  after replacement never clears the NEW occupant's hooks. Both `body()` death
  paths (send-failure and the 30 s drain-timeout give-up) now cancel their
  drain interest at the moment of close instead of leaving the closures installed
  on the live keep-alive socket. Four regression pins added to
  `tests/Unit/Http/ConnectionResponseSinkTest.php` (hook-cancel-on-send-failure,
  hook-cancel-on-drain-timeout, the acceptance stale-wake-after-replacement pin
  observing the dead sink's resume `Channel::length()`, and the superseded-sink
  cannot-clobber-new-occupant pin).


### Test [S-hub-edge-41] — invite default-expiry real-file pins — 2026-12-01

- New suite `tests/Unit/Config/InviteDefaultExpiryConfigTest.php` (finding
  phlix-hub-edge-052) requires the REAL `config/invite.php` — no eval'd
  fixture — and pins the shipped 604800 literal, the
  `HUB_INVITE_DEFAULT_EXPIRY` env arms (override, documented 0 =
  never-expire, non-numeric junk fallback), and the full live chain
  config → `HubSettingsResolvers::int` → `InviteLinkController` create with
  `expires_in` omitted, plus a static pin that `HubServicesProvider`
  requires the real file and wires the exact allow-listed key. Closes the
  synthetic-resolver gap in `InviteExpirySettingTest` and the fabricated
  inline invite.php fixture in `AdminSettingsRoutesTest`, which never
  reddened on real-file changes. Mutation check: `config/invite.php`
  default 604800 → 123456 reddened exactly 3 legs (shipped-default config
  pin, shipped-default resolver-chain leg, junk-env fallback); file
  restored byte-identical. `--filter 'InviteExpiry|Invite'` green (101T).
  New file blessed into `scripts/parallel/test-durations.json`
  (0.01, serial-junit measured).
  (F-hub fold-repair row — bank lost to the exec-era wipe; rebuilt from
  carrier 3005e4b4 under audit-G023.)


### Test [S-hub-edge-42] — MetricsController wire-shape pins — 2026-12-01

- New `tests/Unit/Http/Controllers/Stats/MetricsControllerWireTest.php`:
  byte-exact envelope pins for all four metrics endpoints — snapshot label
  map, history bucket-list shape, connections null fields riding as JSON
  null, route labels with unescaped slashes (JSON_UNESCAPED_SLASHES
  framing), compact-no-whitespace body grammar, success+data envelope
  order, Content-Type application/json + Cache-Control no-store header
  pair, data passthrough unaltered, and the silent-fallback arm on
  malformed params (defaults forwarded, 200, no error/code keys).
  Follow-up finding rows (plan wording false-to-code; src untouched,
  tests-only per step): the plan's 400-on-bad-params arm does not exist —
  hub `MetricsController` has no 4xx path, `parseInt` falls back to
  defaults silently, law characterized by
  `MetricsControllerParamSourceCharacterizationTest`; auth/quota arms are
  middleware-owned per openapi `x-phlix-middleware`. And
  `MetricsController::connections()`' docblock advertises an {id,kind,...}
  subset while the repository emits 12-key connection_id/session_id/
  media_item_id rows — stale prose; the wire test pins the real shape.
  r1: PSR-12 format of the six multi-line assertSame calls.
  `test-durations.json` single-row bless for the new file (0.010s,
  per-file junit measured pre-bless).
  (F-hub fold-repair row — bank lost to the exec-era wipe; rebuilt from
  carriers 665b0374 + f29f84ab under audit-G023.)


### Fixed
- `tests/Unit/Http/ConnectionResponseSinkThrottleLoadTest.php` (phlix-hub-edge-054):
  the throttle LOAD test is now TWO-SIDED like `CoroutineHooksTest`. Previously a
  bare class-level `markTestSkipped('ext-swoole is required…')` meant a job on a
  host without ext-swoole proved NOTHING about the throttle law. Now: the swoole
  guard moved into a per-arm `requireSchedulerArm()` whose skip names the
  degraded arm as this file's other side, and the new
  `testDegradedPacingBlocksTheProcessAndStillKeepsTheCap()` (self-skips only
  where the extension is loaded, pointing at the scheduler arm) pins the
  no-swoole behavior: the cap is still realised on a real clock — every byte
  arrives, the observed rate stays under the same analytic head-start ceiling —
  but it is bought by BLOCKING the process: the window takes ~1 s of wall clock
  and a single synchronous `body()` call carries the fragment's ~0.05 s pacing
  debt (the `usleep()` fall-through the class docblock's corollary describes).
  `streamThrottled()` gained an optional per-`body()` seconds probe so both arms
  drive the identical production sink/bucket/framing path. The file is green in
  either venue (verified on a swoole host and on a `PHP_INI_SCAN_DIR` venue with
  ext-swoole removed); the CI zero-unjustified-skips gate
  `scripts/assert-integration-tests-ran.php` gained the mirrored
  branch-reachability `ALLOWED_SKIPS` entry for the new skip name.


- **Fixed (phlix-hub-identity-001, phlix-hub-identity-024):** the login rate limiter no longer launders failure history. A successful login (or password recovery) clears ONLY the authenticated account's own per-account budget leg(s) — the recovery additionally clears the email-keyed leg the real login/reset failures ride, so a just-recovered member is never met with a 429 — and it never resets the shared per-IP bucket, so failures recorded against another account from the same IP survive. A new per-account (username/email-fingerprint) failure leg rides the same LOGIN profile budget and trips independently of the source IP, closing the rotate-the-address attack. MCP-PAT auth success no longer resets the shared per-IP bucket; prior failures stand until the window expires.

Lane context (not for the shipped entry): AuthManager gains accountRateLimitKey/check+record(identifier)/clearRateLimit(identifier) two-leg scoping; RateLimitProfiles registers LOGIN_ACCOUNT_KEY_PREFIX ('auth:login:acct:', 16-hex AuditLogger::identifierFingerprint — profile count stays 16); McpController success-path reset removed; no new wire error codes (existing 429 envelope byte-identical). Rotated pins encode the new law (AuthManagerTest, AuthManagerPasswordResetTest, AuthControllerTest, McpControllerTest) + new tests/Unit/Auth/LoginAttemptBudgetNoResetTest.php (blessed into scripts/parallel/test-durations.json).


### Fixed [S-hub-identity-02] — logout kills the presented session family, not just the presented jti — 2026-12-02

- Finding phlix-hub-identity-002 (medium): logout() cut only the presented
  token's jti. A stale presentation severed an already-consumed grant while
  the logged-out device kept authenticating until its access JWT expired,
  sibling refresh tokens rotated indefinitely, and a replay inside the
  rotation-grace window minted a fresh pair after logout. logout() now
  cuts both: the carrier jti (law unchanged) plus, when the validated
  refresh names a session family owned by its signed subject, the whole
  family via `revokeSession(reason 'logout')` — so the device's access
  JWTs die at the AuthMiddleware liveness gate at once, live siblings are
  refused, and the grace-window arm cannot rotate behind the logout.
  Legacy sid-less tokens degrade to the carrier cut alone; un-verifiable
  tokens keep logout the friendly no-op; the signed sub still owns the
  audit identity. Deliberate divergence from the server's account-wide
  logout: this is the presented device's family only (per-device sign-out
  stays `DELETE /auth/sessions/{id}`).
- Tests: the old carrier-only pin ("logout never consults the family
  store") is rewritten to the new law (family kill / legacy no-sid
  untouched / ownership refusal). Three `testLogoutFamilyKill*` legs on a
  stateful fake store pin the acceptance claims (session-gate deny,
  sibling refuse, within-grace replay refuse), with premise pins proving
  the grace-window arm stays alive for active families. Red-first proven
  pre-src; mutation (revert to single-jti revoke) reddens all three legs.
  (F-hub fold-repair row — bank lost to the exec-era wipe; rebuilt from
  carrier acb42992 under audit-G023.)


### Fixed [S-hub-identity-03] — user deletion transactionally revokes OAuth grants — 2026-12-02

- Finding phlix-hub-identity-003: deletion left a ghost identity — the
  user row died but their third-party OAuth grants stayed live until TTL,
  rotating refresh tokens for 30 days. The guarded delete now runs
  BEGIN → LOCK(admins) → guard → REVOKE → DELETE → COMMIT: the new
  `OAuthTokenService::revokeForUser()` rides the same transaction as the
  user DELETE (riding the 045 (`user_id`, `client_id`) composite), a
  refusal writes no revoke, and a failing persist rolls the revoke back
  together with the row removal. The MCP PAT and session-family legs land
  in the follow-up part on the same seam (S-hub-identity-03b, entry
  below).
- Files: `src/OAuth/OAuthTokenService.php` (revokeForUser direct UPDATE
  leg), `src/Auth/UserRepository.php` (revoke-before-delete persist, lazy
  same-connection service, raw-delete docblock law), and
  `src/Console/Commands/UserDeleteCommand.php` (header truth; zero
  functional change, byte-identical outputs). `LastAdminAtomicGuardTest`
  gains the REVOKE leg in the delete-arm event pins; the new
  `tests/Unit/Auth/UserDeletionCredentialTeardownTest.php` pins the
  live-store teardown law (control leg, surgical scope, rollback discards
  the revoke, refusal skips the revoke, count semantics) — blessed into
  test-durations.
  (F-hub fold-repair row — bank lost to the exec-era wipe; rebuilt from
  carrier 4b8d6f01 under audit-G023.)


- Fixed: user deletion now tears down the MCP personal access tokens and login
  session families too, on the same locked transaction as the OAuth-grant revoke
  (S-hub-identity-03 follow-up). Deleting an account previously left its MCP PATs
  valid for ninety days — mcp_tokens carries no FK to users, so nothing revoked
  them — and the session family went dark only through the 055 FK CASCADE. The
  guarded delete seam now runs OAuthTokenService::revokeForUser() +
  McpTokenService::revokeAllForUser() + TokenSessionRepository::revokeAllForUser()
  (reason `user_deleted`) as REVOKE → MCP_REVOKE → FAMILY_REVOKE before the row
  DELETE, all staged inside the transaction so a refusal starts nothing and a
  failing persist rolls every leg back together with the row removal.
- Hardened: McpTokenService::validate() gained a liveness JOIN against `users` —
  a PAT whose owner is gone refuses at the store even if a deletion path ever
  skips the service legs. OAuth refresh rotation refuses a grant whose user no
  longer exists (last gate before re-minting, audited `oauth.token.refresh_user_gone`);
  envelope bytes unchanged on every refusal path (no new wire codes).


- **MCP PAT bounds** (S-hub-identity-04): the `GET /api/v1/me/mcp-tokens` page is capped at the 200 newest rows (parity with the session picker — the dropped tail is the oldest history, and revocation still accepts any id), and minting a 21st standing token is refused with a 409 `quota.exceeded` (`quota_kind: mcp_tokens`, `quota_reset: on_release`) that writes nothing — revoked and expired rows never occupy a slot.


- `auth_token_sessions` revoked history is now retained, not immortal:
  `TokenSessionRepository::pruneRevokedSessions()` deletes rows whose
  `status = 'revoked'` AND `revoked_at` is older than 90 days
  (`REVOKED_SESSION_RETENTION_SECONDS`, batched through the shared
  `KeySweeper` idiom like every sibling pruner), and `IdleReaper` gained the
  named guarded job `prune_revoked_token_sessions` on the maintenance
  worker's cycle — deliberately NOT on the mint path and NOT on the
  relay-worker tick. Unstamped revocations (`revoked_at IS NULL`) are never
  collected; cascading FKs clear each retired family's grant ledger.
  Migration `061_auth_token_sessions_retention.sql` carries the same predicate
  as a backlog limb plus a guarded (057-shape) composite index
  `idx_ats_user_status_last (user_id, status, last_used_at)` so
  `listActiveSessions`' `ORDER BY last_used_at` is offered the index instead
  of filesorting. New pins:
  `tests/Unit/Migrations/TokenSessionRetentionMigrationTest.php` (shape,
  probe non-satisfaction, envelope, constant/window agreement),
  `tests/Unit/Relay/IdleReaperTokenSessionRetentionTest.php` (scheduling,
  guard attribution, tick/mint-path absence), and
  `tests/Integration/Auth/TokenSessionRetentionSweepRealDbTest.php` (real
  InnoDB sweep semantics, EXPLAIN possible_keys, guard replay both arms).
  Findings phlix-hub-identity-004 (medium), phlix-hub-identity-018 (low).
- Census rides in the same commit: `MigrationFileTest` expected list +061,
  `IdleReaperTest` named-job list +`prune_revoked_token_sessions`, the 055
  family index-inventory pin +`idx_ats_user_status_last` (hub now carries one
  composite beyond the server twin's fingerprint), README table claim 37→38
  with the `auth_password_resets` inventory row the 060 lane left unadvertised
  (measured-from-red on the pre-existing tripwire arm, not a new-table effect
  of this lane), and the migration-count prose range widened to 052–061.


- `OAuthTokenService::revokeForClient()` (the compromised-client revocation
  path behind `oauth:client:disable --revoke-tokens`) no longer issues one
  unbounded `UPDATE ... WHERE client_id = ?`: it now drains as a two-phase,
  PK-keyed sweep — `SELECT id ... WHERE client_id = ? AND revoked_at IS NULL
  ORDER BY id LIMIT 1000` then `UPDATE ... WHERE id IN (...)` per batch, the
  same shape `KeySweeper` and `ClientRelayTokenService::capActiveTokens()`
  use — so the write takes row locks on a bounded primary-key set instead of
  scanning (and range-locking) every row of a large client's token history.
  Sum semantics preserved: the method returns the total rows stamped, so the
  disable command's `tokens revoked: %d` line and the
  `OAuthResourceServerTest` live-revoke pin are unchanged. Migration
  `062_oauth_tokens_client_id_index.sql` adds the leading-column index
  `idx_oauth_tokens_client_id (client_id)` (053-shape information_schema
  probe guard) so the sweep's SELECT rides an index instead of a full scan;
  `revokeForCode`/`revokeForUserClient` already had covering keys and stay
  single-statement. New pins in
  `tests/Unit/OAuth/OAuthPruneKeyedSweepTest.php` (`*RevokeForClientKeyedSweep`):
  two-phase SQL shape + binds, empty-client zero-touch, idle tick selects
  once and stamps nothing, successive full-batch drain (1000+1), and the
  migration's index-shape/envelope pins incl. the 045 composite
  (`user_id, client_id`) non-satisfaction proof.
  Finding phlix-hub-identity-011 (medium).
- Census rides in the same commit: `MigrationFileTest` expected list +062;
  README migration prose range widened 052–061→052–062 and the
  `oauth_tokens` inventory row now advertises
  `idx_oauth_tokens_client_id`. The `38 tables` tripwire claim is inert to
  this change (062 is index-only, no CREATE TABLE).


- Fixed: the last-admin guard is now one locked transaction. All four demote/delete
  surfaces (user:promote --revoke, user:delete, PUT /api/v1/admin/users/{id}/admin,
  DELETE /api/v1/admin/users/{id}) converge on new UserRepository primitives
  setAdminGuardingLastAdmin()/deleteGuardingLastAdmin() which run
  BEGIN -> SELECT id FROM users WHERE is_admin = 1 FOR UPDATE -> guard -> write ->
  COMMIT (refusal and failure paths ROLLBACK, so a refused demote never writes).
  Promotion stays monotone-safe and runs outside the lock. The user:delete advisory
  gate remains for message precedence only; the transaction is authoritative.
  Envelope bytes unchanged on every refusal path (no new wire codes).


### Fixed [S-hub-identity-08] — user:create shares the register field seams (password bounds + username predicate) — 2026-12-02

- Findings phlix-hub-identity-006 + phlix-hub-identity-031: the CLI
  accepted passwords outside the 8..4096 window register() refuses while
  its docblock claimed the same rules, and it checked a charset the web
  signup never did ('first.last' was web-creatable, CLI-refused). The
  bounds now live as `PasswordHasher::MIN/MAX_PASSWORD_LENGTH` next to the
  primitives, with `lengthPolicyFailure()` as the one seam that returns
  the canonical refusal bytes; `AuthManager::assertPasswordPolicy`
  delegates to it (wire messages unchanged) and `UserCreateCommand` prints
  the seam verbatim — an explicitly empty `--password` keeps its dedicated
  help line and never reaches the seam. One shared predicate,
  `AuthManager::usernameContractFailure()` (3..50 chars of
  letters/digits/underscore — the contract AdminUserController already
  enforced), is now applied verbatim by register() and by user:create, so
  the two paths cannot drift again.
- Tests: `testCliRegistrationFieldParity*` pins — CLI refusals byte-equal
  the register seam (both bounds + inclusive-boundary accepts), register()
  message byte-equals `lengthPolicyFailure()`, field order
  (username → email → password) preserved, and the dotted-name refusal
  documented on both sides. Mutation: reverting the shared seam reddens
  the parity pins. r1 truth pass: the pin's docblock corrected — post-seam
  both paths refuse dotted names (asserted by the sibling pin in
  `PasswordHasherMintSiteCensusTest`); only the CLI line carries the
  console renderer's trailing-period decoration.
  `--filter 'CliRegistrationFieldParity'` => 5 tests, 21 assertions, rc=0.
  (F-hub fold-repair row — bank lost to the exec-era wipe; rebuilt from
  carriers 5e68ca65 + 1639dd20 under audit-G023.)


- CLI mutating auth/admin commands now emit audit records. The five
  state-changing `bin/phlix` commands — `user:create`, `user:promote`,
  `user:delete`, `oauth:client:register`, `oauth:client:disable` — previously
  changed auth-critical rows with zero trace in `audit_logs`, while their HTTP
  twins (`AdminUserController`) already wrote `admin_action` records. Each
  command now takes an optional lazy `callable(): AuditLogger` factory as its
  final constructor parameter (resolved on execute, never at registration —
  the `php bin/phlix list` opens-no-sockets law holds) and persists exactly
  one `admin_action` row on the success path: actions `user.created`,
  `user.promoted` (both directions, `is_admin` carries the way),
  `user.deleted`, `oauth_client.registered` (`confidential` only — a dictated
  or generated secret never reaches the trail), `oauth_client.disabled`
  (`was_resolvable`, `revoked_tokens`). `AuditLogger` gains `cliActor()` —
  `cli:<posix-user>` from the effective uid, with `cli:uid:<euid>` and
  `cli:unknown` fallbacks, never a fabricated identity — and `logCliAction()`,
  which mirrors the file-channel + DB double-sink of `logAdminAction()` with
  `user_id` left NULL and the process owner carried in `context.actor`;
  context passes through the same PII redaction net as the auth paths, and
  the username a create/promote/delete command knows in plaintext is
  fingerprinted (`identifierFingerprint`) before either sink sees it. Wiring
  lives in `bin/phlix` (one shared lazy factory), not the PHP-DI container —
  the one-shot CLI never boots it. New `CliAuditTrailTest` pins one row per
  command, the refusal paths emit none, legacy one-argument construction
  stays silent-by-contract, and a subprocess leg proves production wiring
  composes the sink honestly (exit 1, never 255). `scripts/parallel/
  test-durations.json` blessed to carry the new file's duration entry.


### Fixed [S-hub-identity-10] — OAuth refresh rotation gains the JWT-path grace window — 2026-12-02

- A refresh rotation whose response is lost in flight used to look
  exactly like theft: the retry hit consumeRefresh, found the row revoked,
  and the controller cut the whole lineage. The JWT arm has long
  distinguished the two by age (arm (g): a grant consumed inside the grace
  window rotates, not revokes) — the OAuth arm now reads the same policy.
  `OAuthTokenService::refreshReuseWithinGrace` answers for a revoked
  refresh row only inside `SessionFamily::ROTATION_GRACE_SECONDS` (the
  OAuth const delegates to the same shared seam as AuthManager's; window
  inlined from the constant, injection-free findGrant idiom; inclusive
  boundary, no expiry check — full parity with the JWT grace read). The
  arm is side-effect-free: consumeRefresh remains the single arbiter, so
  two concurrent refreshes still cannot both CONSUME, and the head the
  grace arm re-issues stays the only live credential on the lineage.
  `OAuthController::exchangeRefreshToken` serves the grace arm before
  falling through to the unchanged beyond-window theft cut (revokeForCode
  + `oauth.token.refresh_replayed`); client mismatch, scope narrowing,
  permit and deleted-user arms gate both paths; a race re-issue is audited
  `oauth.token_refresh_race_reissued` — moved to fire after issue() (the
  `oauth.token_issued` convention: a failed mint must not leave a
  success-audit). No new wire error codes.
- r1 (lineage-liveness gate, JWT arm (d) parity): after a beyond-window
  theft cut, presenting the just-killed head resurrected the family with a
  fresh pair — the grace read now additionally requires EXISTS of an
  unrevoked, unexpired refresh row on the same `code_id` lineage
  (`045 idx_oauth_tokens_code` backs the probe); benign rotations always
  leave a live winner so the race path is unchanged, and executed
  lineages never answer.
- Tests: `tests/Integration/OAuth/OAuthRefreshGraceParityTest.php` pins
  the shared seam three ways (reflection getConstant equality,
  source-shape regexes against both files, and a literal mirror constant
  per the migration-055 precedent); the immediate-replay arm of the flow
  test is re-voiced to the race law. A sixth parity test pins
  kill-immunity dynamically (cut the family, then present its own
  just-killed head — 400 INVALID_GRANT, grace arm returns null, family
  stays dead). r2 adds a seventh case pinning the lineage correlation — a
  beheaded family must not read a live head belonging to another family
  (mutation M-B, drop the correlation term: exactly the new test
  reddens). Mutation record: seam 600 flips exactly beyond-window +
  mirror pins; seam 1 flips inside-window + mirror; a broken delegation
  flips beyond-window + both pins; an always-null grace arm flips the
  three race tests only.
  (F-hub fold-repair row — bank lost to the exec-era wipe; rebuilt from
  carriers 1f0f91cc + 7cd38c4c + cc7805e6 under audit-G023.)


- `POST /oauth/token` is now budgeted by the failure-counted OAUTH_TOKEN limiter (10 / 60s per worker; per-IP + per-submitted-client-id fingerprint legs) checked before any registry read; spent windows answer the standard 429 `rate_limited` envelope; finding phlix-hub-identity-009 (S-hub-identity-11)


### Fixed [S-hub-identity-12] — SSE stream timers fail closed at the lifetime ceiling — 2026-12-01

- A refused deadline timer left `McpSseStream` serving a silent
  200-zombie with no lifetime bound — the one containment an idle,
  never-reading client relies on. The deadline arm now closes the stream
  immediately (terminating chunk + close, reusing `finish()`) and records
  the breach through LoggerFactory(HTTP). The keep-alive arm keeps its
  degrade-silently posture (it is a nicety), but a THROWING write is now
  contained behind a Throwable barrier (the chained-onClose wrapper is the
  in-house precedent) so the exception cannot escape into the event loop
  every 15 s with the socket and timers half-alive.
- Tests: `testSseTimerFailClosedWhenDeadlineCannotBeScheduled` (per-arm
  refusal fake + log pin) and `testSseTimerFailClosedWhenKeepaliveSendThrows`;
  the full-refuse test gains the fail-closed termination assertions.
  Mutation proven: removing either guard reddens its test.
  (F-hub fold-repair row — bank lost to the exec-era wipe; rebuilt from
  carrier 2da7b593 under audit-G023.)


### Test [S-hub-identity-13] — the MCP SSE revocation law pinned as a silent-channel census — 2026-12-01

- Finding phlix-hub-identity-020: a PAT revoked while its GET /mcp stream
  is live keeps that socket open until the 15-minute lifetime ceiling.
  Today that window is disclosure-bounded because the stream writes only
  SSE comments and the retry hint after its head, and tool capability
  rides POST, which re-authenticates per request. The documented-law arm
  was taken and pinned in tests rather than prose: the class, open()-seam
  and controller docblocks now state that server-initiated payloads
  require a per-write revocation check, and three SseRevocationLifetime
  tests enforce the shape that makes the law true — a whole-window
  HTTP-chunk census classifying every self-written frame as a comment or
  retry field, a docblock-marker pin, and a src/ census proving
  `McpSseStream::message()` still has zero producers (it reddens the day
  a push path lands, forcing the per-write check before any payload
  ships). The keepalive-recheck arm is declined in-docblock with reasons:
  a DB round trip per 15 s per silent stream, and
  `McpTokenService::validate()` takes only the plaintext credential the
  stream never holds after open.
- src changes are docblock-only; behavior unchanged from
  S-hub-identity-12.
  (F-hub fold-repair row — bank lost to the exec-era wipe; rebuilt from
  carrier 6b4cb9bb under audit-G023.)


### Test [S-hub-identity-14] — first-admin election arms pinned on a real DB + live two-connection guard race — 2026-12-02

- Findings phlix-hub-identity-012 + phlix-hub-identity-013: the arm-(c)
  crown refusal (guard won but other users exist) was never exercised with
  real rows on the DB path. New
  `tests/Integration/Auth/FirstAdminElectionRealDbTest.php`
  (RealDatabaseTestCase) pins: a lone registrant crowned through
  `electFirstAdminAtomically` (kills the === 0 pre-read regression), crown
  refused at exactly one other user (kills the <= 2 widening; the refusal
  side is mutation-convicted, not vacuous), and the literal
  upgraded-install scenario (two seeded non-admins: registrant wins the
  guard yet is_admin stays 0; second registration is a plain loser with
  the guard holder unmoved). The INSERT IGNORE blocking semantics now race
  for real — connection A holds an uncommitted guard row, conn B
  (innodb_lock_wait_timeout=1, vendored-connection session) runs the full
  register() and is convicted as a 1205 lock-wait PDOException, its
  transaction rolled back so the rival is never crowned; after A commits,
  the later registration wins the guard race as designed and stays
  non-admin.
- No src/ change; no election-semantics alteration.
  `scripts/parallel/test-durations.json` bless is N/A by construction
  (the runner requires duration entries only for tests/Unit files and
  buckets every Integration file last, ParallelTestRunner directory law;
  assert-integration-tests-ran and assert-phpcs-corpus are floors, not
  equality pins). Mutation proofs (private clone, src restored after
  each): flipping the post-insert denominator to === 0 reddens the
  fresh-install crown test; flipping it to <= 2 reddens the
  exactly-one-other refusal test; restore re-greens 5/5. r1: the
  post-commit loser leg called `register('rival-two')` — the username
  policy rejects hyphens, so the leg threw InvalidArgumentException before
  its election assertions ran (arm (b)'s tail was never exercised);
  renamed to `rival_two` at both the register call and the isAdminOf
  lookup — acceptance re-run `--testsuite Integration --filter
  'FirstAdminElection'` against a scratch MySQL 8.0 (own port,
  127.0.0.1 literal, dropped after) => OK (5 tests, 82 assertions), RC=0;
  the +8 assertions over the 74 the broken leg reached are the arm-(b)
  tail actually running for the first time.
  (F-hub fold-repair row — bank lost to the exec-era wipe; rebuilt from
  carriers 7524a85b + fd9f11aa under audit-G023.)


- `OAuthClientRegistry::listAll()` no longer selects `client_secret_hash` — the
  projection contradicted the docblock promise printed directly above it
  ("`client_secret_hash` is never selected"), and the column was dead weight in
  every console listing. Removed from the SQL; `find()` still selects the hash,
  where it is load-bearing for confidential-client verification. New
  `tests/Unit/OAuth/ClientRegistryListAllTest.php` pins both directions against a
  projection-faithful fake: the listing SQL never mentions the column, what the
  listing FETCHES can never carry it (sentinel hashes proven absent), the
  hash-reading `find()` lookups still fire for non-disabled rows, and the
  consumer projection the console renders is byte-for-byte what it was.
  Finding phlix-hub-identity-015 (low).


- `AuthManager::register()` now maps unique-index (`uk_users_username`/`uk_users_email`) violations that beat the exists-probes onto the byte-identical 400 `InvalidArgument` signup frame (no raw SQL/password-digest leak; unrecognised 23000 states stay loud); the db-less first-admin fallback crowns a lone first user (`<= 1`, post-insert denominator matching `electFirstAdminAtomically`) instead of never firing. [phlix-hub-identity-016/017]


- `Authorization: Basic` client credentials on `POST /oauth/token` are now percent-decoded per RFC 6749 §2.3.1/App B.3 before registry lookup and secret verification, so ids/secrets containing `:`/`%` authenticate; the generated raw-hex credential path is byte-identical (urldecode is the identity there); finding phlix-hub-identity-023 (S-hub-identity-19)


- Revoked-jti registry self-prune proven against a real database: new Integration test `RefreshTokenRevocationPruneRealDbTest` pins, via a real `revoke()` call, that past-grace (86400 s) rows are collected, in-grace and live rows survive, the second sweep converges to a clean zero, and the identity-028 driver null-arm answers false for an expired-unpruned re-revoke / true for a live duplicate (phlix-hub-identity-032) [S-hub-identity-25]


### Test [S-hub-identity-28] — version lockstep guard: constant, VERSION marker, newest released heading — 2026-12-02

- Finding phlix-hub-identity-037: the only cross-check on the hub's three version homes was `VersionTest::testVersionMatchesChangelogHeading`, a containment probe — a newer heading added while the pair stayed behind passed it, and the root `VERSION` marker (the CoreUpdateCheck self-reported version) sat outside every check. New `tests/Unit/VersionLockstepGuardTest.php` pins the triple to one value: the literal `public const VERSION` declaration parsed from `src/Version.php:28` == the loaded constant == the newest released CHANGELOG heading (first `## [x.y.z]`, with a version_compare newest-first law so an out-of-order insert cannot hide behind position; `[Unreleased]` excluded by grammar) == the trimmed root `VERSION` file. In-memory controls prove the classifier bites (synthetic skew + out-of-order + blind-parse floors); the on-disk mutation check convicted planted VERSION-marker and planted-heading skews (each exactly one red), tree restored byte-identical. The containment-era weakness stays as-is (its own pins untouched); git-side facts for the owner row: sole tag v1.0.0 (c3450faa-era) carries VERSION=0.1.0, 0.2.0/0.4.0/0.5.0 untagged — the AGENTS.md Versioning section gains the tag-cut-at-next-release ritual line, tags never moved in a fix lane, series-naming schism stays an owner call. New test file blessed into `scripts/parallel/test-durations.json` as a measured single-row insert (0.007 s per-file junit, provenance appended); `DurationCacheTracksSuiteTest` set-equality green. (tests/Unit/VersionLockstepGuardTest.php, scripts/parallel/test-durations.json, AGENTS.md) [S-hub-identity-28]


- installer: post-install summary no longer echoes the raw DB password (masked to a pointer at the 0600 env file); banner now states registrations are OPEN and the HUB_SIGNUPS_ENABLED=false follow-up; generated env template emits HUB_SIGNUPS_ENABLED=true; --self-test asserts both posture checks (once-018, once-052)
- config/auth.php: honest open-by-default posture comment for HUB_SIGNUPS_ENABLED (env default true unchanged)


### Changed [S-hub-once-04] — the release ritual: tag-pinned updates, `:latest` as release pointer, matching-tree tag guard — 2026-12-02

- New `docs/release-ritual.md` establishes the hub's release procedure for phlix-hub-once-002: the annotated tag is cut by the OWNER from the exact commit whose lockstep trio (`VERSION` file, `src/Version.php` constant, newest released CHANGELOG heading — pinned by `tests/Unit/VersionLockstepGuardTest.php`) carries the matching bare semver, after the release commit boots green through `docker-boot-gate`; the CHANGELOG fold into the new dated heading stays a release-day action under verbatim-history law (no projected dates, entries never rewritten).
- `config/updates.php` `update_command` no longer tracks trunk: the copy-to-clipboard command now resolves the newest release tag from the `VERSION` marker read (metadata-only; the guard pins trunk's VERSION to the newest RELEASED heading) and fetches the installer AND checks out the code under `v<marker>` — every executable byte comes from a release tag, and before the first tag exists the command 404s loudly instead of installing trunk. The provider fallback defaults in `HubServicesProvider.php` and README's fresh-bootstrap one-liners are named as rotation surfaces in the ritual doc; the `install.sh --update` reset path cannot resolve tag refs yet (dies loud at checkout, never silently on trunk) — the installer leg is recorded there as the named companion fix.
- `.github/workflows/docker.yml` Compute-tags leg: `:latest` is now the RELEASE pointer — it moves only on a tag push whose ref is `v<semver>` and equals the tree's own `VERSION` (mismatch and malformed refs fail the job loudly, so the stale pre-versioning-scheme `v1.0.0` can never hijack it if re-pushed); a master merge publishes only its immutable per-sha tag. `docker-boot-gate` and the publish job's boot-before-push wiring are untouched.


- **openapi contract truth (findings phlix-hub-once-006/-007/-008/-024/-025/-026/-027/-028/-049).** Responses and schemas re-derived from the shipped controllers, spec moved to code (no route or wire-shape changes):
  - `Server` schema now mirrors `ServerInfoDto::toPayload()` key-for-key — the ten camel keys (`serverId`, `userId`, `serverName`, `version`, `lastSeenAt`, `status`, `hostnameCandidates`, `relayActive`, `libraryCount`, `subdomain`) — with `relayActive` carrying the M-HUB-33 presence-signal law and `status` naming its four conventions as advisory, not gated; `ServerList` reuses the same shape.
  - Claim family: `ServerClaim` restated to the `ClaimResponse` camel payload (`claimCode`, `expiresIn`, `claimId`, `hubBaseUrl`); `ServerClaimStatus` enum `pending|claimed|expired` with the snake `enrollment_jwt`/`hub_jwks_url`/`server_id` arms documented as present-once-claimed, single-consume DELETE-arbiter semantics, and the never-404 law (unknown or burned claim ids poll `200 {status: expired}`).
  - Claim ops: `POST /claim` gained explicit `404 claim.code_not_found` / `410 claim.code_expired` / `409 claim.code_already_claimed` / `409 quota.exceeded` arms and now returns `ServerClaimStatus`; `/new` and `/{claimId}` lost their phantom `404`s and `/new` gained the `409 quota.exceeded` server-cap arm (QuotaFrames discriminator named). `429` kept on all three (assertPairingBudget is real).
  - Relay signpost ops (`POST /servers/{id}/relay`): truth is `400`/`401`-trio/`426`/`501` — the phantom `404`/`429` arms removed; `426 relay.ws_http_endpoint` (`UPGRADE_REQUIRED`, flat `{message, upgrade, ws_endpoint}`, no extra headers) for plain callers, `501` (`NOT_IMPLEMENTED_VIA_HTTP`, `X-WS-Endpoint` + `Link: rel="help"`, `RelaySignpost` body) only for requests that already carry an Upgrade header; description names 426-first and the `:8802` tunnel endpoint.
  - `403 auth.server_mismatch` documented on every server-scoped enrollment op that emits it (heartbeat/renew/info/`DELETE /servers/{id}`); `403 server.not_owned` on `me/servers/{id}` + access-info; new named response components `ServerMismatch`, `NotServerOwner`, `WsUpgradeRequired`, `ProviderNotConfigured`, `QuotaExceeded` (all reuse registered codes; zero new).
  - Success-shape fixes: bodiless `204` where the code sends one (invite delete, `me/servers/{id}` delete, `requests/{id}` delete, subdomain revoke, `servers/{id}` disconnect, federation peer/share/delegation deletes); `201` where it sends one (relay-token mint, invite create ×2, admin user create, requests create, federation peer/outgoing-share/admin-delegation creates); `renew` 200 typed `{enrollment_jwt, expires_in}`; `info` 200 now refs `Server`; access-info/subdomain-allocate/requests 200s typed to their real frames, requests create gained the `200` duplicate-echo arm + `400` trio + `409 quota.exceeded`; `requests/{id}` GET/DELETE gained `400 missing_request_id`/`403 not_request_owner`.
  - Proxy ops: `504 gateway.timeout` documented on all six methods alongside the existing `502` (finding -026).
  - Federation: `409 provider.not_configured` documented on all eleven guarded mutators; per-op `403 master_only`, `404 *_not_found`, `409` conflict arms (`peer_url_exists`, `peer_key_exists`, `leaf_hub_id_already_bound`, `offer_already_responded`) named.
  - `RelayToken` schema dropped `ws_url` (the minted frame is literally `{token, expires_at, server_id}`); `info.version` set to `0.5.0` == `VERSION` (was `1.0.0`).
- **websockets.md doc family (findings -011/-039/-040/-041/-071).** Pre-upgrade deadline paragraph re-spined: knob name + default inline, window-math rationale moved to a blockquote (`-040`); PEM boot decision re-punctuated and its "both ways out" enumerated inline (`-041`); relay signpost section rewritten 426-first matching the shipped `RelayController` arm order (`-008` docs half); the `:8804 Getting there` monolith split into per-entry-route subsections (managed front end / direct dial / unseeded installs / hand-rolled proxies) behind a decision table of install shape × working browser path × firewall posture × native-TLS knobs, all facts preserved and a dangling pre-existing "so there" artifact healed (`-011`); canonical-catalog evidence monoliths (echo cite law, duration-always-0, seconds-vs-ms units, password_hash clause) lifted out of table cells into a Notes list; close-code 1011 cell trimmed (`-039`); federation-plaintext-announce near-dup folded to a cross-reference and the §3.2 material-decision recap condensed to a pointer + the federation-unique `enable_crypto` ERROR fact (`-071`).
- Gates: `tests/Unit/Http/RouteRegistration/` green (223 tests / 3,528 assertions, notices class identical to baseline, rc=0); `redocly lint` valid with 38 warnings = base parity; acceptance greps (`"504"`×6, `"204"`×10, `"426"`×2, `"410"`×2, version 0.5.0) pass.
- Report-only (untouched, later-lane territory): `GET /me/servers/{id}` 200 keeps its base `Server` ref although the detail controller wraps nested snake fields (`server.last_seen_at`, `relay_session`, `heartbeat_history`) — pre-existing base mismatch, out of this step's file/scope law.

### r1 (review-loop round 1 cures)
- openapi: re-added reachable `404 server.not_found` arm on POST /api/v1/servers/{id}/subdomain (dropped by r0 over-trim; SubdomainController allocate emits it for a valid credential naming an unknown server).
- openapi: 401 prose on both subdomain ops now names the real controller-internal family (`auth.required` / `auth.enrollment_expired` / `auth.server_mismatch` — all 401 per SubdomainController.php arms); claim POST 401 names `auth.required` (AuthMiddleware) + `auth.unauthenticated` (controller defensive arm).
- openapi: proxy 502 descriptions (all 6 verbs) no longer claim "no live tunnel" — missing/down tunnel is 503 (`ProxyServerUnavailable`); 502 is upstream echo / malformed relay reply only.
- openapi: `ProxyServerUnavailable` component now enumerates the third discriminator `server.no_tunnel` (RelayProxyManager; already in the frozen Error enum).
- Record-only (verdict quotes false-to-disk at 32f5e8a8, origin==HEAD, zero grep hits in docs/websockets.md + openapi.yaml + src): the ':8802 route surface / answers HTTP at all' Major quote (M1), the 'no throttle middleware' Info quote (i4), the POST /share-libraries + share.limit_exceeded Minor (m3 — no such path/string in hub spec), and the MeResponse 'exact'-framing Info (i3 — MeController returns {user, claims, servers}; MeResponse already additionalProperties:true; no ProfileController exists). Underlying facts verified; nothing on disk overclaims.


### Unreleased — silent fail-open visibility sweep (S-hub-once-07)

- Rate-limiter resolvers in `RelayWorker`, `ClientRelayWorker` and
  `SyncPlayRelayWorker` announce their fail-OPEN fallback with a one-shot
  channel warning (`profile` + `error` context) when the limiter service
  cannot be resolved, instead of silently removing the connect/mount
  throttle (hub-once-010).
- Settings fallbacks log a notice once when a live read throws and the boot
  default takes over: `HubSettingsResolvers::live()` (per-key latch,
  `@internal resetFallbackAnnouncements()` test seam),
  `EnrollmentJwtService::effectiveTtl()` and `JwtHandler::resolveTtl()`
  (per-instance latches) (hub-once-033).
- Both Application 500 backstops (streaming producer + buffered request)
  fall back to `error_log()` with exception class/message/site when the
  channel logger is null, so a failed logger wiring no longer erases the
  only trace of a 500 (hub-once-067).
- `MetricsRegistry` now honors its own stated law: `drainRollups()` keeps
  the drained copy until the next successful drain (implicit send-ack),
  `restoreUnsentRollups()` hands rows back after a failed flush, and the
  server-parity `restoreRollups()`/`trimRetainedBuckets()` pair bounds
  retained buckets at `MAX_RETAINED_BUCKETS` (720). The relay worker and
  client-relay worker flush-timer catches call the restore path. The
  HTTP-worker flush catch (Application, metrics window) is a disclosed
  follow-up outside this step's permitted hunks (hub-once-068).
- `FederationFrameHandler` logs (info, first + every 20th per counter)
  unknown binary frame types and malformed/non-object DATA payloads with
  `frame_type`/`payload_bytes`/`drop_count` context instead of dropping
  them silently (hub-once-069).
- `SyncPlayRelayWorker` header docblock: ws-vs-wss stated per transport
  (plaintext `ws://` default listener, managed `/syncplay/` wss
  pass-through, opt-in `HUB_SYNCPLAY_TLS*` native wss) and the consumer
  census refreshed 2026-12-03 — portal/vendored `@phlix/ui` clients and
  mobile relay-mode speak the canonical catalog; the BARE room vocabulary
  still has no live consumers, matching the openapi relay note (hub-once-074).
- Tests: nine existing files extended (no new files, no bless rotation) —
  warn-once limiter pins x3 workers, notice-once settings pins x3,
  frame-drop rate-law pins, registry keep-until-ack/ack/trim/no-op pins,
  and a source-shape pin that the null-logger `error_log()` fallbacks
  remain present in `Application`.

Disclosures: foreign pre-existing static-analysis debt at base (phpstan
9 lines incl `RateLimitProfilesTest` x7; psalm 9 src + 2 tests lines;
phpcs corpus 6 LineLength warnings in `ThemesControllerTest.php` from the
S-tokens-20 lineage) left untouched — this commit is delta-zero on all
static gates. `R-010` (response-header census tail row) lives under
`src/Http/`, outside this step's locks — not touched here.


- `src/ServerReaper.php`: the four maintenance sweeps (`markStaleServersOffline`,
  `sweepHeartbeats`, `sweepAuditLogs`, `sweepDeadFederationSessions`) are now
  registered as an ordered named job list (`sweepJobs()`) and each runs through
  its own Throwable guard (`runSweepGuarded()`), scheduled as INDEPENDENT
  time-sliced `Timer` slots with staggered first-fire instead of one aggregate
  sequential pass — a slow or throwing sweep can no longer starve its siblings
  (finding phlix-hub-once-057). Failure reporting to the heartbeat stays
  sticky-worst per cycle so a failure cannot be masked by a later clean
  sibling's stamp. `tick()`/`runTickGuarded()` remain as the unguarded
  aggregate manual/test path; `stop()` added to release the slots.
- `src/Relay/IdleReaper.php`: the eight DB-maintenance sections now live in a
  named job list (`dbMaintenanceJobs()`) dispatched through
  `runDbMaintenanceJobsGuarded()`, which guards each section individually and
  reports the cycle once (same single scheduled `Timer` slot — multi-slot
  arming was refused because `OAuthPruneTimerTest` pins exactly one pending
  task after `startDbMaintenance()`). One throwing prune no longer starves the
  rest of the cycle. `reapDbMaintenance()` stays as the unguarded aggregate
  (direct-call tests keep their exact semantics); the in-memory `start()`/
  `tick()` path is untouched.
- Tests: +9 pins (`tests/Unit/Hub/ServerReaperTest.php`,
  `tests/Unit/Relay/IdleReaperTest.php`) — starvation proof (a throwing first
  sweep/job still runs every sibling), sticky-worst reporting + clean-cycle
  reset, job census in historical order, unknown-job fail-fast, unwired
  no-ops, and two source-shape pins that the scheduled slots route through
  the per-sweep guards (MaintenanceSweepGuardTest:353 idiom).


- **access-info endpoint REMOVED from the wire (finding phlix-hub-once-030, delete branch).** `GET /api/v1/me/servers/{id}/access-info` had zero consumers (no web-ui reference, no phlix-server reference); its handler (`ServerManageController::accessInfo` + private `bestDirectUrl`/`buildRelayUrl`) was deleted together with the route registration, the `openapi.yaml` path (the router↔spec↔RouteManifest bijection re-anchored green in the same commit), and the README route-table row. The `buildRelayUrl` half was the sharper hazard: it handed out `https://{sub}.phlix.media` relay-fallback URLs the hub cannot actually serve. `DELETE /api/v1/me/servers/{id}` and the relay-token mint are untouched. A rebuild of access-info needs its own step AND a real web-ui affordance.
- **Dead consuming half of the wildcard-subdomain plane REMOVED (findings phlix-hub-once-022/-062, delete/demote default).** `src/Hub/RelayRouter.php` deleted whole (class + `HubServicesProvider` factory; `routeBySubdomain`/`extractSubdomain` had zero callers) with its 137-line test. `DnsAliasManager::resolve()` (the host-routing lookup — sole consumer was the deleted router) and `DnsAliasManager::refreshCertificate()` deleted; the class no longer depends on `TlsCertificateManager` at all (ctor 4→3 args, all test call sites rotated). `TlsCertificateManager` demoted to its read-only role: `provisionCertificate()` (the documented throw-stub), `NOT_IMPLEMENTED_MESSAGE`, `getAcmeEmail()` and the constructor's ACME-email/logger params removed. `SubdomainController::refreshCertificate()` — the unrouted 501 handler that no docblock could honestly advertise — removed with its `tls.acme_not_implemented` frame. No live surface advertises a route that is not registered anymore: the class-header "finish-or-remove — decision owed" annotations became an adjudication-landed posture section pointing at the new doc.
- **The allocation plane STAYS LIVE (verified sole consumer).** `POST`/`DELETE /api/v1/servers/{id}/subdomain` remain wired, spec-documented and consumed by phlix-server `SubdomainClient` (stores `hub-subdomain.json`); allocation still writes the DB row + the static-zone placeholder `A 0.0.0.0` record and reverts on provider failure (Minor-43 / tunnel-031 laws and their tests intact).
- **config/server.php honesty (finding -022 acceptance (4)).** Gained the keys actually read: `dns_zone_dir` (`HUB_DNS_ZONE_DIR`), `tls_certs_dir` (`HUB_TLS_CERTS_DIR`), `dns_provider` (`HUB_DNS_PROVIDER`), each with reader-documented docblocks. Stopped reading `acme_email` (deleted with the stub). `public_domain` kept as the display-domain env knob its one live reader (`ServerDetailController`, direct `getenv`) actually uses; its "builds relay URLs" docblock lie rewritten to truth. README's config-honesty list updated: the "five exceptions with no env seam" claim is now one (`hub_signing_key_path`); `acme_email` is gone entirely. Env-vocabulary parity test passes with the new names.
- **Wire law: zero codes added; none revived.** `tls.acme_not_implemented` STAYS registered in the `@phlix/contracts` frozen registry and in the hub openapi error-code enum mirror (pinned by `ErrorCodesOpenApiEnumContractTest` — the mirror is contract-complete, not emission-shaped), and the envelope header-order test keeps its frame as a generic rendering example. The hub emits it nowhere.
- **Posture doc (DEFAULT per plan conflicts note — server-side + docs/, not web-ui).** New `docs/phlix-media-subdomains.md`: adjudication record (2026-12-04), what is live, what live does NOT mean (the hub serves no `{sub}.phlix.media` traffic; DNS records are placeholders operators publish; TLS material is operator-installed under `{tls_certs_dir}/{sub}.phlix.media/` — allocation responses carry honest-empty tls paths until then), what was removed, the finish-branch law (certs + Host routing + origin-split headers must land together — M2/:8803 containment, `docs/websockets.md`), and the config↔consumer table. `docs/websockets.md` M2 DECISION block re-pointed from the deleted class headers to the adjudication doc.
- Gates: `tests/Unit/Http/RouteRegistration/` green (223 tests / 3,504 assertions — bijection re-anchored); `tests/Unit/Hub/` 728 tests with the 2 failures PRE-EXISTING (`auth.cookie.enabled` schema-meta pair reproduced on a clean base clone at 27022822, base-probe.log); `tests/Unit/Http/Controllers/` green (1,948 tests); `ControllerRequestsTest` green; `tests/Unit/Contracts/` green (10 tests / 1,109 assertions — enum mirror intact); integration Hub 9 tests DB-guard-skipped (venue); `phpstan` level-9 19 findings ALL in byte-identical foreign files (zero removed-symbol hits — delta zero by attribution); `assert-phpcs-corpus.php` warnings only in untouched foreign files (S-tokens-20-era lines). Pin rotations from measured red (kept evidence): `DnsAliasManagerTest` unique-law counts 2→1 (dns-baseline-red.log); `HttpEnvelopeAdoptionTest` hand-summed ledger server.not_found/server.not_owned 4→3 + census 29→27 (grep site-set proof; gate-envelope-red2.log).


- hub SPA: mounted DeviceSessionsPage at stable /app/settings/sessions (GET/DELETE /auth/sessions were live with no browser surface; SettingsPage ?tab=sessions deep link kept) [phlix-hub-once-031]. Chosen 029 remedy is CAPABILITY-GATED HIDING, not widening ServerProxyController BROWSE_SCOPE_ALLOWLIST: books/audiobooks/photo routes are removed from the hub router and the guard redirects any /app/books, /app/audiobooks or /app/photo path to the server directory, so the hub never renders pages whose proxy calls the server-only allowlist would 403 (proxy.scope_denied); the server twin keeps its full media routes. Adding a hub browse scope for them would require a hub-side proxy scope decision the hiding remedy deliberately avoids [phlix-hub-once-029]. mediaGuard.ts now carries the two path families (server-scoped search/music vs capability-hidden books/audiobooks/photo) as the single source, pin-tested. docs/ui-asset-rebuild.md restructured command-first: the npm ci / npm run build / S253 diff block is now a "Rebuild — the commands (hot path)" section ahead of its caveats [phlix-hub-once-072]. /app bundle regenerated deterministically (byte-identical second build) in the same commit.


- hub: the 503 "UI unavailable" page is now a minimal valid HTML document (DOCTYPE + head + charset + title; original h1/p frame unchanged inside body), so browsers render a styled error page instead of a bare fragment (phlix-hub-once-059; SharedUiControllerCspTest pins document validity).
- hub: unmatched routes content-negotiate — a GET/HEAD whose Accept names text/html on a page (non-/api) path now receives a minimal HTML 404 document, while every other client (API paths, POST/OPTIONS preflight denials, no-Accept or JSON-preferring agents) keeps the unified JSON not_found envelope byte-identical; zero new wire codes, all four Router call sites now thread the request (phlix-hub-once-061; RouterTest pins both arms — HTML page arm, API/verb/preflight JSON arms — each strip-mutation convicted by name).
- hub-once-060 (extend DENIED_STATIC_EXTENSIONS with .env/.log classes) NOT shipped: the coordinated estate-list equality pin tests/Unit/ApplicationStaticAssetCacheTest.php:409 (outside this step's locks) and the byte-coordination with phlix-server HttpHandler::DENIED_STATIC_EXTENSIONS make the extension unsatisfiable in-lane; a widened cross-repo step is required (evidence: /tmp/opencode/phlix-exec-1124/scratch/S-hub-once-14/060-BLOCK-EVIDENCE.md). Application.php carried zero delta in this commit.


- Added `PATCH /api/v1/me/servers/{id}` (finding 065): renames the claim's
  display name only. The update statement touches `servers.server_name` and
  nothing else — claim-flow fields (version, jwks, hostname candidates,
  status) stay owned by the claim/heartbeat protocol. The name law mirrors
  the claim request law byte-for-byte (non-empty, ≤ 255 bytes); violations
  answer the registered 400 `invalid_payload` envelope with a constant
  message (no operator-detail echo, no new wire vocabulary). Auth/gating
  frames are identical to the DELETE surface: 401 / 404 `server.not_found`
  / 403 `server.not_owned`; success returns the server payload (the
  documented `Server` schema, mirroring `ServerInfoDto::toPayload()`).
- Heartbeat 400 envelope law pinned (finding 063): every heartbeat 400 arm
  carries a machine-readable `code` — `hub.protocol_unsupported` for the
  protocol-header arm, `invalid_payload` for the strict-DTO parse-failure
  arm and the library-size-cap arms. The behavior shipped earlier
  (S-hub-edge-06 / M-HUB-15); this step closes the finding by pinning the
  envelope as executable law (protocol-arm code key + parse-arm
  code/constant-message pins) and documenting all three arms in the openapi
  heartbeat 400 response (previously only the header case was referenced).
- Route documented under `"/api/v1/me/servers/{id}": patch` with
  `x-phlix-middleware: [AuthMiddleware]`, `serverName` requestBody schema,
  and 200/400/401/403/404/429 responses; declared in the test route
  manifest closed set (ApplicationRouteCompositionTest gate).
- Deviation note: the handler lives in `ServerManageController` (which
  already owns `DELETE /me/servers/{id}` with the auth + ownership +
  DB-write seams), not `ServerController` named in the step's stale file
  list — `ServerController` is the enrollment-JWT surface and has no
  userId/db access. Findings 063/065 both concern these code paths.
- Tests: `ServerManageControllerTest` +9 rename tests (401/404/403,
  empty/non-string/oversized 400 arms, 255-byte boundary stays legal,
  happy path with name-only SQL + bind-key-set law pins, owner-scoped
  WHERE law); `ServerControllerTest` +1 parse-failure envelope test and
  the protocol-header test now decodes and pins its `code`/`message`
  keys. Mutation convictions: clobbering a claim field in the UPDATE,
  loosening the length cap past the claim law, and dropping the `code`
  key from either 400 arm each redden exactly their pins.


- Added self-service password reset (Phase 1) for members who forget their
  password: `POST /api/v1/auth/password/forgot` and
  `POST /api/v1/auth/password/reset`, both public (no bearer/cookie) beside the
  auth pair, with zero new wire codes (400 `auth.missing_credentials` /
  `validation_failed`, 401 `auth.invalid_credentials`, shared 429 fold).
  Migration `060_auth_password_resets.sql` stores tokens hashed at rest
  (SHA-256 of a 32-byte CSPRNG secret; the raw value is never persisted), with
  a one-hour TTL, a UNIQUE hash, and atomic single-use spend — the same
  `consumed_at IS NULL` verdict law as `auth_refresh_grants`, pruned by the
  same KeySweeper batch law. The forgot leg answers the byte-identical
  "If that account exists…" ack whether or not the address resolves (unknown
  emails consume one login-budget unit and audit a fingerprint, so neither the
  body nor the limiter budget leaks existence); confirming requires the policy
  check before the spend, and a winning spend rotates the secret through the
  Argon2id SSOT, retires every other outstanding token of the account, revokes
  ALL active device sessions (`password_reset`), and audits
  `user.reset_password` with `self_service`/`reset_token` context. Because the
  hub has no mail transport, the raw token surfaces only on the AUTH log
  channel for operator hand-off during rollout — the README FAQ now states
  that honestly and keeps the admin `POST /api/v1/admin/users/{id}/
  reset-password` path as the practical fallback. Routing, openapi operations,
  route-composition/manifest pins, and `README.md` carried through.
  Finding phlix-hub-once-064 (low).


- Added an admin OAuth client management surface so operators can onboard clients
  without shell access: `GET /api/v1/admin/oauth-clients` (listing),
  `POST /api/v1/admin/oauth-clients` (register/re-register), and
  `POST /api/v1/admin/oauth-clients/{id}/disable`, all behind the shared
  AuthMiddleware + AdminMiddleware pair (401 `auth.required` / 403
  `auth.not_admin` byte-identical frames, zero new wire codes). The HTTP surface
  rides the same `OAuthClientRegistry` as the console commands: same upsert
  replace-and-re-enable semantics, same newline-in-URI and unknown-scope
  refusals, same 32-byte generated secret returned exactly once (a generated
  `client_secret` appears only in its 201 response, never in logs or audits;
  a supplied secret is never echoed). Disable answers `tokens_revoked: false`
  honestly — token revocation stays the shell's `--revoke-tokens` opt-in.
  `docs/oauth-client-admin.md` records the CLI-vs-HTTP parity table and the
  three documented divergences; `openapi.yaml` carries the three operations.
  Finding phlix-hub-once-066 (medium).


### Unreleased

- Requests: `markAvailable` is now the availability funnel — on a won approved-to-available transition it delivers `notifyAvailable` through a second, ADMIN-queryable sink (pull-model, no push fan-out): each lifecycle notice (submitted/approved/rejected/available) now also stamps an `audit_logs` row attributed to the requesting member (event `request.*`, resource = request id, context carries title/message); the audit-log read route is registered admin-only (auth + admin middleware — a member gets 403), so what the requesting member observably sees is the request-list status ('available' rows). The HUB-log sink is unchanged; audit-stamp failure degrades to a warning and never loses the log line or a completed transition. `notify*` calls from the controller now carry the request id for resource attribution.
- Requests: new `checkAvailableRequests()` sweep + `bin/phlix requests:check-availability` console command (operator cron) — the observation site: approved movie/series requests are promoted to available when Radarr reports the movie imported (`movieFile` present) or Sonarr reports episodes on disk (`statistics.episodesFileCount > 0`), matched by TMDB id. At lane start a repo-wide grep found NO pre-existing hub transition source feeding `available`, which is what made the pair dead; the CLI is now that source. Unconfigured or unreachable arr backends degrade to per-type skip with warnings; nothing approved short-circuits before touching arr; the command exits nonzero on catastrophic sweep failure.
- Requests: `RequestNotification` delivery truth rotated — the class previously self-declared "logged, not delivered / no user was notified" (zero-caller finding phlix-hub-once-003 + sink finding 005); it now states the two real sinks (hub log + admin-queryable audit trail attributed to the member — not member-queryable, pull-model) and keeps the product-gap note that push channels (email/push/WebSocket fan-out) remain absent.
- Requests: container wiring — `RequestNotification` gains the `AuditLogRepository` sink and `RequestManager` gains the notification seam at the container boundary, matching the constructor tails.


### Fixed
- Library shares are now server-scoped (finding phlix-hub-tunnel-001, high). The
  `library_shares` UNIQUE key `uk_library_share (owner_user_id, collaborator_user_id,
  library_id)` omitted `server_id`, so a second server's all-libraries (`''` sentinel)
  grant to the same collaborator collided with the first server's live row and returned
  a permanent 409, and re-granting a revoked tuple on a different server re-homed the
  revoked audit row onto the new server (`reactivateShare` rewrote `server_id`).
  Migration `064_library_shares_server_scoped_uk` widens the constraint to
  `(owner_user_id, collaborator_user_id, server_id, library_id)`
  (`uk_library_share_server_scoped`), shape-probed and idempotent on every apply
  history; `LibrarySharingHandler::findAnyShareByTuple()` now filters on `server_id`,
  and `reactivateShare()` refuses a cross-server reactivation (it only ever updates the
  revoked row in place — the row's `server_id` is an audit fact and is never rewritten).
  The duplicate-key belt is re-scoped to its remaining honest purpose: mapping an
  out-of-band raw-SQL/restore INSERT racing the same server's tuple to the byte-identical
  409. Invite-link redemption forwards the invite row's `server_id` unchanged; the `''`
  all-libraries sentinel now occupies its own server-scoped tuple.

Migration count: the hub README's 052–062 note advanced to 052–064.


- Fixed (phlix-hub-tunnel-017): `LibrarySharingHandler::updateSharePermission()` and `::revokeShare()` no longer discard the UPDATE's affected-row count — the write is now the authorization verdict. A share revoked or deleted concurrently between the snapshot read and the write answers 409 "Share changed concurrently — retry" instead of a 200 backed by an audit-log line for a write that never landed (mirrors the existing reactivate-share discipline). The sequential double-revoke stays silently idempotent at the read guard. Because MySQL reports CHANGED rows, the permission write's zero verdict is resolved by a liveness re-read under the same authorization arms plus value equality: a live row already carrying the requested permission converges silently (idempotent client retries never deadlock in 409), while a genuinely lost race still refuses (review round-1 minor).
- Fixed (phlix-hub-tunnel-048): share writes now authorize the server's CURRENT owner, not just the grant-snapshot owner. `revokeShare()` refuses 403 "You do not own this server" once `servers.user_id` has moved (probe before the write), and both `revokeShare()` and `updateSharePermission()` bind the current-owner fact inside their UPDATEs via a `JOIN servers` — a transfer racing the probe window lands as a refused no-op. Post-transfer policy documented on the methods: transferred servers keep existing share rows as audit facts; the outgoing owner is locked out of every share write the instant ownership moves; cleanup of ex-owner rows is a transfer-hook follow-up.
- Fixed (phlix-hub-tunnel-025): `getDistinctLibrariesForServer()`'s collaborator arm now answers the direction its docblock always promised — libraries shared TO the requesting user on that server (`collaborator_user_id` bound), live rows only (`revoked_at IS NULL` plus the PHP-clock expiry predicate every other share read applies). It previously filtered `owner_user_id`, which could only ever return rows the owner arm already served; latent for any future caller that reached the arm (wire today 403-gates non-owners). New law-pin tests cover both arms' SQL, the concurrent-revoke 409, the transferred-server 403, idempotent revoke silence, and the '' wildcard-never-surfaces convention.


- Fixed (phlix-hub-tunnel-018): invite-link revocation is now durable. `revokeInviteLink()` rewrote the counter (`max_uses = use_count`), so a redemption that failed after its burn ran its refund (`use_count = use_count - 1`) and resurrected the revoked link to a redeemable state. Migration `066_invite_links_revoked_at` adds `invite_links.revoked_at INT UNSIGNED NULL` (guarded COLUMNS probe) with `idx_invite_revoked_at` (guarded STATISTICS shape probe, the 051 prune-index rationale), DELETE now stamps `revoked_at = COALESCE(revoked_at, :now)` (first-revoke time survives re-deletes), and both the burn and refund UPDATE predicates carry `revoked_at IS NULL` — a refund can never revive a revoked row, and redeem refuses 410 "Invite link has been revoked" on the durable fact (checked before the expiry fact). The `InviteLink` DTO carries `revoked_at` on the wire payload with `isRevoked()`/`canUse()` ranking it first; openapi documents the field and folds revoked into the redeem 410 description.
- Fixed (phlix-hub-tunnel-030): the first-ever invite grant renders the server's declared library name instead of the `'Shared Library'` sentinel. `getLibraryName()` consulted only `library_shares` — which has no row yet on the first grant for a library — so the collaborator's share row was created under the placeholder while `server_libraries.library_name` held the real name. The lookup now reads `server_libraries` first, falls back to the existing share-row name, and keeps the sentinel only when neither source has it.

Migration count: the hub README's 052–065 note advanced to 052–066.


### Fixed
- `library_id` column typing is normalized to `CHAR(36)` across the hub
  (finding phlix-hub-tunnel-033, low). The library identity was declared two
  ways — `CHAR(36)` on `shared_libraries`/`server_libraries` (003/031) but
  `VARCHAR(255)` on `library_shares`/`invite_links` (009/010) — so every
  cross-table library equality rode MySQL's implicit type coercion. New
  migration `065_library_id_char36_normalize` (049/059/064 guarded family)
  narrows the two outliers and carries repair-on-divergence probes for the
  two by-birth columns; each column keeps its own nullability, preserving the
  documented wire convention: the `''` all-libraries sentinel on
  `library_shares` (NOT NULL) versus NULL "no library picked" on
  `invite_links`, unified to `''` only at redemption. The base DDL of
  009/010/003/031 is untouched (checksums held); the migration is a no-op on
  every healthy chain and fails loud, operator-described, on any stored
  value wider than 36 characters. `LibrarySharingHandler` and
  `SharedLibraryDto` docblocks now record the typing and sentinel convention,
  and the share payload note tells consumers to treat `''` as the wildcard,
  never as an identifier.

Migration count: the hub README's 052–064 note advanced to 052–065.


### Unreleased — Federation handshake ordering: post-proof identity bind, pre-auth DB silence

- **Master `hub_hello` is now STATELESS (no pre-auth DB writes).** The HELLO leg
  no longer binds `leaf_hub_id`, no longer registers a federation session row and
  no longer flips `federation_peers.status` to `connected`. It only negotiates the
  version, checks the peer's registered key/row/status, refuses a mismatch against
  an ALREADY-BOUND identity, and begins the in-process handshake with a fresh
  ceremony UUID as its handle. A churned socket cannot amplify HELLOs into DB
  writes (extends the M-HUB-11 law that already governed the version gate).
- **Identity binding moved to the signed `hub_hello_auth` proof.** `leaf_hub_id`
  is persisted via `setPeerLeafHubId()` only after the leaf's Ed25519 signature
  over `{session_id, nonce, leaf_hub_id}` verifies against the peer's registered
  public key — the master now mirrors the leaf's proof-before-claims posture
  (H-4). For an already-bound row the mismatch check still refuses (audited).
- **Order inside `handleHelloAuth` is now: carrier check → consume → SIGNATURE
  VERIFY → identity reconcile (bind or refuse) → markVerified → persist.**
- **Pre-proof refusals are audit-DB-SILENT.** `handshake_stale_connection`,
  `handshake_unknown_or_replayed` and `handshake_proof_failed` refusals come from
  writers the crypto never authenticated, so they write ZERO audit rows — they are
  loud in the relay file log with an explicit `audit => suppressed-pre-proof`
  marker instead. Post-proof refusals (`handshake_identity_mismatch` over a
  verified signature, `handshake_connection_superseded`) keep the full
  `logHubConnect(false)` + `logFailedAuth` trail.
- **Session/status persistence happens exactly at verification.** After a
  verified proof: `registerSession()` + `updatePeerStatus(connected)`, then the
  share push and the success audit — same writes, now behind the proof.
- **Heartbeat no-op during a fresh ceremony.** With no session row before
  verification, a heartbeat mid-ceremony would previously take the zombie
  `session_expired` close path; `handleHeartbeat` now returns while a
  non-stale pending handshake exists. New
  `FederationSessionManager::hasFreshPendingHandshake()` (inverse window of
  `isPendingHandshakeStale`) backs the gate; the 30s stale arm still reaps
  half-open ceremonies.
- Docs: `docs/websockets.md` AUTH-step prose + `openapi.yaml` :8805 handshake
  rows updated (stateless HELLO, proof-bound identity, pre-proof audit silence,
  fresh-ceremony heartbeat no-op). `getPeerById`/`setPeerLeafHubId` docblocks
  re-anchored to the new bind site.
- Tests: HELLO persistence pins flipped to never(); new pins for proven-payload
  binding (call-ordered), post-verify session/status counters, fresh-ceremony
  heartbeat no-op; ceremony test replay expectation now zero audit rows and the
  opaque ceremony handle.

Files touched beyond the step roster (disclosure): `src/Federation/FederationSessionManager.php`
— gained `hasFreshPendingHandshake()` only; the step named FederationFrameHandler's
heartbeat gate, and the manager method is its honest completion (not in the step's
lock list, single additive public method, zero behavior change elsewhere).


### Fixed — federation flap-DoS: verified incumbent cannot be evicted by unverified newcomer (S-tunnel-06)

A leaf hub's route `hub_id` is public information, and until now ANY new
socket presenting the same id on `ws://:8805/relay/federation/{hub_id}`
CLOSED the incumbent — including a fully verified one — and the replace
path dropped the H-4 verified stamp as collateral. An attacker who only
knew a peer's id could therefore flap the legitimate verified link every
reconnect window (the 10/60s/IP connect limiter slowed it, never
stopped it).

`FederationConnectionManager::addConnection()` now returns a bool and
REFUSES displacement while the registered socket holds a live verified
stamp: incumbent, stamp and maps survive untouched, and the controller
closes the newcomer with the machine reason
`verified_incumbent_present` before writing any per-connection state.
Replacing a still-unverified incumbent keeps the previous
close-and-replace rule, and a successor after the incumbent's
legitimate departure still starts unverified — proof never
transfers. Refusals are counted (`getEvictionRefusals()`,
process-local like the connection maps) and warning-logged with the
first-plus-every-20th throttle on the RELAY channel; no audit-DB row is
written because the refusing socket has no proven identity yet.

Findings closed: `phlix-hub-tunnel-010`.


### Fixed
- `FederationPeerManager::isTextFrame()` no longer parses. The classifier used
  to run `Json::decodeInbound()` at the DEFAULT 512-level depth on every
  arriving payload purely to answer the text/binary yes/no: hostile garbage
  frames forced the deepest parse the decoder allows for the cheapest outcome
  (a free drop at the shape gate), and legitimate frames were then parsed a
  SECOND time at depth 4. Classification is now a pure byte sniff
  (first byte `{`/`[` = text candidate; `json_encode` output never leads with
  whitespace, and the `0x00` binary envelope head cannot collide with a
  delimiter), so any inbound payload pays at most ONE bounded depth-4 parse
  at `isProtocolShapedFrame()` — the shape gate remains the authority on
  whether a candidate is protocol-shaped and chargeable. Disclosed delta:
  whitespace-prefixed JSON is no longer classified text; no estate producer
  emits it, and such a frame now free-drops (link untouched) instead of
  charging a hit. The leaf-side validate-then-charge order is deliberately
  kept (charging refusals would restore the review-hub__asphp R2 DoS lever).
- `FederationWorker::onMessage()` (master side) no longer lets unverified
  sockets burn a victim leaf's frame budget. The claimed hub id's identity
  bucket (`federation_frame:<hub_id>`, 120/60 s) is now charged ONLY by the
  socket that actually carries the H-4 verified stamp for that id
  (registered connection identity + `FederationConnectionManager::isVerified`);
  every other (pre-verification) socket charges its own trusted client-IP
  bucket (`federation_frame_ip:<ip>`), and a socket that can be attributed
  neither way dispatches UNCHARGED (fail-open). Forging a victim's hub id can
  now only burn the forger's own IP headroom. The three keyspaces
  (`federation_frame:` / `federation_frame_ip:` / leaf-side peer id) are
  disjoint by prefix.
- The trusted client IP is now resolved ONCE per connect
  (`FederationWorker::resolveClientIp()`) and feeds BOTH the connect bucket
  and the pre-verification frame bucket, so a thrower cannot be charged
  differently on the two gates; a resolver throw is named on the log and
  leaves the connect unlimited (R2 arm of the M-HUB-14 law preserved).

### Tests
- `FederationWorkerRateLimitTest`: pre-verification keying law re-pinned
  (per-IP, not claimed-id); 5 new tests — attacker-IP bucket never the
  claimed identity bucket, verified socket charges the identity bucket,
  superseded socket falls back to its IP bucket, unattributable socket
  dispatches uncharged, connect/frame buckets share the resolved IP (XFF).
- `FederationPeerManagerFrameBudgetTest`: source-law pin (classifier is
  parse-free; zero default-depth `Json::decodeInbound` sites remain),
  candidate classification table, deep-nested junk costs one bounded parse
  and drops free, whitespace-prefixed frame now drops free.

### Tests (fix round r1)
- `FederationWorkerRateLimitTest`: added
  `testRegisteredButUnverifiedSocketChargesIpBucketNotIdentity` — the
  registered-but-unverified window (controller `addConnection` done, H-4
  stamp not yet laid) must charge the IP bucket, never the claimed-id
  identity bucket. Review round r1 mutation M1 (dropping the `isVerified`
  arm of `frameBucketKey()`) previously kept the whole suite green; it now
  reddens exactly this pin (proved in-clone: 1 failure, the new test).
  Test-only; src unchanged.


- Federation dial-side TLS posture (findings phlix-hub-tunnel-042/-028, step S-tunnel-08): a leaf→master dial of a peer configured with a plaintext `http://`/`ws://` scheme no longer downgrades in silence — `FederationPeerManager::buildMasterDialPlan()` now emits a rate-limited SECURITY advisory on the RELAY channel (at most one per `PLAINTEXT_DIAL_ADVISORY_WINDOW_SECONDS` = 300s window, so the 5..60s reconnect ladder cannot spam it) that names the raw configured URL, the H-4 ceremony's unbound-to-TLS gap, the proxy-fronted topology where plaintext is intended, and both ways out (peer URL to `https://`, or the mandate). `HUB_FEDERATION_REQUIRE_TLS` now fails BOTH ends of the link closed: with the mandate enabled, a plaintext leaf dial throws before any socket is opened — the refusal rides the three existing dial escape sites (boot catch, reconnect tick, push-channel command), logs loudly, and re-arms the backoff chain; TLS and bare-host (legacy secure-by-default) masters are untouched by the mandate. One operator env, one posture, both directions — mirroring `FederationWorker::tlsBootPosture()` on the listener side; the dial side reads the env directly (like the `PHLIX_FEDERATION_CA_BUNDLE` law) with the exact config truth table, no new config key.
- `FederationHandshake` class docblock records the deferred channel-binding design: the canonical bytes deliberately bind no TLS channel material (RFC 5929); adding a channel-binding fingerprint is a hub↔hub wire change gated behind a `PROTOCOL_VERSION` bump under the M-HUB-11 negotiation law and is deliberately not funded here (finding phlix-hub-tunnel-028).
- Docs/spec/config surface: `docs/websockets.md` `:8805` section gains the **Dial-side TLS posture (leaf end)** paragraph; `openapi.yaml` `x-phlix-websockets` `:8805` entry gains a `tls:` field (listener TLS + dial posture in one row, mirroring the `:8802` shape); `config/server.php` federation comment records that `federation_require_tls` now mandates bind AND leaf dials.
- Test law pins (in `tests/Unit/Federation/FederationMasterTlsDialTest.php`, mirroring the inbound `FederationWorkerTlsPostureTest` shape): posture truth table, advisory/refusal wording duties, mandate env truth table pinned equal to the config key's shape, fail-closed refusal asserted at the real `buildMasterDialPlan()` seam with the exact refusal message, warn-exactly-once-per-window with window-rotation re-arm, TLS/bare-host masters silent under the mandate, and a wiring law that the dial-plan branch actually consults the posture machine.


### Fixed
- The `phlix.federation.master_push.command` envelope gained a sixth field,
  `push_secret` (`FederationPushProtocol::COMMAND_SECRET_FIELD`). The broker
  socket on `127.0.0.1` is reachable by ANY same-host process, and before this
  change any such process could inject push commands into the `:8805`
  subscriber. Blast radius was bounded (the dispatcher re-applies the H-4
  `isVerified` gate per target, so commands could not forge links — only
  force re-pushes of already-entitled data), but the access control belonged
  on the broker itself, not only behind it.
- The master mints (or adopts) the secret ONCE, pre-fork, as the very first
  act of `FederationWorker::start()` (`handoffPushSecret()`, before even the
  M22 TLS posture decision): `bin2hex(random_bytes(32))` exported via
  `putenv` + `$_ENV` + `$_SERVER` under `HUB_FEDERATION_PUSH_SECRET`
  (`COMMAND_SECRET_ENV`), so every forked child — the `:8805` federation
  worker AND the HTTP workers running `FederationPushBridge` — inherits the
  identical value through the process environment. An operator-pinned
  non-empty `HUB_FEDERATION_PUSH_SECRET` is adopted verbatim instead
  (restart-stable secret, same idiom as the other env-first secrets).
- `FederationPushDispatcher::onCommand()` verifies the secret FIRST, before
  any field parsing: a supplied secret that is absent, not a string, or does
  not `hash_equals` match the expected value is refused with a warning and NO
  reply (the publisher's reply timeout degrades to `false` exactly as for the
  malformed-command doctrine; the supplied/expected values are never logged).
  A dispatcher configured with NO expected secret at all (no ctor param, no
  env) fails CLOSED — every command is refused with a loud error naming the
  missing mint handoff. There is no production shape that reaches a dispatcher
  without the handoff (master `start()` precedes every fork), so fail-closed
  can only fire on misconfiguration, never on a live link.
- `FederationPushBridge` (HTTP-worker publisher) always carries the field:
  resolved from its ctor override or the environment, published as the sixth
  envelope key (empty-string marker when unconfigured, so the wire shape is
  uniform; the dispatcher-side verification is the authority). Both classes
  keep ctor-override-else-env resolution, so container wiring needed no edits.

### Tests
- New `FederationPushDispatcherTest` (11 pins): field/env-name contract,
  correct secret crosses the gate (leaf-family offer with no peer manager
  wired returns the one `delivered:false` reply that proves execution),
  missing / foreign / non-string secrets refused with zero replies,
  fail-closed dispatcher (param null + env cleared) refuses even a
  fully-shaped command, env adoption for both dispatcher and bridge, bridge
  six-key envelope order pin, and `handoffPushSecret()` shape law — 64-hex
  mint, exported to `getenv`/`$_ENV`/`$_SERVER`, idempotent second call,
  verbatim adoption of an operator-pinned value, and minting even when
  `start()` later throws (refusal path cannot strand the children secretless).
- `FederationPushChannelRoundTripTest`, `FederationLeafLinkOwnershipTest`,
  `FederationWorkerExceptionBarrierTest`: wired through the shared-secret
  seam (new ctor args + `push_secret` in hand-built envelopes); the
  round-trip malformed-field provider now iterates all six envelope fields
  and the key-set pin asserts the six-field order including `push_secret`.
- `scripts/parallel/test-durations.json` re-blessed from a full serial Unit
  profile (single new key for this lane's file; host-noise values rotate as
  in prior blesses).


### Fixed
- RelayProxyBridge reply delivery is now a SINGLE bounded deliverer that fails
  LOUD (finding phlix-hub-tunnel-003, high). `onReply()` previously spawned a
  fresh coroutine fiber for EVERY overflowing reply phase, each retaining its
  full ~64KB payload — so a slow consumer could grow an unbounded backlog that
  defeated the 32-slot stream channel the buffer bound existed to enforce, and
  cross-phase ordering rested on an unspecified fiber wake order. Worse, when
  a spawned deliverer's push timed out, `dropReply()` silently untracked the
  request: the consumer's stream then ended TRUNCATED behind an already-sent
  200 head with no signal on the wire or in the logs beyond a warning. The
  bridge now keeps at most one deliverer per request (a `delivering` token
  gates creation), parks subsequent overflowing phases in a per-request FIFO
  capped at `REPLY_OVERFLOW_QUEUE_CAPACITY` (32 — total bridge-held bytes per
  request are now actually bounded: 32 channel slots + 32 queued phases of
  ~64KB fragments), and on exhaustion fails the delivery EXPLICITLY from the
  single failure point `failReplyDelivery()`: the pending entry is dropped,
  the reply channel is closed (waking the consumer), `relay_reply_drops` is
  counted, and the streaming consumer turns the explicit failure into an
  observable response — a synthesized 502 carrying the
  `server.relay_unavailable` error envelope when nothing has been written
  yet, or an abort() of the connection after the head — instead of a silent
  mid-stream truncation. Late frames arriving after a marked failure are
  refused absorption at the `onReply()` door so the failure cannot be undone,
  and the consumer's `finally` clears the marker with the other per-request
  state. The deliverer drains its queue in strict order, retires cleanly when
  the consumer tears down first, and never re-delivers after its entry was
  dropped. Pinned by unit tests: fiber spawn count (at most one deliverer
  ever — later phases queue behind the parked one with zero extra channel
  pushes), queue bound + explicit fail at capacity, in-order drain and quiet
  retire, the 45s push-timeout failure arm, and the end-to-end overflow
  stream test asserting the client sees head→31 bodies→abort with the drop
  counted and every bridge map emptied.
- A throwing relay publisher no longer leaks the pending request entry and
  its Channel (finding phlix-hub-tunnel-035, low). `request()` and `stream()`
  registered `$this->pending[$requestId]` and published the REQUEST_EVENT
  BEFORE entering the `try` whose `finally` performed the teardown, so a
  publisher that threw (broker down/rejected) propagated out with the entry
  and channel still owned — a permanent leak per failed proxy call on the
  count=1 HTTP worker, accumulating until the channel pool starved. The
  publish call now runs INSIDE the guarded block; the registration stays
  before it (a reply echoing in during the publish window must find its
  channel), and the `finally` remains the single teardown point, now clearing
  all four per-request maps (pending/delivering/overflow/replyFailed) plus
  closing the channel. Pinned by tests that drive a throwing publisher
  through both entry points and assert zero residue in every map and nothing
  written to the response sink.


### Added / Fixed (S-tunnel-11: relay proxy aggregate ceilings + symmetric cancel teardown)

- RelayProxyManager now enforces three aggregate admission ceilings in
  `onRequest()` BEFORE creating any pending entry (finding hub-tunnel-012):
  total pending request count (`maxPendingRequests`, default 256), total
  buffered-body bytes resident across all requests (`maxPendingBytes`,
  default 100 MB — the per-request H-3 cap alone multiplies against the
  ~600 req/60 s relay rate limit into unbounded resident memory on the
  count=1 relay worker), and concurrent in-flight requests per
  authenticated user (`maxPendingRequestsPerUser`, default 64, keyed off
  the `X-Phlix-Relay-User` header with no database involvement — closing
  the hole where a member WITHOUT a `relay_user_quotas` row was treated
  as unlimited by the HTTP-worker quota check). Refusals reply the
  registered `provider_unavailable` 503 shape (no new error codes minted)
  and count into the relay error metrics; 0 disables any gate.
- Buffered BODY appends now track their contribution to the aggregate
  byte counter, and the counter is released by EVERY terminal path via a
  single `dropEntry()` teardown; the absolute
  `MAX_STREAM_DURATION_SECONDS` sweep ceiling now bounds buffered entries
  too (previously stream=true only — a steadily-dripping paired server
  refreshed the inactivity clock forever).
- `cancelRequest()` drops BOTH the pending entry and the
  `clientToRelayRequestId` reverse entry symmetrically via `dropEntry()`
  (finding hub-tunnel-036); `onCancel()` no longer pre-unsets the reverse
  entry. Legacy reflection-injected entries lacking the tracking keys are
  accounted as never-counted (no negative-counter drift).
- ServerProxyController carries a controller-local note: the
  quota-row-gated `maxConcurrentStreams` cap governs HTTP-worker stream
  slots only; the relay worker now enforces aggregate + per-user
  in-flight ceilings at admission regardless of quota-row presence.
- Tests: RelayProxyManagerTest +8 (count/bytes/per-user admission 503s,
  aggregate overflow 502 + cancel frame on append, buffered absolute-
  duration sweep, direct-cancel both-maps symmetry, teardown counter
  restoration, untracked-entry anti-regression pin);
  RelayProxyManagerWiringTest +1 DI-ceiling-defaults pin.


### Unreleased — S-tunnel-12: post-upgrade first-message deadline + guard fire() log safety (2026-12-02)

### Security / reliability (phlix-hub-tunnel-011, Medium)
- Relay (hub): the inbound handshake guard previously covered only the pre-101
  window. After a successful WebSocket upgrade the :8802 relay worker waited for
  the server HELLO frame with no deadline, so a silent post-upgrade socket held
  one of the hub-wide connection slots forever (IdleReaper scans tunnels, not
  connections; the relay_connect limiter caps rate, not count; the vendored WS
  protocol has no ping/pong timeout). `InboundHandshakeGuard` now exposes
  `armFirstMessageDeadline()`: `RelayWorker::onWebSocketConnect()` arms a
  one-shot first-message timer (same `HUB_RELAY_WS_HANDSHAKE_TIMEOUT_SECONDS`
  knob, 0 disables) after the rate-limit refuse branches, and the first frame
  arriving in `onMessage()` cancels it (identity-gated, idempotent). A silent
  upgraded connection is now closed with a `first_message_timeout` warning.
  :8803 (`ClientRelayWorker`) and :8804 (`SyncPlayRelayWorker`) are unchanged by
  design — both authenticate at upgrade time and are immune to this window.
  The FederationWorker :8805 leg of the step is SKIPPED: its prerequisite
  S-tunnel-09 never landed (zero git hits for its step id), so the Federation
  surface keeps its existing compose/cancel shape untouched.

### Hardening (phlix-hub-tunnel-037, Low)
- `InboundHandshakeGuard::fire()` log writes are now contained: the warning
  emission and the close-threw error emission run through a new
  `emitGuardLog()` helper. If a log write throws inside the one-shot timer
  callback the slot is still released and the socket is still closed; a
  last-resort `error_log()` breadcrumb records the failed write instead of
  killing the count=1 worker (repo idiom: StructuredLogger::warnOnce).

### Tests
- InboundHandshakeGuardTest: renamed re-arm expectations (upgrade cancels the
  pre-101 deadline then re-arms the first-message deadline); new coverage for
  close-on-silence, cancel-release, zero-bound disables, and throwing-logger
  containment with error_log fallback verification.
- RelayWorkerTest: new coverage that upgrade arms the deadline and HELLO
  cancels it (late fire inert), and that a rate-limited upgrade arms nothing.
- Guarded-worker structural pins updated: bare-cancel sites RelayWorker 3
  (upgrade / first-message-arrival / onClose), ClientRelayWorker and
  SyncPlayRelayWorker stay 2; `armFirstMessageDeadline` appears exactly once
  in RelayWorker and zero times in the two immune workers.

### Notes
- Battery: 108 tests / 588 assertions green (`--filter
  'InboundHandshakeGuard|RelayWorkerTest'`); 90 tests trigger the pre-existing
  "no expectations configured" PHPUnit-notice class (baseline 88/102; +2 are
  new tests using the same shared container/helper style, no opt-out added so
  the existing class stays visible). phpcs PSR12, phpstan, psalm clean.


- Relay interval accounting now reads one process-shared, hrtime-anchored monotonic clock (`Phlix\Hub\Common\Time\MonotonicClock`): the token-bucket default clock, tunnel open/frame stamps and staleness checks, the proxy manager's stream seeds, inactivity refreshes, sweep ages and time-to-first-byte samples, and the inbound-handshake guard's elapsed logging all move off wall-clock reads (finding phlix-hub-tunnel-006). An NTP step can no longer silently freeze or gift token refills, early-kill or live-extend relay streams, or emit negative latency samples into the relay-latency histogram; TTFB is additionally clamped non-negative with a dedicated regression pin. Readings stay epoch-comparable, so persisted/logged second-granularity stamps keep their historical meaning.


- Tunnel HELLO is now fail-closed: a relay tunnel built without an `EnrollmentJwtService` refuses every HELLO (warning log + `close('unauthorized')`) instead of admitting it unvalidated — the null-validator "skips validation" test-only affordance is retired (phlix-hub-tunnel-004, S-tunnel-14). `validateHelloJwt()` fails closed on a missing validator; the production DI path already injected the real service (`HubServicesProvider` unchanged). HELLO-activating test fixtures (RelayWorker, RelayWorkerObservability, RelayProxyManager, ServerProxyController, Tunnel) now wire permissive validator doubles, and `TunnelTest` pins the new refusal (null service → CLOSED, never registered, never acked).


- **Relay DATA pass-through (tunnel-014):** server→client DATA frames are now forwarded with the exact wire bytes the decoder consumed instead of being re-encoded from the decoded frame. `FrameDecoder::decodeAllWithRaw()` pairs each frame with its byte-identical raw slice; `Tunnel::sendToClient()` forwards that slice verbatim (the historical re-encode remains for self-generated frames, which produce identical bytes). Eliminates ~4 buffer copies per frame at relay throughput.
- **Cursor decode (tunnel-038):** `FrameDecoder` now advances a read cursor and compacts the buffer at most once per public call, replacing the per-frame whole-buffer re-slice — draining a batched message is O(N) instead of O(N²) across up to the 4096-frame sanity cap.
- **Lazy shared encoder (tunnel-039):** `FrameEncoder` static helpers route through one lazily-built `FrameEncoder::sharedInstance()` instead of allocating a fresh encoder (and throwaway `FrameDecoder`) on every call.
- **Sequence range law (tunnel-052):** `pack('N')` silently masked out-of-range sequence numbers. The single byte-emitting encoder now refuses any seq outside uint32 loudly, and new `FrameEncoder::encodeFederation()` refuses federation-bound seqs at or above 2²⁴ (the head-byte `0x00` the receiving `:8805` shape screen requires), so a law-abiding federation frame can never be shapelessly dropped at the peer. All federation senders are switched to `encodeFederation()` (same bytes for every seq they actually emit — all 0): the DATA + HEARTBEAT legs in `FederationPeerManager`, `FederationPushDispatcher` and `FederationMasterPusher` (r1 landing), plus — completed by the S-tunnel-15 r2 fix — the binary DISCONNECTED (`closeZombieLink`) and DATA (`pushLibrarySharesToLeaf`) legs of `FederationFrameHandler`, so the seq law is genuinely universal on federation connections. A `FrameEncoderTest` sender-census source gate pins the enumeration against regression.
- **Zero wire change:** every admitted frame emits byte-identical bytes before and after; the pinned cross-repo wire corpus is untouched. Tests added: `FrameDecoderTest` raw-slice + cursor/compaction pins, `FrameEncoderTest` shared-instance/static-parity + federation cap pins, `FrameWireCorpusTest` 2²⁴ round-trip + loud out-of-range pins, `TunnelTest` byte-identical pass-through + no-re-encode-spy + backlog verbatim pins.


- Live-mount revalidation sweep on `:8803` and `:8804` (phlix-hub-tunnel-009):
  token validation used to be connect-time-only, so a rotated, revoked or
  expired relay credential — or a server whose ownership transferred — kept
  its authenticated live mounts for the socket's whole lifetime (the
  silent-client reaper never reaches an actively heartbeating session). Each
  worker now arms a ~60 s sweep (`REVALIDATION_INTERVAL_SECONDS`, the
  `IdleReaper` cadence family) that re-validates every live mount's bound
  token with ONE batched `IN()` read
  (`ClientRelayTokenService::validateActiveHashes()`) plus a per-server
  ownership re-check. Severed mounts close with the SAME bundled `4401` the
  connect-time refusals use — reasons are logged server-side only, so the
  wire stays silent as an enumeration oracle (the M-HUB-17 law). The sweep is
  fail-open by design: an unreachable token service or server-info handler is
  not evidence of revocation and skips its tick. The `:8803` sweep map is
  metrics-independent (the pre-existing live-connection map only populates
  when metrics are enabled); the silent-client liveness/reap path is
  untouched.


- SyncPlay relay sockets now own the WebSocket control-frame size invariant
  instead of relying on the vendor's pre-dispatch rejection: a ping whose
  payload exceeds the RFC 6455 single-byte length cap (125 bytes) is answered
  with nothing but a policy-violation close (code 1008, the same close the
  federation link uses) preceded by one RELAY warning naming the server, the
  client and the payload size — never the payload bytes. Previously the
  hand-built pong frame encoded the oversize length through `chr()`, which
  aliases the 16-bit escape marker past 125 bytes; any vendor change to when
  the control-frame cap is enforced would have silently moved that malformed
  byte onto the wire. Pings at or below the cap, including the 125-byte edge,
  keep answering with byte-identical pong frames, so compliant clients see
  zero wire change.


- Ed25519 signing-key adoption now REPAIRS a group/world-readable key file to
  0600 in place when this process owns it (and says so loudly); operators who
  want zero tolerance can set HUB_STRICT_KEY_FILE_MODE=1 to refuse adoption of
  a loose key we cannot secure instead of the historical warn-and-continue.
  (finding phlix-hub-tunnel-022)
- The retained previous-key memo is bound to the sidecar's mtime: rotations
  performed by sibling workers (sidecar created, replaced, or purged on disk)
  now refresh this worker's JWKS/verification view instead of being pinned
  deaf for the worker's lifetime. (finding phlix-hub-tunnel-026)
- rotate() persists the previous-key sidecar BEFORE generating and storing the
  replacement keypair, so a crash between the two can no longer void the
  promised 24h enrollment-JWT overlap window; the sidecar carries only the
  outgoing key's public material and stays new-key-independent.
  (finding phlix-hub-tunnel-047)


- Tunnel liveness on deregistration (phlix-hub-tunnel-046, -053): a DELETE /api/v1/servers/{id} now severs the live :8802 tunnel immediately — DeregisterHandler publishes a hub-internal `phlix.relay.tunnel.close` broker event (new RelayProxyProtocol::TUNNEL_CLOSE_EVENT, no wire-protocol change) which TunnelManager handles by closing the server's active and mid-handshake (pending) tunnels, and best-effort closes the active relay_sessions row as a broker-down belt. At HELLO, a missing servers row (registerServer SERVER_NOT_FOUND) is now a structured refusal instead of an uncaught throw: the tunnel warns, closes with the existing `unauthorized` idiom, and the pending slot is cleaned without touching an incumbent (TOCTOU window covered by the sever event and consumer-side row rechecks). Per-server token epochs / jti denylists remain deferred (documented in EnrollmentJwtService).
- Test-safety cure (S-tunnel-19 review r1, Major-1): the default tunnel-sever publish is now guarded on a process-local broker marker (RelayProxyProtocol::noteBrokerConnected()/brokerConnected()/resetForTests(), recorded by Application::bootHttpWorkerChannels after the real Channel\Client::connect) — outside a Workerman event loop the vendor publish degrades to a blocking stream_socket_client probe, which warned (fail-on-warning suites) and could write real bytes from legacy three-argument DeregisterHandler tests; unconnected workers now log a skip warning and deregistration still succeeds. Minor-1: the row-gone refusal is keyed on the new RelaySessionManager::ROW_GONE_SENTINEL const instead of a duplicated message string.


- hub: JWK structural whitelist at claim time — `ClaimRequestHandler` now persists only the `{kty,crv,x,kid,alg}` member set into `server_claims.public_key_jwk` (canonical `array_intersect_key` rebuild after raw validation, so the HUB-12 non-finite guard still sees peer-typed members), an `alg` member must equal `EdDSA` when present, and the `servers` copy at claim-code time re-canonicalises the stored column (a pre-whitelist row's extras are stripped at the second write site; a stored column that is not a JSON object fails closed as the existing 400 `server.key_invalid` envelope via the `SERVER_KEY_INVALID` marker reusing `ServerClaimController::mapError` — zero new wire codes); the dedupe fingerprint canonicalises both sides, so legacy extras-carrying rows still rotate-match instead of pile-up-INSERTing (phlix-hub-tunnel-049).


- RenewHandler now throttles enrollment renewals per JWT-proven server id (`renew:<serverId>`, 10/60s worker-local bucket mirroring the heartbeat HB-4.6c keying law — an unproven id can never mint a bucket); over-budget renewals throw `RateLimitException`, answered 429 with `Retry-After` via the central Application rate-limit mapping (no controller change).
- Each successful enrollment-JWT mint writes a durable `audit_logs` row (event `enrollment_renewed`, resource = server id); a down audit database degrades the record, not the renewal, and refusals (invalid/expired JWT, unknown server, throttled) still never write audit rows.


- Enrollment JWT headers are now parsed at an explicit depth cap of 4
  (`Json::decodeInbound(..., 4)`, the `JwtHeader::kid()` small-cap precedent)
  before the signature is considered: every header the hub mints is a flat
  {alg,typ,kid} object, so a hostile over-deep header is refused by the
  parser's depth error as `malformed` pre-signature instead of driving
  unauthenticated recursive-descent parsing at the seam's 512 default — or,
  with alg/typ/kid crafted to pass, reaching sodium verification (phlix-hub-tunnel-051).


- hub: heartbeat hostname-candidates cap parity — an over-cap advertised list is now trimmed (drop-excess + warn) to the shared `ClaimRequestHandler::MAX_HOSTNAME_CANDIDATES` before the `servers.hostname_candidates_json` UPDATE and the `server_heartbeats` INSERT bind, so the column a heartbeat rewrites can never park a longer list than the claim path (M-HUB-13) could ever have seeded; the heartbeat is never rejected for an over-advertisement, and claim-path behavior is unchanged (phlix-hub-tunnel-007; the root-cause list bound in phlix-shared HostGrammar is owned by that target's lane).


- HubSettingsRepository now issues named `:param` placeholders for its
  SELECT-by-key and `hub_settings` upsert (the vendored
  bindMore()/PDO::bindParam path cannot carry positional `?` lists, so the
  previous statements were broken SQL against a real socket). The
  InMemoryHubSettingsConnection test double rejects `?`-bearing SQL and
  reads parameters strictly by name, with regression pins for both the
  repository dialect and the fake's refusals (finding phlix-hub-tunnel-005).


### Fixed
- Relay-identity purge on user delete + FK hardening (phlix-hub-tunnel-008):
  deleting a hub user LEFT ORPHANS in three tables that carry a bare
  `user_id CHAR(36)` with no database-level link to `users` —
  `client_relay_tokens` (032), `relay_user_quotas` (035) and
  `federation_admin_delegations` (028). The security shape: an orphaned
  relay-token row still satisfies `ClientRelayTokenService::validate()`'s
  join-free lookup, so identity behind a deleted user stayed live.
  `UserRepository::delete()` now hard-deletes the user's rows in all three
  tables (three named-parameter DELETEs before the `users` row itself)
  inside the caller's transaction, so the whole six-leg teardown —
  OAuth revoke, MCP revoke, session-family revoke, relay-identity purge,
  user delete — lands atomically under `deleteGuardingLastAdmin()`.
  Migration `063_relay_identity_fk.sql` makes the database the floor: an
  orphan sweep (LEFT JOIN purge) followed by a re-run-safe guarded
  `ADD CONSTRAINT ... FOREIGN KEY (user_id) REFERENCES users(id)
  ON DELETE CASCADE` for each table (`fk_client_relay_tokens_user`,
  `fk_relay_user_quotas_user`, `fk_federation_admin_delegations_user`),
  probed via `information_schema.TABLE_CONSTRAINTS` in the 041/054
  PREPARE-lineage shape. No index DDL rides along (every referencing column
  already has a leading-user_id key), no table is created, dropped or
  rewritten, and the cascade is delete-only.

### Tests
- Teardown recorders (`UserDeletionCredentialTeardownTest`,
  `LastAdminAtomicGuardTest`) extended with the `RELAY_PURGE`,
  `QUOTA_PURGE`, `DELEGATION_PURGE` legs — staged, rolled back with the
  transaction, survivor rows untouched; the store-level purge contract
  (`ClientRelayTokenServiceTest`) pins that deletion is a HARD DELETE, not
  a revoked_at stamp. `RelayIdentityFkMigrationTest` pins the migration's
  guarded shape statically; `RelayIdentityFkRealDbTest` proves on a real
  MySQL that both the raw cascade and `UserRepository::delete()` leave zero
  rows behind, other users' rows survive, and an orphan token insert is
  rejected with errno 1452 naming the new key.


- Made the `relay_sessions` supersede lifecycle honest (addresses
  phlix-hub-tunnel-016): when a re-connecting server's new tunnel is promoted
  at HELLO validation, `registerServer()` now marks the prior open row
  `close_reason = 'superseding'` WITHOUT stamping `closed_at` — previously it
  closed the row at promotion, so dashboard active-relay counts dipped for the
  whole reconnect drain-grace window (`server.relay.reconnect_drain_grace_
  seconds`) while the old tunnel was still legitimately draining and still
  accruing byte flushes. `closed_at` now lands only at the real close: the
  end-of-drain / disconnect / deregister path (`closeSession()`), the idle
  backstop (`reapStaleSessions()`), or the startup reconcile
  (`closeOrphanedSessions()`). All three finalize through one shared SQL
  `CASE` expression, so a row marked superseding becomes `'superseded'`
  (provenance survives the close) while every other close reason is written
  unchanged. `getActiveSession()` excludes superseding rows, so "the current
  session" semantics and the ServerDetail read path are unchanged.
  `TunnelManager::finalizeServerConnection()` carries a comment-only note of
  the interplay with `beginDrain()`.
- Added retention pruning for closed `relay_sessions` history (addresses
  phlix-hub-tunnel-029; migration 057's docblock had deferred retention to
  owner policy, this ships the default ruling): every idle-reaper tick,
  `reapStaleSessions()` now prunes closed rows older than a retention window
  — default 7 days, mirroring `ServerReaper::DEFAULT_HEARTBEAT_RETENTION_DAYS`
  — in a bounded batch of 1000 via the same two-phase, deadlock-soft pattern
  as the heartbeat sweep: `SELECT id ... ORDER BY id LIMIT 1000` (range scan
  backed by 057's `idx_relay_sessions_closed_at`), then `DELETE ... WHERE id
  IN (...)` on the exact primary keys. Open rows (including superseding ones)
  are never deleted; a batch that selects nothing issues no DELETE. The pruned
  count is logged separately and the method's return contract (sessions
  closed by the stale sweep) is unchanged, so existing `IdleReaper` logging is
  unaffected. The prune phase is guarded (S-tunnel-26 r1): a throwing tick
  (e.g. a lost 1213/1205 race) is logged and never swallows the already-
  committed reap count — the next reap tick re-selects the same batch, so
  cadence, not an in-tick retry ladder (private in ServerReaper), is the
  recovery. README's data-model table carries the new lifecycle + retention
  posture row.
- Tests: supersede-ordering test re-pinned to the honest mark (`'superseding'`
  without `closed_at`, transaction order law kept); the reap, close-session
  and orphan-reconcile tests assert the `CASE` finalize shape and the prune
  SELECT/DELETE pair; a new test proves expired closed rows are pruned inside
  the window with colon-free keyed placeholders and that an empty batch
  issues no DELETE.


- fix(federation): honest federation_sessions byte counters [S-tunnel-27]
  FederationSessionManager::touchHeartbeat no longer increments bytes_sent /
  bytes_received by 1 per heartbeat tick (phlix-hub-tunnel-032); the heartbeat
  UPDATE touches last_heartbeat_at only. The previously dead recordBytesOut /
  recordBytesIn sinks are now live: real strlen(frame) volumes are attributed
  BY PEER ID at all seven leaf outbound sites and the leaf inbound funnel in
  FederationPeerManager (new recordBytesOutByPeerId / recordBytesInByPeerId
  resolve the live session row first), and master-side inbound :8805 frames are
  attributed in FederationWorker::onMessage via a fail-quiet container-resolved
  sink. Master-side bytes_sent stays 0 until outbound wiring lands in
  FederationFrameHandler (outside this step's locks) — partial-and-truthful by
  design. Retention pruning of closed rows is NOT duplicated here: it already
  ships as ServerReaper::sweepDeadFederationSessions (M-HUB-26), one sweep per
  table; reapDeadSessions and getActiveSession docblocks now cross-reference it.
  Tests: heartbeat anti-fabrication SQL pins, live-row resolution + exact
  ceremony-volume bounded-pair tests, honest-false without a live row.
  Disclosures: 9 PHPStan + 6 PHPCS corpus findings pre-exist at tip in files
  this step does not touch (RateLimitProfilesTest, ClaimServerCapTest,
  HeartbeatHandlerTest, ThemesControllerTest); FederationSessionManagerTest
  grew 4 test methods (same-file extend, no new file — no durations bless).


- `migrations/059_servers_subdomain_unique.sql`: `servers.subdomain` — the public hostname claim behind every `<label>.phlix.media` alias — is now backed by UNIQUE KEY `uk_servers_subdomain` (dropping 008's plain `ix_servers_subdomain`, shape-driven, duplicates guarded loud per the 049 channel); duplicate non-NULL labels fail with 1062 instead of silently making `DnsAliasManager::resolve()` ambiguous, and the check-then-act race in the allocator now aborts at the constraint before any DNS record is written. Unallocated (NULL) subdomains are untouched — MySQL unique semantics admit multiple NULLs. Queries keep their LIMIT 1 as belt-and-braces [phlix-hub-tunnel-031]


### Added
- `docker-boot-smoke.sh` now proves the relay listeners SPEAK their protocol, not
  just hold a socket: the gate's relay-ports check could only see the accept
  queue, so a worker that dies the moment a connection is admitted (onConnect
  fatal) still reported OPEN while the tunnel was dead (finding
  phlix-hub-tunnel-021). New registered `relay-handshakes` check runs an
  in-container WebSocket-upgrade probe against every relay listener — :8802
  answers a malformed HELLO with the `invalid_hello` reject, :8803/:8804
  answer a valid-shape token-less path with close 4401, :8805 (FederationWorker)
  answers an unknown hub-id with close 1008 — and requires 101 plus the exact
  protocol answer per port; a dead or silent worker reddens the gate.
  RELAY_PORTS joined by :8805 and the relay-ports floor is now derived from the
  port list instead of a hardcoded literal. Plant-tested: a container-side
  onConnect throw keeps fsockopen "OPEN" yet convicts `relay-handshakes`.


- Tests: the parallel test-runner core is now executed by tests. New `tests/Unit/Scripts/ParallelTestRunnerSmokeTest.php` (4 tests, 68 assertions) launches the real `scripts/parallel/run-parallel-tests.php` wrapper and `ParallelTestRunner` as child processes over synthetic bucket fixtures (`tests/Unit/Scripts/fixtures/bucket_pass_alpha.inc`, `bucket_pass_beta.inc`, `bucket_fail_gamma.inc`), pinning the exit-status relay end-to-end (0 all-green, 1 on a failing bucket, 2 on boundary rejects), the merged junit shape (`testsuites name="merged"` with exact per-bucket case counts and the failure attributed to class::method), the `FAILURES:`/`bucket #N exit` stderr digest, the pre-launch duration-cache-miss refusal (exit 2, zero buckets launched), and the unknown-runner-option reject. Mutation proof performed: flipping the runner's failure-path `return 1` to `return 0` reddened exactly `testFailingBucketRelaysExitOneNamesTheRedAndKeepsCleanBucketShape` (4 tests, 1 failure); the runner file was restored byte-identical to tip (`git diff` empty). Closes finding phlix-hub-tunnel-015 (runner core previously guarded only by static regex tests).
- CI: `scripts/parallel/test-durations.json` blessed from measured targeted serial runs — new key `tests/Unit/Scripts/ParallelTestRunnerSmokeTest.php` (1.896 s). The `DurationCacheTracksSuiteTest` guard was also red at pristine tip from foreign drift and is cured forward here: added the never-blessed `tests/Unit/Alexa/AlexaAsyncCertChainFetcherTest.php` key (0.014 s, measured) and pruned the stale `tests/Unit/Hub/RelayRouterTest.php` key (file deleted at tip). Guard suite green after bless (9 tests, 39 assertions); combined targeted run 23 tests, 136 assertions; phpstan level 9 and phpcs (PSR-12 and repo config) clean on the changed file.


- FederationHubRepository::getAllPeers() now enumerates its columns explicitly instead of `SELECT p.*`, so the migration-050 generated `public_key_hash` lookup index (and any future column) never rides the row shape into the admin projection surface; the returned row key list is pinned without it (phlix-hub-tunnel-034).


- :8802 `relay_connect` limiter now keys the trusted-proxy-RESOLVED client IP
  (`TRUSTED_PROXIES`, same `TrustedProxyResolver` as :8803/:8804/:8805) instead
  of the raw peer IP. Direct-listener default behavior is unchanged (untrusted
  peer keys verbatim, forged `X-Forwarded-For`/`X-Real-IP` inert); the delta
  binds only when an operator names the front in `TRUSTED_PROXIES`, which stops
  every server behind one front collapsing into a single 10/60s bucket.
  Closes phlix-hub-tunnel-040 [Low].


- hub: the "Shared With Me" sink guard now rides `@phlix/ui`'s hardened allow-list `safeHref` — the byte-faithful blocklist PORT in `web-ui/src/utils/shareLiveness.ts` is deleted, the page and the node liveness suite re-point onto the package export, and the allow-list gains protocol-relative, `blob:`, `file:` and `about:` refusal pins (the retired copy refused only `javascript:`/`data:`/`vbscript:`). Disclosed behavior change: a `mailto:`/`tel:`/unusual-scheme row in an owner-advertised `access_urls` now renders the Open button inert instead of opening it (phlix-ui-once-008; S-ui-once-36).

### Test [S-tokens-20] — the ThemesController palette is pinned to @phlix/tokens by a vendored fixture — 2026-11-27

- Finding phlix-tokens-015: `ThemesController::PAYLOADS` hand-copied the 3x53 token table with no dependency on the `@phlix/tokens` package, and the controller's only test checked it against ITSELF. The served surface is now vendored: `tests/Unit/Http/Controllers/Fixtures/phlix-tokens-palette.json` (generated from the package's committed `dist/tokens.json`, stamped detain/phlix-tokens@43d096f, tag v0.2.3, dist sha256 b1bf6434...) and `Fixtures/dump-phlix-tokens-palette.php` (deterministic re-generator, code-resident served-key list, `--check` byte-compares without writing). `ThemesControllerTest` gains three arms: exact map equality per theme (assertSame over keys+order+values, 159-pair anti-vacuity count), fixture non-vacuity and provenance (full-length hex stamps, declared-and-actual counts both sides, identical key surface across themes, gate token absent from the data), and a lockstep pin — the token suffix `@159-b1bf6434` must equal the fixture's pair_count and dist-sha256 prefix, so a silent re-vendor goes RED. Mutation-proven three ways: fixture tamper convicted equality + key-surface, controller stale-value revert convicted equality naming the repair ritual, provenance tamper convicted lockstep; all restored, final green `OK (4 tests, 200 assertions)`; phpcs 0E/0W both configs, phpstan/psalm clean, import guard green. (src/Http/Controllers/ThemesController.php, tests/Unit/Http/Controllers/) [S-tokens-20]
- 17 stale values corrected to match the package — the drift the new pin proved: nocturne `--text-subtle`/`--color-text-subtle` #918370→#9a8c79; daylight `--accent-active`/`--color-primary-active` #b4610a→#c4760e, `--accent-soft` rgba(217, 130, 9, 0.12)→rgba(255, 191, 92, 0.12), `--text-subtle`/`--color-text-subtle` #746753→#6c5f4b, `--error`/`--color-error` #b53832→#ad3530, `--success`/`--color-success` #26743b→#226b37, `--warning`/`--color-warning` #9b5309→#8e4d09, `--info`/`--color-info` #2d6a91→#2a6388; midnight `--text-subtle`/`--color-text-subtle` #897a68→#918270. The minimal fixture path was chosen over the composer type:package vendoring leg (hub composer.json/lock untouched; no composer run anywhere). phlix-server's `BuiltInThemes` transcription carries the same stale pre-lift values against its older vendor-tarball-era pin; its own re-vendor wave rotates that transcription — server repo is outside this step's locks and untouched here. [S-tokens-20]

### Changed [S-shared-08] — the settings allow-list admits the `auth.cookie.*` pair — 2026-11-27

- `HubSettingsRepository::ALLOWED_KEYS` grows `auth.cookie.enabled` (fail-open master switch) and `auth.cookie.insecure` (fail-closed stored twin of the strict `HUB_COOKIE_INSECURE` env limb), completing the consumer leg the shared schema admitted in phlix-shared cbe08952: both keys now answer `GET/PUT /api/v1/admin/settings`, read live by `CookiePolicy::cookieModeEnabled()` / `CookiePolicy::insecureOverride()` (src/Hub/CookiePolicy.php) through the `HubSettingsResolvers::bool()` defaults. `config/auth.php` gains the `cookie` twin section so rule 4 (`getDefault()` non-null) holds; the env limb stays inside CookiePolicy with its ratified strict accept-set. The `tests/Unit/Http/AdminSettingsRoutesTest.php` config fixture mirrors the twins, and the allow-list-driven envelope loop stays honest. Vendored-schema lag, disclosed: until `phlix-shared` ships a release containing the pair (v0.60.0-era re-vendor), `HubSettingsBoundsAndMetaTest::testSchemaMetaDescribesEveryAllowedKey` and `HubSettingsControllerTest::testEveryAllowedKeyHasRenderableSchemaMeta` read the 18-property v0.59.0 vendored schema and fail on the two new keys — a coordinated-release timing class, not a behavior defect; the guards stay at full strength. Pair admitted in lockstep with the shared schema (S-shared-08)

### Fix [HUB-WAITPORTS] — the busy-wait test floor honors the port gate's second-granularity law — 2026-11-21

- CI flake cured (bucket #1 of the S458 parallel runner): `WaitForFreePortsTest::testIpv6ListenerIsDetectedAsBusy` asserted a 1.5 s floor while `scripts/wait-for-free-ports.sh` computes its deadline second-granular (`deadline=$(( $(date +%s) + timeout ))`, re-checked via `date +%s` around a `sleep 1` poll). A `-t 2` busy wait therefore lands anywhere in [~1.0, ~2.0] s depending on where the bash launch sits inside the wall-clock second; the recorded failure (1.014 s) was a legitimate early-band exit, not a regression. The floor was inside the behavior it guarded. Test-only fix: floor moved to 0.9 (strictly below t−1, the law documented in-place); rc=0 and the `still in use` output assertions are kept — together they prove deterministically that the timeout/busy path was taken. Production script semantics untouched (systemd ExecStartPre gate; ~1 s of deadline rounding is irrelevant there). Boundary-targeted probes (launch aligned ≤50 ms before a second boundary, listener on `[::1]`) reproduced 1.0139 s and 1.0217 s exits — the old 1.5 floor convicted both, the new 0.9 floor held across all band samples; 30/30 filtered phpunit runs green. (`tests/Unit/Scripts/WaitForFreePortsTest.php`) [HUB-WAITPORTS]

### Fix [FX-HUB] — hub upsert corpus gains the statement-count law; hash-persist site converts to the kernel — 2026-11-20

- The hub carried two raw `ON DUPLICATE KEY UPDATE` statements outside the shared `UpsertSyntax` kernel with no KEEP table and no census law (FR-SSOT.md Major). New `UpsertSyntaxStatementLawTest` ports the server's discipline: token-level ODKU census pinned at 18 string-token statements, `UpsertSyntax::adapt` callsites token-counted at 17 (comment mentions cannot inflate either walk), and the arithmetic law adapt + KEEP == total reddens any future smuggled raw upsert — mutation-proven by a planted raw site, a flipped KEEP byte, and a thinned KEEP table (each convicted, named). (6c960c12) [FX-HUB law]
- `Common/RateLimit/DbRateLimiter.php` IF()-increment upsert: registered as the one KEEP-with-evidence, non-convertible for the reasons the server's UPSERT-SRV.md KEEP table proved for its byte-shape twin (srv `:137`): the bare store-column legs become AMBIGUOUS (ERROR 1052) under `AS new_row`, and the qualified alternative renders a MariaDB arm the kernel cannot reproduce byte-identically. Same OWNER DUTY row applies: RE-VERIFY-BY 2027-06-04 (MySQL 8.x LTS VALUES() removal). (6c960c12) [FX-HUB KEEP]
- `Hub/HeartbeatHandler.php` server-library hash persist CONVERTED behind `adapt()`: the `hash = :hash_update` double-bind becomes the `AS new_row ... new_row.hash` alias form after a real-MySQL 8.0.46 differential comparing final row state AND raw affectedRows by value across the bound/alias/VALUES arms (1/2/2/0 identical in all three), with the legacy VALUES arm emitting Warning 1287 on every execution — the conversion retires that deprecation debt at this site. Verbatim-pinned as the wave's fidelity row. (6c960c12) [FX-HUB convert]
- `Common/Database/PhlixMySQLConnection.php` reentrant-arm docblock corrected: `markOpen()` records the FIRST open only and throws LogicException on any repeat — first-open bookkeeping behind a fail-loud, not a nesting counter (FR-HUB.md Minor). (6c960c12) [FX-HUB docblock]

### Refactor [TXMUTEX-B-RETROFIT] — the hub transaction ledger retires onto the shared machine — 2026-11-20

- The `inTransaction`/`txPoisoned` flags retire onto `Phlix\Shared\Database\MysqlTxLockState` (`acquire`/`markOpen`/`claimCommit`/`claimRollback`/`abandonIfHeld`), and `endTransaction()` becomes `releaseTransactionIfHeld()` — an abandonIfHeld wrapper; the refusal one-shot budget now lives in the machine. Zero-behavior law honored: a 21-scenario both-direction differential (7 host CLI + 14 under the swoole venue) measured zero deltas against the pre-retirement tree, and `TxMutexExtinctionSoleImplTest` carries the HM1–HM5 mutation-proven extinction/twin tripwires. The blanket `execute()` else-arm deliberately does NOT consult `rollsBackWholeTransaction()` — Q-A stays owner-pending, unapplied (same law as the server twin commit). (2a432945) [tx-mutex retrofit]
- The hub's real per-repo divergences are KEPT, not harmonized, and differentially pinned in both trees: a poison-commit refusal still releases the transaction through the `finally` (F-1 — the hub releases on refusal where the server refuses and stands), the `beginTrans` threw-arm releases the lease WITHOUT spending the one-shot refusal budget (`abandonIfHeld` `clearPoison:false`, landed F-3 shape), and the falsy-parent Q-C fold clears the poison with the release. (2a432945) [tx-mutex F-1/F-3]
- A-LAW: the hub's single mutex channel serves BOTH the per-query and the transaction claim, so the local `queryLockHolder` latch guards stay for the per-query half (the machine models only the transaction half; the F1 unchecked-pop law stays untouched), each guard form pinned by its own >=2 per-form floor. The durations cache carries one hand-inserted measured row — the full-cache bless was refused to keep the CI-pcov blessed lines byte-stable. (2a432945) [tx-mutex A-LAW]

### Fix [HUB-PARITY] — review-era parity batch: HSTS, migration exit-code law, logger guards, cache-directive seed parity — 2026-11-19

- HSTS ships on hub responses behind the https first hop. (6798fb2b) [HUB-4.1]
- The production insecure-cookie warning is ported from the server and names the winning env marker, so operators can see which knob took effect; the CSRF origin-law parity pin rode in with it. (a148a795, 5202fe7f) [HUB-4.2]
- A half-migrated hub database can no longer exit green: the S159 migration exit-code law is ported hub-side. (77e105b7) [HUB-5.1 / bug #12]
- Prune-janitor failures at the mint/logout call sites no longer sink logins into 500s — the sweep failure is logged, the session proceeds. (053853de) [HUB-5.2 / bug #8]
- `LoggerFactory` grows the server's `loadConfig()` guard and `reset()` path-clearing: an invalid logger config refuses boot instead of half-loading, and a reset clears stale path entries. (2b0b216c; psalm tails e835da2e, 6c3b84f6) [A-17]
- A lowercase `cache-control` seed no longer produces a duplicate contradictory pair on hub responses — the Cache-Control guard is case-insensitive, matching the server. (0dcab898) [A-03]

### Changed [HUB-ENVBOOL] — hub env booleans adopt the estate bool grammar — 2026-11-19

- All hub env-boolean seats adopt the shared `EnvConfig` bool grammar (spellings speak one language; junk announces itself). The ratified-strict keep-local rows are preserved; a silently-dropped spelling row was restored by the r1 review. (be436eea, f06f2a03; restored-row test c96f3876) [HUB-ENVBOOL / E-04 port]

### Fix [S2-KEYFILE] — correction to the S2 delegation disclosure: Ed25519 key-file parity — 2026-11-19

- Follow-up to the S2 section below: the delegation was not byte-identical for every key-file shape. Oversized standard-base64 bodies (the shared kernel read the first 64 bytes and moved on) now fail loud with the byte-exact pre-delegation exception, marker-less legacy files load again, and the loader grammar-routes so hybrid corruptions fail loud as legacy did. The S2 section stays as written — this entry is the correction record. (ce493818, fc462cd8) [S2 sign-cure / S2-KEYFILE-r1]

### Fix [TXMUTEX-B] — transaction-mutex holder arms land hub-side — 2026-11-19

- A stranger coroutine can no longer commit or roll back another coroutine's transaction: `commitTrans`/`rollBackTrans` grew the server-shape holder guard, closing the destructive half of the hub-side race. (464f5d43) [tx-mutex A2]
- `beginTrans` takes the transaction mutex with a checked pop — a cancelled wait throws with bookkeeping untouched, and a falsy parent answer releases the mutex instead of leaking it. (6e8f6fb6) [tx-mutex A3]
- The `execute()` non-gone wrapper carries the original `errorInfo` plus `previous`, twin-identical to the server — driver-code classification stays authoritative and the rendered message is unchanged. (2e77dab0) [tx-mutex A7]

### Refactor [HUB-SHARED-057] — the v0.57 kernel retires the hub's database and settings twins — 2026-11-19

- `detain/phlix-shared` pinned `^0.56.0` → `^0.57.0` (packagist-live cut, surgical lock). (b44d1e19)
- The hub-local `MysqlError` twin is lift-retired onto the shared kernel: a 96-case differential corpus measured zero deltas, consumers repointed, extinction tripwires pin the twin's absence. (e3340c3d) [HUB-M30]
- The private `affectedRows` twins in `RequestManager`/`ClaimRequestHandler` repoint to shared `WriteResult::affectedRows` — accept-set unchanged at every call site. (6d60cb66) [HUB-M28]
- `Ids` mints delegate to the shared `Uuid` kernel (`v4()`/`randomHex()`, facade preserved); the permissive shape-sites stay permissive by owner ruling, and the regex arm's load-bearing status is pinned by counterexample. (bfa1272b; r1 tail a61aed30) [HUB-M9]
- The settings seam adopts shared `SettingsCodec`: the differential measured zero deltas, the legacy arms stay byte-identical in the hub-strict lineage, the server-silent variant is pinned out by name, and `getEffective` stays hub-local (row-exists vs value-null semantics diverge). (a2fc8744) [HUB-M32]
- The hub-local `UpsertSyntax` is retired onto the shared kernel: exhaustive both-dialect corpus (3,763 cases, 15 fired rewrites, zero deltas) plus the flavor state-machine. (62efb787) [HUB-M29]

### Chore [HUB-TESTKIT] — phlix-testkit enabled as require-dev path repo — 2026-11-19

- `detain/phlix-testkit` is enabled as a require-dev path repo; shared scratch-DB and guard harness seats resolve through it (dev-tooling posture; the server side carries the twin commit). (c9dc2ca7)

### Test [HUB-TRIPWIRE] — README migration-count claim becomes executable — 2026-11-19

- The README's tables-the-migrations-create claim is now an executable tripwire: a four-arm count-up test fails the suite when the migration count drifts from the README's table. (a4f95c8f)

### Refactor [S2] — `phlix-shared` v0.56.0 adoption: the security kernels become delegates — 2026-11-19

- `detain/phlix-shared` pinned `^0.55.1` → `^0.56.0` (composer lock resolves the
  GitHub dist of tag `v0.56.0`, object `6ec92218`, peel `785e805` — packagist-sync
  gate passed before the update; DESIGN `/tmp/opencode/refactor-exec-1119/SHARED-056-DESIGN.md` §S2).
- Delegated to the shared kernels, hub behavior byte-identical (public signatures
  unmoved, wire bytes and frames unmoved): `Auth/JwtHandler` (HS256 mint/verify →
  `Security\Jwt`, `sid` claim → `Auth\SessionFamily`, base64url pair deleted),
  `OAuth/Pkce` (thin shim over `Security\Pkce` — the S256-only law and both
  `\A/\z` regex arms are the shared body now), `Hub/Ed25519KeyManager` +
  `Hub/EnrollmentJwtService` + `Jwt/JwtHeader` + `Federation/FederationHandshake`
  (PEM/JWK/fingerprint/base64url → `Security\{Ed25519Pem,Base64Url}`; the kid stays
  the full 43-char fingerprint per owner row O-2), `Http/Middleware/CsrfOriginGuard`
  (verb limb → `Security\OriginPolicy::stateChangingMethod`; the header law keeps
  riding `Hub\CookiePolicy` until that file's live seat folds it kernel-side),
  `Auth/AuthManager` (refusal identifiers → `Auth\FamilyRefusalReason` enum values,
  rotation grace → `SessionFamily::ROTATION_GRACE_SECONDS`; the `markGrantConsumed(): bool`
  seam is kept — enum-ification would move a signature, filed as a v0.57 charter row),
  and `SyncPlay/SyncPlayRelayWorker` (ms clock → `Support\Clock::unixMs()` round law,
  seven throwing encodes → `Support\Json::encode($x, 0)` with the hub's live style set
  passed explicitly per DESIGN M-13, and the 19-type canonical catalog +
  server-only refusal set now alias `Relay\SyncPlayDialect` constants in the hub's
  declaration order — the LW-082-b binding test and every wire suite stayed green
  unmodified, which IS the identity proof).
- `scripts/assert-required-extensions.php` + its drift twin re-point the `ext-hash`
  citation: `hash_hmac` moved into the shared `Jwt` kernel, so the security-path
  witness is now `Hub/ClientRelayTokenService.php`'s live `hash('sha256', …)` —
  required-extension status unchanged, the prose stays true.
- `phpunit.xml` gains `displayDetailsOnSkippedTests="true"` (skip names surface in
  console output; the S173 junit-based integration gate is unaffected).
- Landed by other lanes and credited rather than re-done: the `getenv "0"`-swallow
  fail-opens fix (ea2e4f40), the refresh consume-arbiter (62df7f0d),
  PasswordHasher mirror (33f70375), CSPRNG/Ids (0d3b1456), revoked-family
  retirements (db2d9edd), Router/HookDelivery forward-ports (6322a06b/b1e0c1f6),
  response-envelope seams (f9b25cce era), TLS boot collapse (b3146f8a/f0292216),
  console JsonOutput fold (47715678).
- Deferred with the components' absence from the v0.56.0 release (SHR-S1…S5 were
  cut from the tag): RateLimit engine, Http envelope/reason-phrase kit,
  Database/Uuid/WriteResult, SettingsCodec, Updates/Metrics VOs, LivenessWindows,
  and the shared-side grammar enforcement — which stays UNenforced hub-side as a
  separate owner row. The federation reconnect ladder keeps its delay-as-state
  `min(d×2, cap)` arithmetic (shared `Backoff::stepped` is attempt-indexed;
  converting the park-at-cap state machine is a charter row, not a math swap).

### Refactor [HUB-MYSQLERR] — `MysqlError` becomes the single MySQL error detector (D-16 twin) — 2026-11-19

- New `Phlix\Hub\Common\Database\MysqlError` (body twin of the phlix-server class,
  namespace-adjusted only; DESIGN M-30 assigns the eventual lift to `phlix-shared`,
  which retires both twins in one step). Wire identity first: `driverCode()` reads the
  driver errno from a raw `PDOException::$errorInfo` triple or from an unambiguous
  rendered `SQLSTATE[...]: ...: NNNN` segment (an anchored segment wins; a second echo
  occurrence is refused outright), and `isDuplicateKey()` / `isDeadlock()` compare
  against named constants — no magic numbers at call sites, and English message text
  is never the trigger.
- Migrated detection forms: `LibrarySharingHandler`'s share-insert belt (`str_contains
  '1062'` OR `'Duplicate entry'` — the wire-contradicting shape no longer friendlies an
  unrelated schema failure into a 409, red-first conviction pinned), `ServerReaper::
  isDeadlockError()` (delegates to the canonical code read; its wire-only doctrine —
  HUB-m56 — is unchanged), `KeySweeper`'s retry belt (a localized wire deadlock with no
  English text now enters the retry ladder, red-first pinned; a wire code contradicting
  "Deadlock" text propagates without retry), `MigrationRunner::driverErrorCode()` (same
  anchored segment parse through the canonical class), and `PhlixMySQLConnection::
  execute()` (inline `errorInfo[1]` cast + the 2006/2013 literals → `CR_SERVER_GONE_ERROR`
  / `CR_SERVER_LOST`; the tx-poison branch is untouched).
- `scripts/parallel/test-durations.json` re-blessed from one serial Unit junit on a clean
  checkout (host timings, no swoole) to carry the new `MysqlErrorTest` — the S468 duration
  guard's set-equality is green against the regenerated cache.

### Chore [HUB-DEPS] — dev-toolchain upgrade: PHPUnit 12, PHP_CodeSniffer 4, current GitHub Actions — 2026-11-13

- `phpunit/phpunit` `^10.0` -> `^12.5` (12.5.44), `squizlabs/php_codesniffer` `^3.10` -> `^4.0` (4.0.4);
  `composer.lock` refreshed (every other direct dependency was already at its newest compatible
  release; the Webman/Workerman line is unchanged). The PHP floor stays `^8.3`.
- PHPUnit 12 migration: `@group` docblocks became `#[Group]` attributes, `isType('array'|'string')`
  constraints became `isArray()` / `isString()`, `phpunit.xml` points at the 12.5 schema. PHPUnit 12
  annotates `assertIsArray()` as `array<mixed>`, so the level-9 PHPStan corpus is kept clean by real
  narrowing through the new `Phlix\Hub\Tests\Support\Narrow` helpers, not by suppressions;
  `ParallelTestRunner` now rejects an empty coverage target path.
- CI: `actions/checkout` v7.0.1 (SHA-pinned), `actions/setup-node` v7, `codecov/codecov-action` v7.
  Psalm 6.x already needs PHP >= 8.3.16, which the CI runner image provides.

### Fix [HUB-MINORS] — accumulated review minors: copy, live regions, banner offset, portability, tests — 2026-11-13

- Watch party (HUB-S3): the relay-unreachable sentence now reads "unreachable or refused the
  connection" and no longer claims the relay is down — with the bearer subprotocol a pre-upgrade
  refusal (1011 / pre-upgrade 4401 / 1013) reaches the browser as `onerror` + 1006 before open, so
  the copy must cover both. The `relayCloseSentence` docblock now says so; test pins updated.
- Maintenance banner (HUB-S4): the bottom-pinned banner now lifts the fixed `@phlix/ui` `.music-bar`
  by its live height (`--maintenance-notice-h`), and re-measures its body padding on resize/rotate/wrap
  with a `ResizeObserver` held only while the banner is shown.
- Copy register (HUB-S5): `shareLiveness.ts` and `passwordForm.ts` sentences are contracted
  ("can’t", "hasn’t", "don’t", "isn’t"), and both modules are now inside the `copy-register` pin scope.
- Security settings (HUB-S8): the refusal/success live regions are persistent containers (mounted
  before their text) and each message is announced by clear-then-set across a short timeout, so an
  identical repeated refusal is re-announced.
- Static assets (HUB-S40): the 304-without-`Vary` / shared-ETag concerns are unreachable by
  construction (only hashed assets are gzipped and they carry no validators); a pin test now fails if
  that ever changes.
- Federation (HUB-S28): the `created_at` / `shared_at` / `granted_at` 201 echoes fall back to a
  `date()` string if the re-SELECT misses, so the field is never `null`; echo tests added.
- Installer (HUB-S21, HUB-S17): the logrotate drop-in sweeps orphaned `*.log.N[.gz]` copies older
  than 60 days, making the log disk bound strict; the `max_connections` drop-in now finds the
  MariaDB/RHEL config layouts (`mariadb.conf.d`, `/etc/my.cnf.d`, `conf.d`), warns when none exists,
  only rewrites/restarts when its content changes, and `--uninstall` removes it.
- Boot ceiling check (HUB-S17): `Application` splits the DB-ceiling check into a pure demand
  calculation and an ERROR reporter, now unit-tested.
- Database (HUB-S14): a failed `SELECT VERSION()` flavor probe is logged as a warning instead of
  swallowed; the single-engine assumption behind the process-global upsert flavor is documented.
- Relay (HUB-S24): `Tunnel::pendingBytes()` is an O(1) running counter instead of a rescan of every
  queue on each enqueue; the counter is verified against a from-scratch recount.
- `ViteAssets::getEntryJsUrl()` drops PHP's stat cache before its existence check (HUB-S18 sibling).
- README (HUB-S44): residual `SH-064` / `R17-01` / `SH-050` / `R12-02` provenance markers removed from
  the configuration prose.
- Tests: external-mutation stat-cache probes that go red without `clearstatcache` (HUB-S18); manifest
  memo self-heal and the `HUB_WS_URL` reject notice (HUB-S38); `getSonarrRootFolder` string-path (HUB-S47);
  coroutine-path poison-release smoke (HUB-S12); per-flavor upsert rewrite for `HeartbeatHandler` and
  `MetricsFlushService` (HUB-S14); non-default bind host reaching `listenString` and behavioural
  `:8805` handshake-deadline cases (HUB-S32).

### Fix [HUB-S32] — federation listener hardening: `:8805` handshake guard (HUB-43/44/45) — 2026-11-13

- `FederationWorker` (:8805) now composes `InboundHandshakeGuard` over its `InboundPackageCap` accept
  handler: a socket that completes TCP/TLS but never sends the HTTP upgrade is closed after
  `relay.ws_handshake_timeout_seconds` (`HUB_RELAY_WS_HANDSHAKE_TIMEOUT_SECONDS`, default 30 s,
  `0` = off) with the `reason=handshake_timeout` WARN. The deadline is cancelled on upgrade and on close.
- The six raw close-string arms already route through `WebSocketCloseFrame::reject` and the
  `HUB_FEDERATION_BIND` / `HUB_RELAY_BIND` / `HUB_WS_BIND` knobs already existed at the tip
  (verified); docs/websockets.md updated for the :8805 guard.
- Test-comment nit (HUB-S1): InviteLinkControllerTest comment now says "Invalid permission value".

### Fix [HUB-S49] — gate-aware error envelopes via `detail` (HUB-49) — 2026-11-13

- Owner ruling: zero new wire codes. The federation-disabled 409 (`provider.not_configured`) and the
  maintenance 503 (`provider_unavailable`) keep their codes, statuses and existing keys, and gain an
  additive `detail` string naming the real cause (`federation.enabled` off / `hub.maintenance_mode`
  on), since the catalog copy for both codes speaks of a sign-in provider. Tests pin both.

### Fix [HUB-S14] — portable upsert SQL: MySQL 8.0.19+ row alias and MariaDB 10.6+ `VALUES()` — 2026-11-13

- New `Common\Database\UpsertSyntax`. Upserts are authored once in the row-alias form
  (`AS new_row` / `new_row.col`) and passed through `UpsertSyntax::adapt()`; on MariaDB (no row
  alias) and pre-8.0.19 MySQL it is rewritten to `VALUES(col)`, on MySQL 8.0.19+ it is untouched,
  so no `VALUES()` deprecation warnings on MySQL and no 1064 on MariaDB. The flavor is detected at
  connect (`SELECT VERSION()` in `PhlixMySQLConnection::connect()`). All 14 alias/`VALUES()`
  upserts converted (RelaySessionManager, HeartbeatHandler, MetricsFlushService, FederationHub /
  LibraryShare / AdminDelegation repositories, HubSettingsRepository, OAuthClientRegistry,
  MigrationRunner). README MariaDB 10.6+ support claim kept. Tests: `UpsertSyntaxTest` covers both
  syntaxes and version detection.
- Folded minors: Docs — README/docblock record rows landed 2026-11-12 (HUB-S51 record bullet);
  HUB-S1 punctuation, HUB-S24 `Tunnel::MAX_PENDING_BYTES` docblock, HUB-S32 bind-host comment and
  HUB-S48 `/api/v1/themes` 429 verified already present at the tip.

### Changed [HUB-S1] — one prose register across the hub's human legs (HUB-6, HUB-16, HUB-17, HUB-18) — 2026-11-13

- **HUB-6:** the four human-leg gaps that rendered only a machine token now also carry an additive full-sentence
  `message` (claim 401 `UNAUTHENTICATED`, enrollment-JWT 401 `ENROLLMENT_TOKEN_INVALID`, both `server.not_found`
  404 legs of the server proxy — byte-identical to each other, the existence-oracle law —, and the two federation
  `offer_not_found` 404s). The legacy `error` literals and every `code` are untouched (string-matching consumers keep working).
- **HUB-16:** no terminal period on any message leg of the success/failure families (settings, request create/approve/
  deny, password, admin-user CRUD, federation offer conflict); the approve-failure line now names its object; the 504
  relay-timeout pair (`ServerProxyController` / `RelayProxyManager`) says the same sentence. Web-ui twin:
  `withTerminalPeriod()` closes every share-card refusal line once (`shareCreate.ts`, `ShareLibraryCard.vue`); `/app` regenerated.
- **HUB-17:** field tokens humanized in operator prose (Claim ID / Claim code, Hostname candidates, Server name, Request
  type, TMDB ID, Title, Maximum uses, PID file); one spelling per identifier.
- **HUB-18:** "You cannot share a library with yourself"; "Invalid permission value" across the sharing family.
- No new wire codes; tests rotated per family.

### Chore [HUB-S46] — adopt `@phlix/ui` v1.0.2 + `/app` SPA regen (HUB-14, HUB-50) — 2026-11-13

- Pin tarball `v1.0.0` -> `v1.0.2` (lock rotated). v1.0.2 ships the federation localization + refresh
  affordances: `FederationPage` add/remove toasts now localize registered wire codes via `wireErrorLine`
  (raw server text never renders), and `FederationPage` / `HubDashboardPage` gain a Refresh button.
  `/app` rebuilt deterministic x2 (identical per-file md5); `web-ui` tests 230/230; docblock pin
  coordinates and the hashed-chunk test pin rotated. Zero hub PHP edits.

### Chore [HUB-S46] — adopt `@phlix/ui` v1.0.0 + `/app` SPA regen — 2026-11-13

- Pin tarball `v0.99.28` -> `v1.0.0` (tag peels to 5901e055; requests `@phlix/contracts` #v0.5.8).
  package.json 1+/1-; lock rotated (ui 1.0.0 integrity, transitive `@phlix/contracts` 0.5.7 -> 0.5.8
  at e5a33809), computed under node 24.22.3 / npm 11.19.1. Fresh `npm ci`; `web-ui` tests 230/230;
  `/app` rebuilt deterministic x2 (identical per-file md5), 198 files. Five M-HUB-12 docblock
  coordinates rotated `.28` -> `v1.0.0`. Zero hub PHP edits. UI Pin Skew (S181) job is report-only
  over server/windows/tizen manifests; hub's own pin now equals the latest ui tag.

### Chore [HUB-S52] — closeout: `/app` SPA bundle freshness regen — 2026-11-12

- Pin stays `@phlix/ui` v0.99.28 (latest tag; no newer ui tag landed). Fresh `npm@11 ci`, `/app`
  rebuilt deterministic x2 (mutual per-file md5 identical, 198 files). Only
  `index-CbxDfQ7M.js.map` changed (embedded HubMyServersPage docblock from HUB-S50); all JS/CSS
  chunk bytes unchanged.
- Folded minor (HUB-S51): Docs — README/docblock record/owner-plate rows landed 2026-11-12
  (CookiePolicy twin re-check, WS-credential law, TLS-mandate, typed-exception rows); record-only.

### Chore [HUB-S46] — re-vendor `@phlix/ui` #v0.99.28 + `/app` SPA regen — 2026-11-12

- Pin tarball `v0.99.27` -> `v0.99.28` (tag obj 29b6a8c5, peel dfe8fc65). package.json 1+/1-;
  lock surgical 4+/4-, computed under node 24.22.3 / npm 11.19.1 with
  `NPM_CONFIG_USERCONFIG=/dev/null`. Fresh `npm ci`; `/app` rebuilt deterministic x2 (mutual
  per-file md5 identical), 198 files, version stamp `0.99.28` on `index-CbxDfQ7M.js`, zero `.27`
  residue. Five M-HUB-12 docblock coordinates rotated `.27` -> `.28` (the `dist/index.d.ts`
  line coordinates :16/:30/:220 re-executed byte-equal at the new install).
- Scope note: the `.28` tag carries UI-4/UI-53 and the UI-S-series fixes only; the HUB-14/HUB-50
  upstream edits (`FederationPage.vue` wireErrorLine at the add/remove toasts, Refresh
  affordances on `FederationPage` / `HubDashboardPage`) are NOT in `.28` and remain gated on a
  later ui tag. Zero PHP src, zero new wire codes, no migrations.

### Fixed [HUB-S29] — trusted-client-IP parity in logout/device markers (HUB-40) — 2026-11-12

- `AuthController` logout audit line and the fallback device-id marker now use
  `getTrustedClientIp()` (falling back to `'unknown'`), matching login/signup; pinned by
  `testLogoutAuditLineUsesTrustedClientIp`.
- Folded minor (HUB-S28): changelog entry below for the federation 201 timestamp echo.

### Fixed [HUB-S28] — federation 201 responses echo stored timestamps (HUB-47) — 2026-11-12

- Federation 201 responses now echo the stored timestamps (HUB-S28 / HUB-47).

### Fixed [HUB-S27] — settings JSON encode failures throw (HUB-S27) — 2026-11-12

- `HubSettingsRepository` throws on a JSON encode failure instead of persisting an empty string, and the
  `json` setting-type admission in `HubSettingsController` validates encodability up front, so an
  unencodable value is refused at the boundary (`HubSettingsBoundsAndMetaTest`).

### Fixed [HUB-S26] — claim JWK encode hardening (HUB-12) — 2026-11-12

- `ClaimRequestHandler` encodes claim JWKs with `JSON_THROW_ON_ERROR`, rejects non-finite
  JWK members (e.g. `{"use":1e999}`) as the existing `SERVER_KEY_INVALID` 400, and
  `jwkFingerprint` throws instead of hashing an empty string; pinned by
  `ClaimJwkEncodeHardeningTest`.

### Chore [HUB-S47] — `phlix-shared` ^0.55.1 pin bump and Sonarr root-folder path — 2026-11-12

- `detain/phlix-shared` bumped to `^0.55.1` (plain-language `helpText` reword). Behavioural
  adaptation: `RequestManager::getSonarrRootFolder()` now returns the root folder as a PATH string
  (parent directory of the first series, `/tv` fallback) because `SonarrClient::addSeries()` takes a
  path, never an index; pinned by `RequestManagerTest::testSonarrRootFolderIsAPathString`.

### Fixed [HUB-S25] — update-marker fetcher verifies TLS (HUB-11) — 2026-11-12

- `AsyncVersionMarkerFetcher` now builds its `workerman/http-client` with a strict ssl
  context (`verify_peer`/`verify_peer_name` on, `allow_self_signed` off), overriding the
  vendor pool's permissive default; pinned by a unit test on the merged pool context.

### Added [HUB-S23] — `/health` reports a `channel_broker` key (HUB-28) — 2026-11-12

- The `/health` payload gained a `channel_broker` key (HUB-S23 / HUB-28).

### Fixed [HUB-S11] — drop `server_libraries`' redundant standalone `server_id` key (migration 058) — 2026-11-12

- `031` gave `server_libraries` both KEY `idx_server_libraries_server_id (server_id)` and
  UNIQUE `unique_server_library (server_id, library_id)`; the unique key's leading column
  serves every `server_id = ?` lookup (heartbeat prune DELETE, ServerInfoHandler COUNT/JOIN,
  LibrarySharingHandler owner listing) and satisfies the FK, so the standalone key only
  taxed each heartbeat upsert. `migrations/058_drop_redundant_server_libraries_index.sql`
  drops it under the 054 replay-safe shape guard (no-op when absent). Pinned by a unit
  test and a real-InnoDB test (both guard arms, EXPLAIN possible_keys on the unique key).

### Chore [ui-27-1111] — re-vendor `@phlix/ui` #v0.99.27 + `/app` SPA regen — the device-sessions rows reach the hosted hub SPA (hub leg of the .27 consumer wave) — 2026-11-11

- Pin tarball `v0.99.26` → `v0.99.27` (tag obj c262b681, peel 1f906979 —
  ls-remote-verified). package.json 1+/1-; lock surgical 4+/4- (root echo + the
  ui node's version/resolved/integrity), computed under node 24.20.0 / npm
  11.19.0 with `NPM_CONFIG_USERCONFIG=/dev/null`, re-run idempotent; contracts
  `#v0.5.7` / syncplay `#v0.1.7` pins unchanged by .27's own manifest. Fresh
  `npm ci`: the installed dist tree is byte-identical to the codeload tag
  (`diff -r` clean; `phlix-ui.js` `c7368aa3`, `player.js` `530ebbcf`).
- `/app` rebuilt deterministic ×2 (mutual `diff -r` clean): 198 files; the
  version stamp `0.99.27` sits on `index-DPCcy8lr.js`, zero `.26` residue;
  carrier `PlayerPage-CHLjXsKa-B1sBmqzd.js`. Per-file md5 manifest recorded in
  the lane register (per-file md5s are the identity; the aggregate is
  recipe-variant).
- The device-sessions feature is PROVEN in the committed bundle: the ui barrel
  exports `DeviceSessionsPage` and `createPhlixApp` mounts `/settings` for
  every consumer, whose sessions tab renders it — merged into the
  `SettingsPage-D54KbsJZ-CEiN3iXN.js` chunk, with the `/api/v1/auth/sessions`
  wire literal and the `tabSessions` label present in the entry chunk. The
  hub's D1a listing/revocation endpoints (migration 056 + the 200-row ceiling)
  finally have portal surface. No hub route added: the shell already mounts it.
- Four pin-era docblock coordinates rotated by the M-HUB-12 tripwire's own
  conviction (green after rotation): the i18n seam, `HubPageHint.vue`,
  `shareLiveness.ts` — where the `safeHref` type-barrel coordinate moved
  `219→220`, pushed by the .27 `DeviceSessionsPage` export at `index.d.ts:182`,
  re-executed against the new install — and `watchPartyWire.ts` (dial-law `:16`
  re-executed byte-equal). `HubWatchPartyPage.vue`'s historical `.13` sentence
  follows the .20–.26 non-rotation precedent (no measured red).
- Zero new wire codes, zero PHP src moved, no migrations. S253 holds by
  construction (this lane built from the committed lock; CI re-proves). The
  S181 hub row reads OK at push time (`v0.99.27` == newest live tag); the
  server/windows/tizen rows are the same wave's other legs.
- Gates: `node --test` 161/161; canonical `Unit,Integration` parallel battery
  5906 tests / 49026 assertions / 31 skipped, single red bucket = the
  documented host-swoole absence (3 `RelayProxyBridgeTest` errors; CI installs
  swoole — same class as the .26 register; a first battery also convicted one
  `McpE2EGateTest` assertion from a node-less PATH, green when re-run under nvm
  node 24.20.0); targeted currency filter 70/518 OK; CI-faithful phpstan level
  9 (swoole-stripped ini scan per the S306 docblock) `[OK]`; S299 phpcs corpus
  659 files 0E/0W; `composer validate --strict` OK; `security-audit-check` 97
  packages clean (composer.lock untouched). Psalm skipped by disclosure: zero
  PHP files changed in this commit.

### Fixed [hub-d1a-cure] — D1a cure twin, hub-first of the pair (mirrors the server cure register's two booked minors): the refresh-grant table gains its missing retention leg, the device-family listing gains a published ceiling — 2026-11-11

- Every grant row now carries its own expiry — the presented mint's baked
  `exp` claim, read back from the same signature-validated decode that gates
  the rotation (not a config guess, so a later TTL edit never moves the
  horizon of rows minted under the old one) — stamped through migration 056's
  guarded `expires_at` column + `idx_arg_expires_at`. `recordGrant` self-
  prunes before each write, exactly like the 047 revocation registry it
  shadows: `KeySweeper` two-phase, batch 1000, precise arm (expired beyond
  86400 grace, range-scanned on the new index) plus a conservative grandfather
  arm (pre-056 unstamped rows older than a year by `created_at`). Write-time,
  not cadence-owned, for the reason the 047 docblock already states: a
  credential store's prune must not be able to silently stop firing. A
  consumed-but-unexpired row is never collected — that is the theft sensor
  (premise pinned in its own test leg).
- `listActiveSessions` is bounded at `TokenSessionRepository::MAX_LISTED_SESSIONS`
  (200, newest-used first, mirrored in the openapi description of
  `GET /api/v1/auth/sessions`): an unbounded list handed a pathological
  account an unbounded page. The ceiling is capability-neutral — the DELETE
  endpoint never consults the list, so a family past the tail stays revocable
  by id. Zero new wire codes, zero envelope-shape change: the listing leg is
  pure payload bounding.
- Red-first both limbs: the 055 goldens reddened on the new column/index and
  the 201-row ceiling before any source changed; the unit mint leg convicted
  the un-stamped `null`; the retention leg convicted the missing prune and
  pins the sensor-survival premise against a `consumed_at`-keyed sweep that
  would silently blind theft detection.

### Changed [hub-route-sync-2] — S492 unblock, lockstep re-vendor of BOTH server-route derivations @ server `413765b6` (418 tuples): vendored contracts export + boot-derived snapshot regenerated in one commit; S280/S332/S492 pins rotated from measured reds — 2026-11-10

- The hub's two independent derivations of the server route table — the
  vendored `@phlix/contracts` export and the boot-derived S332 snapshot — were
  re-synced to server `413765b6` (the D-1a session-family commit, the hub's
  own twin `c0ed2c28` rides it) in lockstep: the contracts side via regen #38
  (`phlix-contracts` `6335d818`, export md5 `c2111cd37f2d1f3148c7ff741e214570`
  copied verbatim) and the snapshot side through the documented dumper at a
  clean `413765b6` checkout (`route_count=418`,
  `sha256=d51b8cefd738494aad2e9ed8a86921df6c6c91b4f0a9536ada8d4729e161dd88`).
  The empirical tuple delta versus the `5c78f6a4`-era bytes is EXACTLY the two
  `GET|DELETE /api/v1/auth/sessions` routes, zero removals — union math
  379 Application + 50 WebPortal − 11 shared = 418.
- The currency pins moved only where they actually reddened, and only to the
  value the failing assertion measured: `S332_EXPECTED_SERVER_SOURCE_SHA`
  (red: expected `5c78f6a4…`, got `413765b6…`) and the S280 denominator legs
  (red: route_count/sum 418 vs pinned 416), with the S280 survival token's
  sha/count suffix bumped in lockstep per its own docblock law. The cs#47
  ritual token is data-independent and carries forward unmoved. The S492
  checker's docblock current-state lines refreshed (its history clause stays
  verbatim). The contracts trio — error codes and MCP scopes — is byte-frozen
  through the regen; this commit ships no new hub wire surface, it records a
  server fact.
- Re-proven green after the rotation: `scripts/check-route-snapshot-currency.php`
  against the live server tree, the full S280 parity suite, the S332/
  source-sha filter, and the route/controller dirs — the CI job
  `Server Route Snapshot Currency` that convicted `c0ed2c28` (only-in-live:
  the two sessions routes) is unblocked by exactly these bytes, the regen #37
  (`e27be256`) arc's own precedent.

### Added [CP-029] — hub twin of the server session-family program (server `413765b6`): device families, refresh-reuse detection with a database-clock grace, and per-device revocation under `GET|DELETE /api/v1/auth/sessions` — 2026-11-10

- `migrations/055_auth_token_sessions.sql` lands the twin DDL byte-identically:
  `auth_token_sessions` (one row per login ceremony; status/revoke_reason and
  device columns; FK to `users` ON DELETE CASCADE) and `auth_refresh_grants`
  (one row per minted refresh `jti`; FK to the family ON DELETE CASCADE).
- `TokenSessionRepository` is the single liveness SSOT, read live on every
  auth decision (no memo, per the `de573d6e` law). `AuthManager` stamps a `sid`
  family claim on every mint, consumes the presented grant BEFORE minting the
  next pair, and on replay outside the 10-second database-clock grace revokes
  exactly the reused family and refuses — a benign multi-tab race rotates on.
- Every access-token seam now honors family liveness: `AuthMiddleware` answers
  its shipped `auth.invalid_token` challenge for a dead family, and
  `AlexaAccountLink` answers its single null-unlink shape. The refresh refusal
  keeps the hub's deliberate collapse text (`Invalid or expired refresh
  token`) — the audit log carries the discriminating reason; zero new wire
  codes ship.
- Carrier layers are untouched by design: the hub has no per-user watermark
  choke, logout stays carrier-only (`RefreshTokenRevocationService`), and the
  nuclear reach is the user-row FK CASCADE. `revokeAllForUser` ships as the
  parity primitive, convicted only by the real-DB test, with no production
  call site — the repository docblock and the twin register record that.
- New tests: `tests/Unit/Auth/TokenSessionFamilyTest.php` (21 legs),
  `tests/Integration/Container/AuthTokenSessionWiringGuardTest.php` (4 legs —
  container instance identity across manager/middleware/Alexa and the real
  `register()` landing family rows), and
  `tests/Integration/Auth/TokenSessionFamilyMigration055RealDbTest.php`
  (11 legs — fresh apply, DDL fingerprint, replay idempotence, both CASCADEs,
  the clock-grace ceremony through the repository). The migration and route
  goldens (`MigrationFileTest` expected list, `RouteManifest`, openapi ops)
  were rotated from measured reds in this commit.

### Changed [hub-route-sync] — S492 unblock: vendored contracts route export and the S332 snapshot re-derived to the shipped contracts regen; S280/S332 pins rotated from measured reds — 2026-11-10

- `phlix-contracts` shipped `dist/server-route-manifest.json` regenerated for
  server `5c78f6a4` (commit `48ddd403`): the CP-004 logout route adds exactly
  one tuple (`POST /api/v1/auth/logout`) and nothing else moves. The hub's two
  independent derivations of the server route table — the vendored contracts
  export and the boot-derived S332 snapshot — were re-synced to those bytes in
  lockstep (the S280 same-sha leg makes a half-sync RED by design), the
  snapshot regenerated through the documented dumper at a checkout pinned to
  `5c78f6a4`, and the generator's `--check` ritual proves the committed bytes
  byte-identical to that checkout.
- The currency pins — the S280 tuple-count pin, its survival-token suffix, and
  `S332_EXPECTED_SERVER_SOURCE_SHA` — moved in the same commit, each rotated
  only where it actually reddened and only to the value the failing assertion
  measured. The route denominator itself lives in the pin, not in this prose.
  The new route sits outside every `BROWSE_SCOPE_ALLOWLIST` GET prefix, so the
  S332 derived deny set legitimately gained no entry (verified by running the
  derivation, not by reasoning about it).
- The standing-red `Server Route Snapshot Currency` CI job (S492) this closes
  compares route CONTENT digests per the owner ruling it carries: the synced
  digest reproduces the halt transcript's live-server figure exactly, so the
  job greens at contracts-provenance `5c78f6a4` and at any later route-neutral
  server master (provenance lag stays a non-blocking warning by design).

### Changed [hub-w24L1] — LW-085 adaptation leg: the Alexa empty-sub guard is re-driven at the parse layer after the v0.54.0 re-vendor — 2026-11-10

- The re-vendor commit above this entry claimed "no adaptation leg"; the full
  close battery disproved that claim on the first tip run, and this entry
  carries the correction forward (history above stays verbatim). Shared
  v0.54.0 landed the LW-059 non-empty-claims law: `JwtClaims::fromPayload()`
  now throws on an explicitly empty `iss`/`sub`/`aud`/`type`, and the hub's
  `JwtHandler::validateAccessToken()` maps that throw to null. The Alexa
  linked-account test had pinned the OPPOSITE vendor behavior as its premise —
  a minted empty-sub token that "validates happily" — so the premise leg went
  red on the new vendor while the security outcome it guards (refusal before
  any database question) never wavered: the defense simply moved upstream and
  widened to every `JwtHandler` consumer.
- The test is re-driven as a two-layer law pin: the parse layer refuses the
  empty-sub token (red against any pre-v0.54.0 vendor — measured on a
  re-vendored parent clone, green at tip), and the resolve layer reaches no
  database (green on both vendors — the continuity law). `AlexaAccountLink`'s
  own empty-sub belt stays as defence in depth; `JwtHandler` is final, so the
  belt cannot be driven through a stub while the parse law holds, and the
  docblock names the regression shape that would reach it again.
- Battery attribution at this tip: the only other non-green legs are the two
  documented local-venue gaps (the swoole-dependent `RelayProxyBridgeTest`
  error trio, byte-identical on the parent vendor, and one order-dependent
  `stream_socket_client` warning bucket that did not reproduce on the parent
  re-run nor stand-alone); CI — where swoole is installed — is the
  authoritative leg for these classes.

### Changed [hub-w24L1] — LW-085: composer re-vendor `detain/phlix-shared` v0.53.0 → v0.54.0; vendored settings-schema surface and wire held unmoved — 2026-11-10

- The constraint moves to `^0.54.0`, targeting the newest live tag re-derived at
  execution by a full-list `ls-remote refs/tags/*` (v0.54.0 = tag object
  `dcba451a`, peel `55f3e680`); the lock delta is the shared block's
  source/dist references and the content-hash only — zero transitive
  re-resolutions, whole-lock audit green.
- Survey of the tag diff over every shared class the hub consumes
  (`Phlix\Shared\Hub\*` DTOs, `Auth\JwtClaims`, the relay codec, `Hmac`, the
  Arr family): no public signature moved. The DTO rework is a shape-identical
  `final class` + per-property `readonly` → `final readonly class` conversion,
  and every new method in the diff is a private or internal helper. The
  `Phlix\Shared\Schema\` family is untouched in the diff, so the vendored
  hub-settings schema surface (whose key rows are wave-6 owner items) stays
  frozen; no hub-side adaptation leg was needed — the server sibling's
  `SettingsMasker::declaredSettings` adapter (server `080cb724`) consumed the
  typed-settings narrowing on a surface the hub never imports.
- The LW-082-b dialect handoff stays open: the estate SSOT class
  `Phlix\Shared\Relay\SyncPlayDialect` (shared `b67d920`) landed ABOVE the
  v0.54.0 peel and is still absent from vendor, so the hub-side canonical
  constants + literal-binding token scan remain the effective teeth until the
  next shared tag (v0.55.0 — owner-gated).

### Fixed [hub-w21L6] — SH-094 + SH-096 (grouped docs commit, per-row legs below) — SH-096: README truth pass — duplicated --no-proxy sentence deduped, rate-limit env-override claim given its two file-only exceptions, password-reset prose says what the endpoint actually does (generates + returns one fresh random password), HUB_UPDATES_* rows moved out from under the rate-limit table, dev-gate vocabulary aligned to the code family (`dev`/`development`/`local`) across all four gates' prose, JWT-secret row names the PHPUnit/test-env skip seam, backup recipe carries its own credentials through a 0600 option file + `umask 077` instead of assuming who happens to authenticate `mysqldump` — 2026-11-10

- Closed-with-proof legs of the same card rows (already true at tip before
  this commit, verified line by line): the stale-pin paragraph is stable-form
  since c0784a7c, the invites and dashboard-counts truths landed with
  569ad2dd (SH-088/SH-093), the docker `--env-file` argv-leak note was already
  in *Containerized install*, the installer's xdebug disarm history is told
  verbatim in the `XDEBUG_MODE` row, and the ui-asset-rebuild secret-writing
  recipe is already the argv-clean heredoc form.

### Fixed [hub-w21L6] — SH-094: federation prereqs state the real direction (leaf dials master — a pure leaf needs no inbound federation port; the 409-while-disabled law is mutations-only, reads stay open to configure the pairing), the example peer URL gets TLS-truthful annotation, the *Firewall the exposure* bind block and the offline-troubleshooting cite now describe post-SH-064 reality (`:8803`/`:8804` honor `HUB_WS_BIND`, `:8802`/`:8805` hard-code all-interfaces), the eight new SH-064 env knobs get Configuration-reference rows — including the true supervisor semantics (`:8803`/`:8804` refusals abort boot; only federation's refusal is supervisor-skipped) — and the XDEBUG trace-directory claim drops an unprovable mode for a stable-form container-surface statement; `docs/websockets.md` gains the `:8803` TLS/bind posture block and the `:8804` default-vs-opt-in distinction — 2026-11-10

### Added [hub-w21L6] — SH-064: the two client-facing WS listeners (:8803/:8804) gain the M21/M22 TLS posture family — opt-in native wss://, fail-closed mandate, loud plaintext advisory — plus a bind-host knob; defaults unchanged — 2026-11-10

- `ClientRelayWorker` (:8803, relay bearer tokens) and `SyncPlayRelayWorker`
  (:8804, join-frame member auth) previously bound `0.0.0.0` plaintext-only
  with no posture machinery at all — the TLS work that shipped for :8802
  (M21) and :8805 (M22) never reached the client-facing pair. Both now speak
  the same tri-state: `HUB_CLIENT_RELAY_TLS`/`HUB_SYNCPLAY_TLS` (+
  `_CERT`/`_KEY`) bind `wss://` with the estate-hardened ssl context (new
  `WsTlsContext` kit — cipher list byte-committed against the RelayWorker
  shape), `*_REQUIRE_TLS=1` without material REFUSES the bind loudly before a
  socket exists, and the default posture stays warn-only: one security
  advisory per worker at boot naming the payload at risk and every cure knob.
  No default is flipped (F2): plaintext binds continue exactly as shipped;
  `TlsMaterialWatch` covers change-after-boot on the TLS legs.
- `HUB_WS_BIND` makes the previously document-only escape real: it governs
  ONLY the :8803/:8804 pair (their binds were raw literals), defaulting to
  the historical `0.0.0.0`; proxy-fronted hosts can pin `127.0.0.1`/`::1`
  without editing code. The :8802/:8805 binds are byte-frozen by their own
  suites and stay untouched.
- Three new suites (`ClientRelayWorkerTlsPostureTest` 14,
  `SyncPlayRelayWorkerTlsPostureTest` 13, `WsTlsContextTest` 3 — blessed into
  the parallel durations cache in the same commit), red-first at parent;
  seven planted mutations (refusal→log downgrade, plaintext advisory silenced
  ×2, bind default flipped, cipher softening, bracket stripping, config
  default flip) each redden named tests — transcripts in
  .reviews/2026-11-10/FIX-hub-w21L6.md.

### Fixed [hub-w21L6] — SH-071: the static-serving fast path gets a method gate (GET/HEAD only, HEAD bodyless), a hashed-asset detector that actually matches what Vite ships, and a hub-only raw-HTML denial — 2026-11-10

- Method gate: previously any method with a static-looking path got the file
  — HEAD received a full entity (keep-alive framing desync: the vendor encoder
  has no HEAD suppression) and POST/PUT/DELETE could read files off disk. The
  fast path now consults `staticFastPathMethodDisposition()`; GET keeps its
  byte-identical legacy shape (wire-pinned against the real committed
  manifest), HEAD answers through the estate's S247 `BodylessResponse` with
  the GET-equivalent authoritative `Content-Length`, every other method falls
  through to the router's uniform 404 — deliberately NOT 405: the hub has no
  verb oracle anywhere by documented law and this surface would not start one.
- Hashed detection: the `.hex6-12.` classifier never fired on the shipped
  bundle (census: zero matches across every committed file — Vite glues mixed
  base64url hashes with a DASH), so every immutable chunk was served with the
  short revalidating shape. `isHashedAssetPath()` keeps the legacy branch and
  adds the exact 7-8-char dash-hash tail (boundary disclosed in the docblock);
  a census test walks the committed assets tree so a future rename class can't
  silently fall out. This also makes the `Response::html()` docblock's promise
  that hashed assets stay immutable true for the first time.
- Raw shell denial: `public/assets/app/index.html` is build metadata, yet the
  fast path served it ahead of the router — a nonce-less, runtime-config-less
  SPA shell cached for a day. A hub-only `isStaticHtmlDenial()` arm refuses
  `.html`/`.htm` on this path (the live shell stays
  `SharedUiController::shell()`); the cross-repo coordinated
  `DENIED_STATIC_EXTENSIONS` list (server twin 85c06de1, estate-pinned) stays
  byte-identical.
- The gates were extracted from the `onMessage` closure into named public
  static seams so each is unit-pinnable; a source pin keeps the closure's
  wiring to them load-bearing (red-first transcript + five named mutation
  convictions in .reviews/2026-11-10/FIX-hub-w21L6.md).

### Added [hub-w21L6] — LW-082-b: the `:8804` canonical dialect gets a hub-side SSOT constant pair; the catalog test derives from it (plus a token-scan binding the constants to the dispatch literals) — tests-only + docblock-visible constants, zero behavior change — 2026-11-10

- `SyncPlayRelayWorker` now carries `CANONICAL_MESSAGE_TYPES` (the SPEC §3
  catalog this relay knows) and `CANONICAL_SERVER_ONLY_TYPES` (its inbound-
  refusal half). The canonical-dialect test file's hand-transcribed refusal
  list — one leg of the estate-wide catalog triplication LW-082-b registers —
  is replaced by a live import of the constants.
- A live import that reads constants nobody binds is the SH-024 vacuity class,
  so the file gains a token scan: every `syncplay_*` literal the worker source
  speaks OUTSIDE the two constant definitions must equal the catalog set, both
  directions (a new dispatch arm missing from the catalog, a catalog name the
  worker never speaks, or a renamed constant member each redden it; the three
  plants are transcribed in .reviews/2026-11-10/FIX-hub-w21L6.md). Shape law
  (list, unique, prefix, refusal-set-subset) pinned alongside.
- Estate SSOT note: `Phlix\Shared\Relay\SyncPlayDialect` (LW-082-a) landed
  above the vendored shared tag, so the cross-repo live import is gated on the
  next shared release — recorded as a report-only handoff row in the same
  register. Dispatch arms are untouched: the refusal bytes stay exactly as
  reviewed.

### Fixed [hub-w20L3] — federation hint gains the peers-are-hubs terminology note; served /app rebuilt (review hub__pm #6) — 2026-11-10

- The vendored `@phlix/ui` federation page still renders "Connect with other Phlix
  servers" and "Peer server URL" while the README glossary defines a peer as the other
  **hub** of a federation link. That copy lives upstream — `web-ui/package.json` is only
  its pin carrier and stays untouched by a copy fix (the cure ships with the next ui
  re-pin wave). Hub-side, the `HubFederationPage.vue` hint gains one terminology sentence
  declaring the hub-side vocabulary canonical.
- Rebuilt the served portal with the CI venue (node 24.20.0, npm 11.19.0,
  `NPM_CONFIG_USERCONFIG=/dev/null`, `npm ci && npm run build`): consecutive builds were
  byte-identical across all 198 tracked artifacts (`.vite/manifest.json` included), and a
  post-commit rebuild reproduces the committed tree with an empty diff — the S253 gate
  shape. A control build from the pre-change tree reproduced the previously committed
  bundle exactly, so the follow-up diff is the
  legitimate rename cascade of one entry-carried copy change: 102 chunk renames plus
  `.vite/manifest.json` and `index.html`, zero stale orphans. Carrier rotation
  `index-Du6IJpw1.js` (md5 `e752999b…`, 487,225 B) → `index-Co0RZtX4.js` (md5
  `58ac0bba…`, 487,588 B).

### Fixed [hub-w20L3] — CHANGELOG structural hygiene + errata (review hub__writer #1/#6/#7/#9) — 2026-11-10

- Rejoined the pin token split by a line wrap inside the v0.99.16 re-vendor entry
  (`0.5.6@` + newline + the sha → one span). Structural only — the recorded value is
  unchanged and re-verified at this writing: `git ls-remote
  https://github.com/detain/phlix-contracts refs/tags/v0.5.6^{}` peels to exactly
  `c89c8420cd4d50e51f232885754cb74c92a9e05c` (annotated tag object `9f04fc50…`).
- Added a disambiguation note under the mid-history duplicate `## [Unreleased]` heading
  (the one sitting between `[0.4.0]` and `[0.2.0]`); its block — Phase 6/Web UI content
  and the 0.5.0 correction blockquote inside it — stands verbatim. The live block is the
  file's first heading.
- Declared the heading/date convention in the preamble (writer #9). Historical deviations
  are NOT rewritten: `[0.5.0]` and `[0.4.0]` really shipped the same day (2026-07-20) with
  hyphen-style dates while `[0.2.0]`/`[0.1.0]` use em dashes, and the released chain skips
  a `[0.3.0]` heading entirely. Errata, invented nowhere.
- Date erratum: the entries "the invite-link 201 echoes the effective fields" (HUB-m29),
  "the 429 auth envelope gains its human sentence" (HUB-m13) and "deadlock retries decide
  on wire codes, not English text" (HUB-m56) are stamped `2026-11-05` but were authored
  and committed on 2026-11-04 (`fe7be52b`, `a86aa2a6`, `fa0e1a4e` — all three, git
  authorship re-read at this tip). The stamps stand verbatim; this entry is the record.

### Fixed [hub-w20L3] — README truth batch: federation portal coverage, invite redemption prerequisites, DB-password boot gate, Dashboard counts (hub w20 L3, six-row HH docs batch) — 2026-11-10

- SH-087 (review hub__enduser #1, hub__pm #2): the federation walkthrough opened with
  "everything below is also exposed in the portal". Not so — the vendored
  **Federation**/**Federation Shares** pages (checked against `@phlix/ui` v0.99.26's
  built calls and `src/Application.php`'s federation route list) carry the peer roster
  (add/remove) and the offer replies (incoming accept/reject; outgoing view/revoke)
  only. The preamble now enumerates coverage vs. absence, and Steps 3-5 carry **(API
  only)** markers on the `leaf_hub_id` binding, the `role`/`is_active` hub-config flip,
  the relay and admin-delegation toggles, named delegations and outgoing-offer creation.
- SH-088 (review hub__enduser #2, hub__pm #7): four sites claimed an invite "creates the
  account AND the library share", called tokens "signed", or pinned them as inherently
  "single-use". Code truth: the token is `bin2hex(random_bytes(32))` stored only as a
  SHA-256 hash (nothing signature-verifies it); redemption
  (`POST /api/v1/me/invite-links/{token}/redeem`, `AuthMiddleware` per `openapi.yaml`)
  bails `401 auth.required` without a signed-in user (`InviteLinkController`), so the
  invite grants the share and never the account; `max_uses` is creator-settable (int,
  minimum 1 — the default). Features, the page tour, the `signups_disabled` row and the
  `invite_links` table row now say exactly that.
- SH-090 (review hub__ipd #1, the part still open at this tip): the install note asserted
  "the boot gate polices only `HUB_JWT_SECRET`", the update section promised every unset
  var "falls back to its documented default", and the env table listed `phlix_hub` as the
  `HUB_DB_PASSWORD` default — all three contradict `config/database.php`, which refuses
  boot unless dev/local `APP_ENV`/`HUB_ENV`, the `PHLIX_HUB_ALLOW_DEFAULT_DB_PASSWORD`
  escape, or PHPUnit admits the published literal. All three rewritten to the gate's
  verbatim admissions. (The escape's Configuration-reference row landed earlier via
  29adb633 and the php.ini line-cites were swept by 62a46866 — those legs closed with
  proof, not redone.)
- SH-093 (review hub__enduser #3-#5, hub__pm #3/#5): the Dashboard tour row promised
  "users, servers, parties, traffic"; `StatsRepository::dashboardCounts()` answers
  servers (total/online/offline), active relay sessions, pending requests and user
  count — plus the recent-audit list on the page. Rewritten. The Server Traffic tour row
  and the Security page's session wording were already corrected by earlier drift lanes
  (bcf42afc era) — closed with proof.
- Docs-only: zero wire/schema/code change; contracts registry untouched.

### Fixed [hub-w18L2] — federation write-path atomicity + strict booleans + honest responder fields; admin error-shape consistency; maintenance-mode visibility; scheme-honest relay steer copy; written copy conventions (hub w18 L2, six-row DD batch) — 2026-11-10

- SH-077 (`FederationController`): `PUT hub-config` is now two-phase — every supplied
  field validates BEFORE any write or leaf intent leaves the process; previously a
  `{role, malformed-url}` body persisted the role switch (including the worker
  disconnect/connect requests) and then answered 400, leaving the hub on a side its
  admin never confirmed. `toggleRelay`, `toggleAdminDelegation` and the `is_active`
  arm parse their boolean fields STRICTLY — real booleans plus the documented
  `'true'/'false'/1/0/'1'/'0'` spellings; anything else, a missing field included,
  answers 400 `invalid_payload` with a `reason` naming the field instead of silently
  persisting FALSE. Incoming-offer frames stop presenting the responder as an
  accepter: the list carries `responded_by` honestly and keeps `accepted_by` non-null
  only for real accepts; the reject response names the responder via
  `responded_by` (DB columns untouched — it was the wire field that lied).
- SH-078 (`AdminUserController` + `openapi.yaml`): create/update accumulate EVERY
  per-field problem into one 400 (`{error:'Validation failed',
  code:'validation_failed', field_errors:{…}}`, mirroring the hub's own
  settings-controller law) instead of bailing at the first; a PUT carrying no
  recognized fields answers 200 with a distinct no-op message instead of claiming
  an update; delete and set-admin state conflicts (self-delete, last-admin,
  self-demote) move from 400 to the hub's own 409 conflict shape
  `{error:'Conflict', code, message}` — `cannot_delete_self`, `last_admin`,
  `cannot_demote_self` are all registry codes, zero new wire codes — and the four
  admin-user operations document their 400/409 legs in the spec.
- SH-079 (`web-ui` + `MaintenanceGate` docblock): maintenance mode becomes visible
  instead of a scatter of failed buttons — a portal-level notice
  (`web-ui/src/utils/maintenanceNotice.ts`, installed after mount, headless-pinned by
  `web-ui/tests/maintenance-notice.test.ts`) keys on the uniform 503
  `provider_unavailable` frame, states the cause and links to the admin settings
  page; the exempt escape-hatch surfaces answer non-503, so the toggle that ends
  maintenance stays reachable and the banner clears itself. The frame shape is now
  load-bearing on both sides of the boundary and pinned in both directions. The
  `/app` bundle was regenerated deterministically (×2 `diff -r` clean); the entry
  chunk rotates `index-DiyOxnYu` → `index-Du6IJpw1` and the chunk-name wave is
  reference rotation, disclosed in the lane register.
- SH-081 (`RelayController` + `ClientMountController`, owner-ratified reduced seam):
  the `:8802` 426 leg hoists ONTO the existing `825e70dd` endpoint seam, so its
  sentence can no longer promise WSS on a plaintext-default bind — it steers the
  actual `ws://`/`wss://` endpoint and gained the machine-readable `ws_endpoint` leg;
  the `:8803` 426/501 pair and the `:8802` 501 now speak one canonical steer family
  sentence; the 501 body's `protocol` key (prose squatting in a machine-field slot,
  zero readers estate-wide) is retired — the framing pointer rides its honest legs
  (`docs` + the Link header). The `wss://` announcement carve-out stays reciprocally
  live; the promoted 426 whole-frame pin rotated in the same commit.
- SH-083 (README): the two copy conventions are WRITTEN law now — no terminal
  periods on API message legs (the quota-frames M58 law, generalized; legacy
  period-carrying arms named and grandfathered pending a coordinated copy wave) and
  prose spells `ID` while machine keys stay snake_case. New strings shipped this
  batch obey the law from birth.
- LW-064-b closed with proof, zero diff: the hub's only `HeartbeatDto` construction
  site (`ServerController`) has passed the strict-libraries flag since the
  a1a7652a era; the reviewed default-invites drift lives in `phlix-shared` and its
  default-side flip stays an owner-gated plan note. The card's
  `src/Hub/HeartbeatDto.php` coordinate never existed in this repo.

### Chore [ui-26-1110] — re-vendor `@phlix/ui` #v0.99.26 + `/app` SPA regen + the CP-013 prose folds (hub w34L2, cookie-era ui tag, hub leg of the .26 consumer wave) — 2026-11-10

- Tag-form re-pin of the served SPA's vendored library v0.99.25 → v0.99.26 (tag object
  `74c120bc`, peel `dc2e70fe` == ui master tip, ls-remote-verified; ui-ci run `42782879327`
  success): carries the ui-side cookie-era legs — CP-014 cookie custody (`CookieTokenStore`,
  same-origin-gated credentials policy, boot probe), CP-016 401 single-flight refresh +
  credentials-consistent logout, CP-017 cookie-mode suites + custody pin flips, the w32
  review MAJOR-1 forward-fix (single-flight HOLD pinned through delayed settle, 9ae8628a +
  c3a5a411), CU-126's pinia-peer widening and LW-072's root-barrel `PageHint` naming. This
  is the client twin of the hub's shipped CP-011/012/013 family.
- `web-ui/package.json` 1+/1-; lock 5+/5- (npm 11.19.0 `--package-lock-only`,
  `NPM_CONFIG_USERCONFIG=/dev/null`, node 24.20.0; re-run idempotent): ui version/resolved/
  integrity triple + root echo + the ui node's `pinia` peer mirror `^3.0.0` →
  `^3.0.0 || ^4.0.0` — an UPSTREAM CU-126 edge (e2c45746), not a resolver artifact;
  contracts holds `#v0.5.7` and syncplay `#v0.1.7`, and no hoisted-node repair was needed
  this wave (the .25-era npm stale-node class did not recur — the contracts edge did not
  move). Fresh `npm ci`: installed tree byte-identical to the codeload tag (npm's
  `.npmignore` swap disclosed) — `phlix-ui.js` `7cea63d4`, `player.js` `a6428a08`, dist
  aggregate `0c957181`.
- `/app` rebuilt: deterministic ×2 (`diff -r` clean), 198 files, aggregate md5 recipe
  `e30ab33006113c66150ba23abbd85963`; stamp `0.99.26` on `index-DiyOxnYu.js`, zero
  `0.99.25`/`.24`/`.23` residue; carrier rotates `PlayerPage-Bp-fkb06-CGqbc3Gf` →
  `PlayerPage-5onGq7ES-Bfs7ug0N`; delta 123↔123 rehash rename pairs + 2 in-place
  (`index.html`, `.vite/manifest.json`) + 73 byte-identical.
- Four pin-era docblocks rotated v0.99.25 → v0.99.26 from the tripwire's own conviction
  (`ui-pin-currency` 2F pre-rotation at 152, green after — the coordinates moved THIS
  wave): `safeHref` `dist/index.d.ts:218`→`:219` (LW-072's insert shifted it), dial law
  `:16` unchanged (re-executed byte-equal), locale exports now `:256`/`:257` (+1, no prose
  coordinate to move), and `HubPageHint.vue`'s premise FLIPPED — upstream now names
  `PageHint` on BOTH barrels (`dist/index.d.ts:30`; typed-import probe re-executed:
  `vue-tsc` RC=0), so the docblock states the .26 reality and the swap-and-retire of the
  hub wrappers is UNBLOCKED behavior work, still registered at [tag-wave C2].
  `HubWatchPartyPage.vue`'s historical `v0.99.13` posture sentence follows the
  .20/.21/.22/.25-wave precedent of non-rotation (no measured red; claim re-executed
  true at .26: dial exports present, `SyncPlayPage` still the only unexported component).
- S181: base tip `25d6e1c7` measured RED today through the reporter's own seam — hub,
  server AND windows 1 behind the live `v0.99.26` ladder (3 blocking rows; tizen already
  CURRENT via its landed .26 leg). This commit brings the hub row CURRENT; the job's
  verdict at this tip additionally grades the two external legs' landing order — attested
  in the lane register (`.reviews/2026-11-10/FIX-hub-w34L2.md`).
- Folded with the re-pin (prose-only legs, from the closed cookie-family DDs): see the
  next entry.
- Gates: web-ui `node --test` 152/152 (2F→0F by the rotation, suites unchanged); K=24
  `Unit,Integration` battery merged 5794T/46604A/169skip — exact parity with the parent
  (zero tests added/removed), sole red bucket the 3 pre-existing RelayProxyBridge
  swoole-absence HOST errors (CI installs swoole; parent class); phpstan level-9 corpus
  `[OK]`; psalm (docker 8.4 venue) tests corpus — zero hits in the files this lane
  touched; phpcs S299 corpus 651 files 0E/0W held + bare PSR12 clean on the changed test
  file; ceremony suite re-run OK 6/63 after the comment cure. PHP src untouched; zero new
  wire codes; zero src/ behavior change; no migrations.

### Fixed [cookie-prose-fold-1110] — CP-013 entry characterization erratum: the per-seam suites are NOT all mocked-token (tests-only comment cure; hub w34L2 carrying the closed DD queue) — 2026-11-10

- The CP-013 entry above [hub-w32L1-1110] (and the `CookieAuthCeremonyTest` class header
  it mirrors) characterized EVERY previous CP-011/012 suite as pinning its seam "with
  mocked string tokens." The read-side pair does not: `CookieAuthFallbackTest`
  (`tests/Unit/Http/Middleware/`, :65-69/:78-83/:116) and `CsrfOriginGuardMiddlewareTest`
  (same dir, :71/:173/:189) mint REAL JWTs through a same-secret `JwtHandler` — verified at
  tip before this cure. The characterization was only true of the issuance-side pair
  (`CookieDualEmitTest`, `CookieOriginAuthRoutesTest`: zero `new JwtHandler` occurrences,
  measured). CP-013's genuine novelty is not real-vs-mock tokens but the
  issuance→read CONTINUITY of the same artifact across the two layers — mocked issuance
  pins can never catch the layers disagreeing, and directly-injected real mints never cross
  the controller→middleware boundary. The test-file header is corrected in place (comments
  only, suite re-run green); this entry forward-corrects the CHANGELOG per the
  append-only verbatim-history law — the historical entry stands unedited.

### Added [hub-w32L1-1110] — CP-013: the cookie/CSRF ceremony suite layer + parse-false arm conviction (COOKIE-DESIGN §7 gap inventory, tests-only — zero src/wire change; folds the CP-011-DD review minor the w31L2 reviewer left open)

- **CookieAuthCeremonyTest** (`tests/Unit/Http/CookieAuthCeremonyTest.php`,
  6 legs/63 assertions — the §7 scenario layer): every previous CP-011/012
  suite pins ITS seam with mocked string tokens; this suite runs the two
  layers TOGETHER on real minted JWTs (same secret issues and validates),
  owning laws that lived only in docblocks until now — the full browser arc
  (login dual-emits the real access JWT → the issued cookie authenticates a
  same-site write → hostile Origin refuses the same jar with the byte-exact
  403 frame BEFORE hydration → cookie-sourced refresh rotates the pair → the
  rotated jar flows through the guard → logout reads the rotated refresh and
  clears both names, wire-proven Max-Age=0 pair → the emptied jar answers
  401 `auth.required`, not a guard frame); the §2.5 Sec-Fetch belt ON THE
  MIDDLEWARE ROUTE (CP-012 pinned belt legs in the pure law and the
  controller arms only — the AuthMiddleware seam had none); bearer/device
  immunity through the WHOLE lifecycle (login→write→refresh→logout, all
  hostile-Origin, all ungated); the §7 rollback law PAIR at ceremony scale
  (master-switch OFF stops every Set-Cookie on login AND refresh arms while
  the still-live jar keeps authenticating AND keeps meeting the guard —
  CookiePolicy's class-docblock law, testless since CP-011); and the two
  custody CROSS-CHECKS (issuance normalizes the default port while the guard
  refuses it — `Origin: https://HOST:443` vs bare Host EARNS the cookie and
  is REFUSED the rotation, the ratified divergence now pinned on the wire
  with a both-ports-named control; and the device marker is an ISSUANCE axis
  only — cookie-lineage + marker + hostile Origin is still 403).
- **CookiePolicyOriginLawTest +4 legs/+4 assertions** (19/29 → 23/33; the
  folded REVIEW-w31L2hub.md minor: the `parse_url === false` guard arms in
  `stateChangingRequestOriginAllowed()` had ZERO test inputs — the corpus's
  only "unparseable" value `not a url` parses to a path-only ARRAY and walks
  past both guards (reviewer's executed probe: soften either arm to an
  empty-parts fallback ⇒ F=0). New shape `http://x:bad` (non-numeric port ⇒
  genuine parse FALSE): one direct refusal leg per arm (first inputs ever to
  REACH the guards) plus one DISCRIMINATING leg per arm (parse-false header +
  EMPTY Host: the fallback would match host `''` against the empty-Host
  server parts — a double-empty coincidence it ACCEPTS and the shipped guard
  refuses). Mutations: origin-arm fallback ⇒ exactly 1 red (its
  discriminator); referer-arm fallback ⇒ exactly 1 red (its own); the two
  discriminators convict their arms SEPARATELY.
- **durations blessed IN THIS COMMIT** (323→324 entries, serial Unit junit,
  w32L1 provenance stamp): the S468 DurationCacheTracksSuiteTest red-firsted
  exactly on the unblessed file (4 failures at plant, 9/9 green on bless) —
  the 256f8ab4 fail-loud class stays closed. Measured: ceremony suite 6
  legs/63 assertions, law suite 19/29 → 23/33 (+10 tests/+67 assertions
  exact across the pair); K=24 Unit,Integration battery merged
  5794 tests = parent 5784 + 10 exact (sole local red bucket the 3
  pre-existing RelayProxyBridge swoole-absence host errors; CI-merged
  assertions rise by the ceremony+law delta at headSha); S299 corpus
  650→651 files 0E/0W (mid-lane catch: 8 LineLength warnings on the first
  draft, wrapped, re-blessed); phpstan [OK] (host = CI-faithful no-swoole);
  psalm tests-config "No errors found!" on both files (2 non-gating INFOs
  match the shipped CookieDualEmitTest idiom); §7 WS-handshake and
  grace-window rows declared N/A-with-proof for the hub in the lane register
  (no cookie carrier exists on :8802-:8805; server surfaces belong to
  server lanes).

### Added [hub-w31L2-1109] — CP-012: the CSRF Origin guard for cookie-lineage state changes (hub twin of the server's ratified validateCsrfOrigin/validateSameSiteOrigin law, COOKIE-DESIGN §2.5/§4.2, owner ruling CD-8a): cross-site cookie POST/PUT/DELETE/PATCH now answers the server's byte-ident 403 `csrf.invalid_origin` frame BEFORE identity lands or side effects run, bearer lineage stays CSRF-immune by pinned law — plus the CP-011-DD truth carry: every bearer-only docblock/README/openapi surface that stopped being true at 506110fa now states the shipped cookie reality (zero new wire codes)

- **CP-012 guard** (`src/Hub/CookiePolicy.php` gains
  `stateChangingRequestOriginAllowed()` + two private helpers — purely additive,
  zero restructure of the CP-011 primitives; `src/Http/Middleware/CsrfOriginGuard.php`
  new; `src/Http/Middleware/AuthMiddleware.php`, `src/Http/Controllers/AuthController.php`):
  the second half of the §2.5/§4.2 pair. The server gates at global dispatch
  because its authenticator runs everywhere; the hub authenticates per-route, so
  the law rides THREE seams: inside AuthMiddleware after the token validated and
  the existence gate passed (BEFORE hydration — a refused request leaves no
  userId/claims), and inside the two auth routes that run without the middleware
  yet consume cookie lineage since CP-011 — POST /auth/refresh and POST
  /auth/logout — BEFORE the rotation or revocation side effect (a rejected CSRF
  logout is not a logout: no jti revoke, no jar clear). Lineage scope uses the
  server's own primitive: bearer presented (null/'' — the same test
  `extractToken()` precedence runs on, now shared as `presentsBearer()`) →
  exempt; cookie-sourced → gated; requests that never authenticated answer the
  existing 401 envelopes first (the 403-vs-401 order is never a carrier oracle).
  The header law mirrors the server ratification exactly: no Origin AND no
  Referer refuses fail-closed; literal `null` Origin refuses (M-SERVER-76);
  parsed hosts compare RAW case-sensitively with the both-present-or-both-absent
  port rule and NO default-port normalization; Referer and Origin legs both run
  (one forged header cannot hide behind the other). Deliberately NOT shared with
  the lowercasing, port-normalizing `originIsSameSite()` issuance classifier —
  validation is stricter by design, the same split the server's own pair of laws
  keeps. The empty-string-Origin accept quirk is pinned at the server's shape,
  not polished. The §2.5 `Sec-Fetch-Site: cross-site` reject belt is the design
  ADD the server has not grown (one-directionally STRICTER hub — the server-side
  twin row is carried by the lane register). Rejection is the server's compact
  403 frame byte-for-byte (`{"error":"CSRF validation failed",
  "code":"csrf.invalid_origin"}`); the code pre-exists in the openapi codes enum
  and the vendored contracts fixture — ZERO new wire codes; no log line, server
  parity. §2.5 keeps `SameSite=Lax` as the FINAL attribute — the guard and the
  attribute are complementary, the CookiePolicy class docblock now carries that
  law instead of an interim hedge.
- **Truth carry (the CP-011 DD's prose minors, shipped here)**:
  `src/Application.php` (class-docblock route list rewritten to the shipped
  surface — the form-era POST /signup|/login|/logout and SSR landing are
  redirects only; OAuth-consent bullet's bearer-only claim),
  `src/Http/Controllers/McpController.php` (bearer-only parenthetical, reworded
  without cookie-name literals so the wiring guard's confinement law holds),
  `README.md` (the HUB_COOKIE_INSECURE row and the auth paragraph),
  `openapi.yaml` (login/register/logout/refresh descriptions, the `AuthSession`
  schema, `bearerAuth`, the CORS section). The DD's m2 unowned-mirror row is
  PICKED UP: a `cookieAuth` apiKey scheme is DECLARED (§3 mirror law) with an
  exemplar `security` reference on GET /api/v1/me, and logout/refresh gain 403
  response entries; the bulk operation-level cookieAuth sweep stays a register
  seam note. Redocly lint: 38 warnings parent vs tip — no drift;
  OpenApiSpecMatchesRouterTest green unmodified.
- **Tests**: 3 new suites, 44 legs / 114 assertions —
  `tests/Unit/Hub/CookiePolicyOriginLawTest.php` (19T: the pure-law matrix incl.
  the pinned server quirk and belt semantics),
  `tests/Unit/Http/Middleware/CsrfOriginGuardMiddlewareTest.php` (13T: the
  bearer-immunity centerpiece — valid bearer with a foreign Origin AND headerless
  bearer must pass, the M8 class whose violation would brick every native
  client; auth-precedes-guard ordering pins; byte-exact rejection frame),
  `tests/Unit/Http/Controllers/CookieOriginAuthRoutesTest.php` (12T: refusal
  before `AuthManager::refresh()`/`logout()` side effects via never()-expects,
  body-precedence exemptions, the credentialless-logout clear, §5 login/signup
  issuance exemption). Red-first at 506110fa: 7 behavioral convictions (cross-site
  cookie mutations authenticated; the revocation strike ran) + 19 law-suite
  errors (API absent at parent). Mutations M1-M8 each convicted by named tests
  (M6's first pass was an EQUIVALENT mutant — the `null` limb already shadowed by
  host mismatch — cured by adding the empty-Host distinguishing leg before
  re-running to exactly 1 red). Two existing CP-011 interim legs
  (`AuthMiddlewareTest::testMutatingApiRequestWithOnlyCookieAuthenticates`,
  `AuthControllerTest::testRefreshJsonAcceptsLegacyCookieFallback`) updated to
  carry the same-site Origin a real SPA sends — the guard convicts their
  headerless interim posture BY DESIGN; rejection is owned by the new suites.
  Durations blessed in this commit (serial Unit junit).
- **Measured at this tip**: K=24 parallel Unit,Integration battery (own docker
  mysql venue, 127.0.0.1:33877) = merged totals 5784 tests / 48116 assertions /
  31 skipped — tests EXACTLY parent-CI 5740 + 44 new legs, zero unattributed
  movement; sole failure bucket = the 3 pre-existing `RelayProxyBridgeTest`
  swoole-absence host errors (same class CP-011 disclosed; CI installs swoole).
  Local assertion delta vs. CI parent (−21) = my +114 minus what the swoole-
  absent host loses on the 3 error legs and the 30-vs-1 skip-class spread —
  CI merged totals at this sha are the authoritative figure. phpstan
  (src+tests single config) [OK]; phpcs S299 corpus gate OK 650 files 0E/0W;
  bare PSR12 clean on every changed file.

### Added [hub-w30L2-round1-1109] — CP-011: auth-cookie dual-emit re-introduced on a policy seam (hub twin of server 7e1b0497): browser-class login/register/refresh get the HttpOnly `phlix_hub_token`+`phlix_hub_refresh` pair ADDITIVELY, the auth middleware reads the cookie after bearer, logout clears the jar unconditionally

- **CP-011** (`src/Hub/CookiePolicy.php` new, `src/Http/Controllers/AuthController.php`,
  `src/Http/Middleware/AuthMiddleware.php`, `src/Http/Request.php`,
  `src/Auth/AuthManager.php`, `src/Common/Container/Providers/HttpServicesProvider.php`):
  COOKIE-DESIGN.md §4.2 re-introduces the hub's deleted cookie half (the AuthMiddleware
  docblock literally recorded "deleted as unreachable code") behind ONE policy seam.
  `CookiePolicy` answers §2.1 custody (device marker / foreign-or-webview Origin /
  no-signal → bearer, byte-ident today; same-site http(s) Origin or
  `Sec-Fetch-Site: same-origin` → browser-class — the hub has NO form-era limb), the
  §7 master switch `auth.cookie.enabled` (shared schema 2683579, live
  `HubSettingsResolvers::bool` read, fail-OPEN; belt AND braces: classify gate plus an
  attach-point consult), and the §2.4 scheme law (`X-Forwarded-Proto` first hop,
  localhost Host any port, or the explicit `HUB_COOKIE_INSECURE=1|true` / stored
  `auth.cookie.insecure` override which drops `Secure` too — never a silent downgrade,
  CD-3a). Cookie NAMES revive the hub's legacy pair deliberately distinct from the
  server's: port-agnostic jars behind one hostname (jar-clobber law).
  signup/login/refresh capture the response, classify, and attach the pair
  (`HttpOnly`, `SameSite=Lax`, session Max-Age = payload `expires_in`, refresh Max-Age =
  new `AuthManager::refreshTtl()` delegate — the two lifetimes can never drift from the
  JWTs' `exp`); the JSON body stays byte-identical (`json_encode` compact, ZERO new wire
  codes). Refresh/logout accept the cookie as second lineage source (body token keeps
  precedence); logout clears both names on EVERY path — revocation hygiene, not
  issuance. The read fallback in `AuthMiddleware::extractToken` is intentionally NOT
  gated by the switch (presented artifacts are validated, never re-adjudicated) and
  bearer precedence is absolute, so mobile/console/rok/tizen/windows wire behavior is
  byte-ident. CSRF: SameSite=Lax interim posture; the Origin guard is the next
  registered row (CP-012) riding these same primitives.
- **Tests** (`tests/Unit/Hub/CookiePolicyTest.php`,
  `tests/Unit/Http/Controllers/CookieDualEmitTest.php`,
  `tests/Unit/Http/Controllers/CookiePolicyWiringGuardTest.php`,
  `tests/Unit/Http/Middleware/CookieAuthFallbackTest.php` new;
  `tests/Support/CookiePolicyTestShapes.php` fixture): 47 new legs / 166 assertions —
  pure-policy matrix (fail-open/env forms/scheme table/custody incl. bracketed IPv6),
  dual-emit wire proofs (byte-ident bodies both classes, insecure-env leg, 201 register
  pair, refresh precedence + rotation, cookie-lineage + anonymous logout, compose-level
  Set-Cookie strings), read-path fallback (real JwtHandler tokens, bearer wins, garbage
  hits the same `auth.invalid_token` frame, refresh-type refused), and a source-scan
  wiring guard pinning AuthController as the ONLY cookie minter, the belt, the three
  classify legs, the provider singleton, and the contracts mode-vocabulary literals.
  Red-first at parent recorded per leg (four suites; two frame legs GREEN-at-parent by
  design = the non-regression frames); ten mutations M1–M10 each convicted by named
  tests. Sibling law flips disclosed: `AuthControllerTest` (jar-clear + cookie-fallback
  legs) and `AuthMiddlewareTest` (three cookie legs bearer-era rejections → authenticates,
  SameSite=Lax/CP-012 posture in docblocks).
- **Durations** (`scripts/parallel/test-durations.json`): bless law honoured IN this
  commit — 4 new Unit files entered from a serial Unit junit (5602 tests; the junit's 3
  RelayProxyBridge swoole-absence host errors are the pre-existing class its own
  generatedFrom note already documents).


### Fixed [hub-w17L4-round2-1109] — SH-075: admin request approve/deny second click is a 409 conflict, not a 500 blaming the *arr backend; SH-070: HubRestartController goes `final` behind an injected process-reloader port

- **SH-075** (`src/Requests/RequestManager.php`, `src/Requests/RequestTransitionResult.php`
  new, `src/Http/Controllers/RequestController.php`): `approveRequest()` returned
  a plain `bool` that collapsed three worlds — "you did it", "someone already
  did it" (double-click or the other admin), "the arr backend refused" — into
  one 500 `approve_failed` whose sentence blamed Radarr/Sonarr even for a
  harmless second click; `denyRequest()` was worse: a 500 whose `error` was the
  bare HTTP phrase with no human leg at all (review hub__webux #1). The manager
  now answers a `RequestTransitionResult` enum (`Applied`/`NotPending`/
  `NotFound`/`Failed`) and the controller maps each arm to a truthful status:
  the conflict answers 409 `This request was already approved or denied.`, the
  vanished row answers the same 404 `request_not_found` frame as the
  controller's own pre-read (no oracle), and only a genuine backend refusal
  keeps the byte-identical 500 arr-blame frame. No new wire codes — the
  @phlix/contracts registry is frozen (ErrorCodesContractTest), so the conflict
  rides the already-registered `approve_failed`/`deny_failed`. Deny's losing
  UPDATE re-reads the row to separate conflict from vanished (only the failure
  path pays the extra SELECT); audit + member notification stay single-shot
  across double clicks (pinned). Openapi gains the two 409 nodes.
- **SH-070** (`src/Http/Controllers/HubRestartController.php`,
  `src/Common/Support/ProcessReloaderInterface.php` +
  `src/Common/Support/WorkermanProcessReloader.php` new,
  `tests/Unit/Hub/TestableRestartController.php` deleted): the estate's one
  non-final controller existed only so a test subclass could intercept
  `posix_kill`/`Timer::add`/`/proc`. Measurement showed the seam carried THREE
  overridden limbs, not the one the review named. The OS boundary is now an
  injected port (`?ProcessReloaderInterface` third ctor arg, self-defaulting to
  the Workerman/POSIX adapter — DI wiring unchanged at two args); the
  controller is `final`, the fake is a recorder (`FakeProcessReloader`), and
  the graceful-SIGUSR2/one-shot-timer laws move to source-pinned + real-posix
  tests on the adapter itself (no event loop exists under PHPUnit). Two pins
  keep the class closed: reflection `isFinal`, and the retired seam staying
  absent by class name and by file.

Deltas (measured): `RequestControllerTest` 14 → 19 tests, `RequestManagerTest`
28 → 29, `HubRestartControllerTest` 14 → 19 (no new test FILES — the blessed
`scripts/parallel/test-durations.json` inventory is unchanged).

### Fixed [cert-rotation-hub-1109] — audit §3.1/§3.2/§3.4/§3.5/§5.2: live-path HAProxy binds, loud TLS-material failure, tear-free renewal, single renewal mechanism

- **§3.1** (`scripts/install.sh`): the managed `frontend fe_https` no longer
  depends on cat-merged copies in `/etc/haproxy/certs/` when HAProxy can do
  better. The rebuild now MEASURES the installed haproxy
  (`phlix_haproxy_supports_tls_key_file`) and, on >= 2.9 (every host on the
  supported matrix — Ubuntu 24.04 ships 2.9.x; 22.04/Debian 12 are off-matrix
  per the README's PHP floor), emits per-domain split binds
  `crt /etc/letsencrypt/live/<dom>/fullchain.pem key-file .../privkey.pem`
  for each annotated TLS fragment whose material exists, pruning the stale
  certs-dir copy of those domains. Un-referenceable extras keep a dir bind;
  annotated domains lacking live material keep serving from their copy with
  a loud §3.1 warning. Pre-2.9 falls back to today's merged-copy dir shape
  byte-for-byte. TLS fragments of BOTH co-installed projects are honored —
  the `# Mode`/`# Domain` header law is shared with phlix-server. The bind
  renderer + version parser are pure shell helpers covered by a new
  `scripts/install.sh --self-test` suite (16 assertions, no-root/no-apt).
- **§3.2** (`src/Relay/TlsMaterialWatch.php` new; `RelayWorker`/`FederationWorker`):
  off-pipeline cert delivery no longer fails silently. Boot material decision
  split: MISSING PEM still throws word-for-word today's fail-fast text
  (`FederationWorker` gains the check it never had); exists-but-UNREADABLE
  degrades to a loud RELAY-channel boot WARNING and the listener binds —
  per-connection `TlsMaterialWatch` re-classifies the material at each accept
  and every vendor `enable_crypto` failure now reaches a rate-gated ERROR line
  through a wired `onError` (shared 60 s window, suppressed-count carry,
  recovery line on good return). `assertTlsMaterialReadable()` stays verbatim
  as the strict direct-call contract. Disclosed behavior change:
  `FederationWorkerTlsPostureTest`'s secure-leg previously passed absent
  `/tmp` paths (possible only because federation had NO boot check); it now
  carries real scratch PEMs like its :8802 sibling. New suites
  `TlsMaterialWatchTest` (12) + `FederationWorkerTlsMaterialTest` (3) blessed
  into `scripts/parallel/test-durations.json` with measured values.
- **§3.4** (`scripts/install.sh`): renewal is tear-free. The cron becomes
  `certbot renew --quiet --webroot -w /var/www/phlix-acme` with NO pre/post
  stop/start hooks (the old line tore every HAProxy connection monthly); the
  managed frontend answers ACME HTTP-01 challenges directly (path-anchored
  `http-request return file`, token charset makes traversal impossible). The
  first-install issuance still uses standalone but now only stops the proxy
  when a certificate is actually absent, and retries once after the stop.
- **§3.5** (`scripts/install.sh`): where the installer owns renewal it now
  `systemctl disable --now certbot.timer` + `mask` (idempotent), retiring the
  dual-renewal-machinery trap; the uninstall re-arms the timer only when no
  Phlix renewal cron remains on the host.
- **§5.2** (`README.md`, `docs/websockets.md`): `PHLIX_FEDERATION_CA_BUNDLE`
  is documented as trust-ANCHOR selection — put CA/root certificates in the
  file; never the master's leaf/fullchain (leaves change every ~60 days and
  a leaf-anchored bundle breaks every dial silently at rotation). Truth passes
  alongside: the merge-prose now describes the capability-split bind law and
  webroot renewal, the out-of-band/wildcard provisioning note states the
  phlix-tls 640 + reload delivery contract, the env rows and the listener TLS
  law text match the shipped runtime behavior.

### Fixed [w17L4-hub-1109] — SH-061/066/068: unauthenticated /health redaction, federation dial admission, UUID single-source

- **SH-061** (`src/Health/MaintenanceHeartbeat.php`): the UNAUTHENTICATED
  `/health` payload no longer echoes raw sweep-exception messages — MySQL
  driver text of this shape carries host/user detail. Public surface now
  carries the exception CLASS plus the stable token
  `error_message_withheld_see_hub_logs` (`PUBLIC_ERROR_REDACTION`, redacted
  at the `snapshot()` boundary — the single public builder); the raw
  `class: message` line stays in the operator-visible on-disk record (where
  the 300-char clip still bounds rewrite pressure) and the reapers already
  log full detail. `publicLastError()` is total (null lane, first-separator
  cut, fail-closed on separator-less records). Test flips measured red at
  parent before the cure; `openapi.yaml` `MaintenanceRecord.last_error`
  description rewritten to the new truth.
- **SH-066** (`src/Federation/FederationPeerManager.php`): `buildMasterDialPlan()`
  admission is TOTAL — the raw-`master_url` host fallback (which embedded
  unparseable config strings wholesale into `ws://{host}`) is removed. Hosts
  must be a legal hostname or IP literal (bracketed IPv6 included), ports
  must sit in 1..65535, and a scheme-less bare host is admitted only through
  the explicit grammar lane; everything else throws at plan build. All three
  dial escape sites (boot, reconnect tick, push channel) already catch
  Throwable, so the refusal logs LOUD and the link never dials a malformed
  target — the H-4/H-5 handshake ceremony and the ws-URI+transport='ssl'
  wire shape are UNMOVED. Optional containment:
  `PHLIX_FEDERATION_ALLOWED_HOSTS` (comma-separated exact hosts;
  unset/blank = unrestricted — LAN masters stay legitimate). README env
  table + `docs/websockets.md` carry the law; three stale "malformed URL
  fails in the constructor" prose sites corrected.
- **SH-068** (13 files): every private `generateUuid()` delegate folded onto
  `Ids::uuidV4()` at the call sites — the wrapper bodies were byte-for-byte
  `return Ids::uuidV4();` so behavior (and the wire-pinned UUID shape) is
  unchanged; the two false docblocks (UserRepository's "kept inline … no
  hard dependency", AuditLogRepository's "inline sprintf pattern") are gone
  with their wrappers, the third false one (HubSettingsRepository) likewise.
  `IdsTest::testNoGenerateUuidDelegateSurvivesAnywhereInSrc()` is the
  anti-reintroduction tripwire; the delegate-shape pin in
  `UserRepositoryTest` now lives at the mint (`IdsTest`).

### Chore [w17L4-hub-1109] — SH-069: file-header license token corrected to MPL-2.0

- The repo declares `"license": "MPL-2.0"` (composer.json) and ships the MPL
  LICENSE text, while EVERY headered PHP file claimed `@license MIT` — a
  distribution-level misstatement inherited from the `scripts/add-headers.php`
  template. Mechanical one-line header flip across the headered roster —
  measured census: 285 files by the sed pass (src 222, tests 62, scripts 1),
  the four `@license MIT` single-space variants normalized to the canonical
  three-space shape; 2 src/ files that had drifted in HEADERLESS
  (`Hub/MaintenanceGate.php`, `Hub/HubSettingsResolvers.php`) received a full
  MPL header from the re-run generator, which then re-ran idempotent
  (0 added / 224 skipped). `add-headers.php`'s own
  template corrected so new files emit the truth (it has no file header of
  its own — its diff is the template line alone). Header text only — no code,
  no behavior: of the 295 PHP files this lane touches, 272 are header-only
  and the other 23 carry the SH-061/066/068 behavior or test edits (src 16 =
  the 13 delegate folds + MaintenanceHeartbeat + the 2 generator-added
  headers; tests 7).
- `StaticAnalysisScopeTest::testEveryLicenseTagTellsTheMplTruth()` pins the
  value law (every ` * @license` header line repo-wide reads exactly
  `* @license   MPL-2.0`), the src/ presence law (copyright+license on all
  224 src files), and the generator template law.

### Chore [ui-25-1109] — re-vendor `@phlix/ui` #v0.99.25 + `/app` SPA regen — 2026-11-09

- Tag-form re-pin of the served SPA's vendored library v0.99.22 → v0.99.25 (tag object
  `52ea3cb7`, peel `6e1ce2d8` == ui master tip, ls-remote-verified; ui-ci run `42702476767`
  success): carries the w15L2/w16L1 review-cure waves (login guidance, anchor music nav,
  catalog-rails i18n 533→542, SyncPlay contracts-SSOT truth, color-mix fallbacks; stacked-
  overlay focus routing, SyncPlay reconnect park ladder, socketHint producer truth, dead
  wire-DTO deletions). `web-ui/package.json` 1+/1-; lock 7+/7- (npm 11 `--package-lock-only`,
  `NPM_CONFIG_USERCONFIG=/dev/null`): ui triple + root echo + contracts edge-echo `#v0.5.6`→
  `#v0.5.7`; npm left the hoisted `@phlix/contracts` node stale (same defect disclosed at the
  server .24 wave) — hand-repaired to `0.5.7`/`bedfe69b` (v0.5.7 peel, ls-remote-verified,
  fresh-resolve oracle cross-checked), re-run proved lock idempotent. syncplay holds `#v0.1.7`.
- Fresh `npm ci` (node 24.20.0, npm 11.19.0): installed tree byte-identical to the codeload tag
  — `phlix-ui.js` `0083016a`, `player.js` `0dad2a06`, dist aggregate `25f62b3b`.
- `/app` rebuilt: deterministic ×2 (`diff -r` clean), 198 files, aggregate md5 recipe
  `f3c302d40f38e7cb31cc174bb80ffc63`; stamp `0.99.25` on `index-BkJX2Vpd.js`, zero `0.99.22`
  residue; carrier rotates `PlayerPage-BbWPOZn8-…` → `PlayerPage-Bp-fkb06-CGqbc3Gf.js`; delta
  is a full rehash (139↔139 rename-equal, 2 in-place) — the contracts edge moved inside the
  shared import closure. Post-stage third rebuild equals the staged tree (S253-equivalent).
- Four pin-era docblocks rotated v0.99.22 → v0.99.25 (`HubPageHint.vue`, `i18n/index.ts`,
  `shareLiveness.ts`, `watchPartyWire.ts`); all claims re-executed at the new pin at unchanged
  coordinates (`safeHref` `dist/index.d.ts:218`; `buildHubRelayUrl`/`HUB_SYNC_PLAY_PORT` `:16`;
  PageHint runtime-barrel-only: 0 type-barrel hits, decl at `components/ui/PageHint.vue.d.ts`;
  locale exports `:255`/`:256`).
- Gates: web-ui `node --test` 152/152 (39 suites, baseline-exact — `ui-pin-currency` followed
  the pin); PHP cohort `--filter 'Spa|SharedUiController|StaticAsset|UiPinSkew|ViteAssets|
  RuntimeNpmGuidance'` OK 233/1340 (+3/+15 vs the .21-era figure, pre-existing test growth at
  the intervening tip, zero failures); composer validate --strict; security-audit-check 97
  packages clean. PHP src untouched. No new wire codes, no migrations.

### Fixed [w16L7 SH-050 · SH-051 · SH-052 · SH-053 · SH-054 · SH-059] — the review hub dba/secaudit/devops card, six findings, one wave — 2026-11-09

- **SH-050 (Alexa destination proof).** The signature chain proved a request
  came from AMAZON, never that it was addressed to THIS skill: any Echo
  developer pointing any skill at the endpoint produced perfectly valid
  signatures. The verified envelope's
  `request.application.applicationId` is now pinned constant-time against a
  new `HUB_ALEXA_APPLICATION_ID` config seam, checked after signature,
  cert-chain and timestamp all pass. Unset on dev/test (mirroring the JWT
  secret's and dev-DB password's environment families) leaves the arm inert
  so the existing suite semantics are untouched; unset on a production boot
  rejects EVERY request — an unset identity half is not a gate. Rejections
  travel the existing `ALEXA_VERIFICATION_ERROR` arm: client-visible literals
  byte-identical, contracts registry gains no new code.
  (`src/Http/Middleware/AlexaSignatureMiddleware.php`, `config/server.php`,
  `src/Common/Container/Providers/HubServicesProvider.php`, README.)
- **SH-051 (registration transaction scope).** `AuthManager::register()`
  opened its transaction on the dedicated `txn` handle while the container
  built its `UserRepository` on the pool-`mysql` binding — the user INSERT
  auto-committed OUTSIDE the transaction its caller believed protected it, so
  any failure after the INSERT (admin promotion, election, lost connection)
  rolled the guard back and left a committed non-admin orphan user behind —
  the exact "half-registered" state the guard election exists to prevent.
  The repository is now constructed on the SAME `txn` handle inside
  `AuthServicesProvider`'s factory. Pinned two ways: container reflection on
  handle identity, and a real-MySQL trigger that fails the first-admin
  promotion — before the cure it left `users` holding the orphan row; after,
  `users` AND `auth_signup_guard` are both empty and the same username
  re-registers cleanly. (`src/Common/Container/Providers/AuthServicesProvider.php`,
  `tests/Integration/Container/RegistrationTransactionWiringTest.php`.)
- **SH-052 (share-cap race).** `LibrarySharingHandler::shareLibrary()` read
  the tuple, counted collaborators, and wrote — all lock-free: two
  concurrent grants could both pass the cap and the uk collision could land
  as a raw 500. The handler now rides the `txn` handle and wraps the grant
  section in BEGIN → `SELECT id FROM servers … FOR UPDATE` (the same anchor
  shape M-HUB-24 gave the claim path; disjoint servers/users anchors cannot
  cycle) → tuple read → count → INSERT/reactivate → COMMIT, every rejection
  rolling back; a racing duplicate key on the INSERT is mapped to the
  existing byte-identical `Share already exists` 409. Response shapes:
  zero new wire codes. (`src/Hub/LibrarySharingHandler.php`,
  `src/Common/Container/Providers/HubServicesProvider.php`,
  `tests/Unit/Hub/LibraryShareGrantTransactionTest.php`.)
- **SH-053 (unbounded credential prunes).** Four stores —
  `oauth_tokens`, `oauth_authorization_codes`, `oauth_consent_requests`,
  `auth_revoked_refresh_tokens` — still deleted with one wide-predicate
  `DELETE`, holding next-key locks across their expiry indexes against every
  concurrent mint on each 60s reaper tick. All four now speak the two-phase
  keyed sweep (`KeySweeper`: non-locking PK batch SELECT, then
  `DELETE … WHERE <pk> IN (…)`), 1000-row batch ceiling per arm, matching
  the relay/MCP siblings; `KeySweeper` gained a constructor-validated PK
  column because the revocation registry is keyed by `jti` (migration 047 has
  no surrogate id). Migration 053 adds the two indexes the new arms need to
  stay tight (`oauth_tokens.revoked_at`,
  `oauth_consent_requests.consumed_at`). Predicates preserved exactly —
  including the §4.14.2 rotation-reuse grace on revoked tokens and the
  OR-not-AND consumed-ticket law. (`src/Common/Database/KeySweeper.php`,
  `src/Auth/RefreshTokenRevocationService.php`, `src/OAuth/*.php`,
  `migrations/053_oauth_prune_sweep_indexes.sql`, `tests/Unit/OAuth/`.)
- **SH-054 (redundant quota index).** `relay_user_quotas` carried a
  single-column `user_id` key alongside PRIMARY KEY
  (`user_id`, `period_start`) — pure leftmost-prefix duplication the 035
  comment rationalised as "not redundant". Every per-flow accounting upsert
  maintained a second full copy for zero read benefit. 035 is immutable
  under the checksum law; migration 054 drops the index under whatever name
  it actually carries (shape probe), no-op once gone.
  (`migrations/054_drop_redundant_relay_user_quota_index.sql`.)
- **SH-059 (dead log seam).** `config/server.php` advertised
  `workerman_log`/`HUB_WORKERMAN_LOG` (with a README row) since long ago
  while `start.php` pinned `Worker::$logFile` to a literal beside it — the
  key had zero consumers and the documented knob moved nothing. The pin now
  honours the config value, the include moved above both pins that read it
  (one include, no re-run of the env closures), and a static source-pin test
  keeps the seam from silently dying again.
  (`start.php`, `config/server.php`,
  `tests/Unit/Bootstrap/WorkermanLogSeamPinTest.php`.)

### Documentation [w10L4 SH-098] — pairing-law nouns made consistent across the docs — 2026-11-07

- The README's own terms law says member-facing copy says *watch party*
  (wire says *group*, internals say *room*); two member-facing rows still
  said "rooms". Brought the feature bullet and the Pages table into the
  declared copy.
- "Federation tunnel" / "Hub-to-hub peer tunnel" / "federation channel" /
  "Verified-channel gate" were four spellings of one thing; the glossary's
  canonical noun is **federation link**. All four unified (two README port
  tables, the websockets.md handshake prose, and the gate heading — the
  heading carries no TOC or anchor references, verified by grep before
  renaming).
- The "claim code is glossed inline wherever it first appears" claim in
  the terms intro was false — its first prose use carries no gloss. The
  sentence now states what is actually true: defined in the glossary,
  format spelled out in the pairing walkthrough.

### Documentation [w10L4 SH-097] — secret-carrier hygiene in the docs and one dead cross-ref — 2026-11-07

- `docs/ui-asset-rebuild.md` troubleshooting fix wrote the fresh JWT secret
  through a command-line argument (`echo "HUB_JWT_SECRET=…" | sudo tee`),
  leaving the expanded secret in a process argv visible to local `ps`.
  Replaced with the repo's own stdin idiom: an unquoted heredoc into
  `sudo tee -a … >/dev/null`, exactly as the production-install env-file
  block in README does it.
- The same doc cross-referenced "README §Installation (manual)" — a
  heading that does not exist. Repointed to §Production install on
  Ubuntu → "4. Environment configuration", where the placeholder-refusal
  semantics actually live.
- README Docker quickstart: added a note at the `docker run` block that
  every credential-carrying `-e VAR=value` (the `HUB_DB_PASSWORD` form it
  shows, and the optional explicit-`HUB_JWT_SECRET` line below it) passes
  the secret via argv — `--env-file` is the argv-free carrier, with the
  honest caveat that docker performs no shell expansion in env-files.

### Documentation [w10L4 SH-095] — README coordinate currency and one missing posture override — 2026-11-07

- The `v1.0.0`-relic warning quoted a fixed commit count ("834 commits
  behind") that rots on every push; the figure is de-numbered to
  "hundreds of commits" with a note that no fixed count is quoted.
- The all-interfaces bind law cited four stale worker lines; re-anchored
  to disk at this tip: `RelayWorker.php:328`, `ClientRelayWorker.php:198`,
  `SyncPlayRelayWorker.php:451`, `FederationWorker.php:318`. The
  `hub_signing_key_path` read cite moved `HubServicesProvider.php:179` →
  `:180`.
- `PHLIX_HUB_ALLOW_DEFAULT_DB_PASSWORD` (`config/database.php` — the
  explicit escape that admits the published `phlix_hub` password literal
  when `HUB_DB_PASSWORD` is unset, instead of the boot refusal) was never
  documented anywhere. One row added to the Configuration reference
  Database table, default "unset — refuse", scoped honestly as a
  development/testing escape.
- Attestation, no change: the two XDEBUG rows already carry the cured
  symbolic shape (`docker/php.ini` §[xdebug] block, zero line-cites) —
  that finding's cure landed earlier and was re-verified on disk.

### Security [w10L4 SH-049] — server pairing codes are sha256 at rest; the enrollment poll consumes single-winner — 2026-11-07

- `server_claims` stored the 8-character pairing code in PLAINTEXT
  (`claim_code`, plus migration 048's generated lookup twin
  `claim_code_norm`) while every other bearer family in this hub — invite
  links, client relay tokens, MCP PATs, OAuth codes — hashes its secret at
  rest. Claim codes were the odd ones out: any row dump carried live
  pairing material for the full 600 s window.
- Migration `052_claim_code_hash`: the table now carries
  `claim_code_hash CHAR(64)` (ascii/ascii_bin — no collation can fold or
  pad-compare two hashes) with a UNIQUE key, and the two plaintext columns
  are gone. The guard follows 048's probe-and-PREPARE idiom across the
  half-states a crash-window replay or hand-patch can leave. Honest
  trade, stated in the header: every outcome except the healthy no-op
  PURGES the table — claims are transient by doctrine, and preserving rows
  would have meant copying plaintext into the hash column mid-window. An
  in-flight pairing on upgrade re-POSTs and gets a fresh code for the same
  keypair (next bullet); at most one console re-read.
- Handler: the INSERT and the FOR UPDATE lookup move to
  `sha256(normalise(code))` — normalise-then-hash keeps the lenient
  display variants ("dr4q 7axb") collapsing onto one row app-side, and the
  single const-access row lock (R19-01) rides the new unique key unchanged.
  The duplicate-retry arm can no longer re-deliver a stored code (it is
  one-way by design), so it ROTATES instead: a fresh code under the same
  claim id, hash rewritten in place, remaining TTL carried forward —
  re-issuing never extends the pairing window. The retry-window scan no
  longer projects any code column at all.
- Same review's info row: `getClaimStatus()` paired-with-SQL-then-DELETE
  let two concurrent polls each mint an enrollment JWT. The DELETE is now
  first and its affected-rows answer is the single-winner arbiter — the
  winner mints after winning, the loser reads the row as gone and reports
  `expired` with no JWT material produced.
- No new wire codes; the API surface keeps the dashed display form in
  request and response verbatim — only the at-rest shape changed. Log and
  audit payloads stay fingerprint-only (R20-04).
- Tests: the claim unit suite rotates to the hash regime (INSERT param
  equality + plaintext-key absence, lookup predicate/params on the hash,
  reuse arm rewritten as rotation, two new poll pins for the
  single-winner law, a window-projection pin); `ClaimServerCapTest`
  matchers and `ServerClaimRegistrationFloorsTest`'s reuse identity
  assertion follow the new shape; `MigrationFileTest` gains the 052 row.
  The 048-era real-MySQL file is superseded by `ClaimCodeHashRealDbTest`
  (schema shape + legacy-column absence, EXPLAIN `const` on
  `uk_server_claims_code_hash`, display-variant collapse rejected 1062 on
  the key's own name, end-to-end mint→lenient-claim pairing, the unchanged
  M-HUB-12 audit floor); `ServerClaimCapLockRealDbTest`'s seed helper
  hashes at rest. Red-first measured before the source change; the real
  venue caught the clause-assembly defect the mocks could not see.

### Fixed [w10L4 SH-048] — the federation HELLO_ACK reaper is released only at ceremony success; heartbeat mirror failures are counted — 2026-11-07

- `handleHelloAck()` cancelled the M-6 ack-timeout as its FIRST statement,
  before any guard. Two early-return gates — hub config unreadable
  (transient DB miss) and an ack with no dialed peer — then left the link
  open, UNverified, heartbeat never armed, and no timeout: exactly the
  permanent zombie the timer exists to reap (TCP up, session absent,
  `isConnected()` still reporting live to admin surfaces). The master's
  stale-handshake closure is heartbeat-triggered, and the zombie never
  sends one, so neither side self-healed.
- Cure: the reaper is cancelled only after the ceremony verifies (next to
  the `channelVerified` stamp). Every refusal path either tears the link
  down through `closeLinkAndReschedule()`/`refuseHelloAck()` (both cancel)
  or now deliberately leaves the one-shot armed, so a half-verified link
  rejoins the reconnect ladder within the timeout. The config-miss gate
  also gained its missing RELAY warning — the eventual close must not look
  unexplained.
- Same review's minor: the 15 s heartbeat tick swallowed every
  `touchHeartbeatByPeerId()` failure behind a bare `// Ignore`, against the
  class law that refusals are counted and logged. The write stays
  fail-soft (a projection, never a transport dependency), but a
  consecutive-failure ledger now warns on the first failure and every 20th
  tick (~5 min), mirroring the reconnect-hold throttle family; one
  successful write clears the ledger.
- Tests: four `FederationPeerManagerTest` cases — config-miss ack keeps the
  armed timer slot intact (red at parent), dial-less ack keeps it too and
  still writes its audited false-row (red at parent), ceremony success
  releases the slot (law pin, green both sides), and the mirror throttle
  emits exactly warn-at-1 / warn-at-20 / warn-again-after-a-successful-
  reset across 22 ticks (red at parent: the silence).


### Fixed [w10L4 SH-047] — the relay proxy refuses admission under a degraded event loop instead of misbehaving on it — 2026-11-07

- Without ext-swoole the hub boots degraded ON PURPOSE (start.php warns and
  continues), but the relay proxy's delivery machinery was written for one
  runtime: it awaits on `Workerman\Coroutine\Channel::pop()` with a timeout,
  and the vendor Channel picks its driver from `Worker::$eventLoopClass` —
  for the degraded `Select`/`Event` loops it silently becomes the
  non-blocking `Memory` driver whose `pop()` answers `false` IMMEDIATELY
  when empty. Every buffered proxy call therefore fabricated a 504
  `gateway.timeout` from a living tunnel (reproduced live in the new test),
  every streaming read answered empty, and the response sink's
  back-pressure park would have read a just-connected browser as gone and
  force-closed it. The class docblocks even promised "NEVER a blocking
  sleep()" while the degraded `Timer::sleep()` default arm is a raw
  `usleep()` that freezes the resident worker mid-throttle.
- Cure at admission: new `Runtime\CoroutineRuntime::isAwaitCapable()` (true
  only for the Swoole/Fiber loop classes or a not-yet-initialised loop;
  Swow is classified incapable because `Timer::sleep()` has no Swow arm),
  and `ServerProxyController::proxy()` refuses BOTH relay arms with a 503
  on the registered `provider_unavailable` code (MaintenanceGate precedent,
  no Retry-After — recovery is an operator install + restart) naming
  ext-swoole in the message, before any byte touches the tunnel. Sink
  docblocks now state the loop requirement honestly and point at the gate.
- Tests: new `CoroutineRuntimeTest` truth table (6 cases, duration cache
  blessed in this commit) + three `ServerProxyControllerTest` cases —
  degraded streaming refuses 503 without forwarding or scheduling a
  producer, degraded buffered refuses too (its false-504 was measured at
  parent), and an await-capable (Fiber) loop still streams and forwards —
  red-first measured at parent (2 failures / 7 errors).

### Test [w10L4 fold] — the log-viewer 500 read-failure arm gains its law pin — 2026-11-07

- The w09L5 batch shipped `tail()`'s Throwable catch (failure reason to the
  hub HTTP log channel, registered-code 500 to the wire) without a test: no
  unit context can drive `readTail()`'s only throw path through the
  filesystem (`is_file()` gates dirs/fifos away before the try, and CI runs
  as root, which bypasses chmod). `LogController` gains an optional
  `$tailReader` constructor seam — default is the real reader, production
  behavior byte-identical; `tailAll()` keeps its direct call on purpose
  (per-file failures there are a skip-and-continue policy, not this arm).
  One new case pins both halves of the law: the injected read failure
  answers the registered 500 envelope while the reason never rides the wire
  and DOES land on the HTTP channel. Mutation-proven: narrowing the catch
  reddens exactly that case.

### Fixed [w09L5] — review wave: restart ack names its cost, rate-limit retry copy made honest, log-viewer refusals join the envelope law, cap copy states its bounds and remedy, TLS log voice unified, docs orthography declared and swept, README Security/Server-Traffic truths, logrotate rationale un-inverted — 2026-11-07

- The admin restart ack (`POST /api/v1/admin/restart`) now names what the
  click just cost: "Restart signal sent." became "Restart signal sent —
  workers are cycling; active relay tunnels will drop and servers reconnect on
  their own." (review hub__webux). No reconnect timing is promised — that is
  the servers' own backoff ladder. The wire pin rotated in the same commit.
- The 429 auth retry sentence is now produced by one formatter
  (`RateLimitException::retryAfterMessage()`, review hub__copywriter): the
  floored `Retry-After` value could render "try again in 0 seconds" or
  "1 seconds". Three honest arms — a rolled window says you may try again
  now, one second reads as one second — and the header and the sentence are
  composed from the same number, so the pair can still never drift (the
  controller-boundary pins re-express that agreement through the formatter).
- The log viewer's four refusal frames (its `tail` answer, reached as both
  `GET /api/v1/me/logs/tail` and the mirrored `/api/v1/admin/logs/tail`) gained
  the keys their sibling endpoints already dual-place (review hub__copywriter):
  each keeps its legacy `error` prose and adds a REGISTERED `code`
  (`invalid_request`, `storage_unavailable`, `not_found`, `hub.internal_error`)
  plus an actionable `message` — the file-not-found answer now points at
  `GET /api/v1/me/logs` to list what exists. Zero new wire codes. The 500 read
  failure also stopped vanishing unlogged: the reason rides the HTTP log
  channel (estate logger, the SharedUiController idiom), never the wire.
- Two refusal texts state the remedy their own code knows (review
  hub__copywriter): the `hostnameCandidates` pairing-bounds refusal quotes its
  numbers (max 16 candidates, 253 bytes each) — and the numbers are the
  handler's own constants (turned public for exactly this), so validator and
  copy cannot drift. The pending-requests cap says how a slot frees: an admin
  approval or rejection (there is no expiry leg), period-free per the family's
  M58 copy law.
- House voice for operator log copy (review hub__copywriter): the relay and
  federation plaintext-refusal strings end "…return to warn-only behaviour."
  like the -ise register the rest of src speaks; the TLS-posture needle lists
  rotated in the same commit. The docblock at `RelayWorker.php` quoting the
  server sibling's `config/relay.php` keeps its quotation verbatim — a quote
  is not a spelling defect.
- Docs orthography, declared and swept (review hub__writer): the README's
  terms list gained an **orthography** entry declaring American spelling
  canonical for README and `docs/`, and the 17 outlier word-sites that
  contradicted it were swept (`behaviour`, `synchronised`, `initialised`,
  `serialis*`, `fulfil*`, `unrecognised`). `src/` docblocks stay as the
  review's own follow-up batch — this is a docs-only change.
- README Security truth (review hub__pm): the feature tour promised "own
  password/sessions" and "session hygiene", but the shipped Security page is a
  password change and a not-offered passkeys note — no session list, no
  revoke, no `/me/sessions` surface exists. The README now says what the page
  says: session revocation is not offered; sign-in tokens expire on their own.
- README Server Traffic truth (review hub__pm): the shipped admin page at
  `/app/admin/metrics` was invisible to the README. It now appears in the
  Features enumeration, the page-by-page admin tour (with its opt-in,
  restart-gated data rule), the Admin API table (the four
  `/api/v1/admin/metrics/*` routes), and the *Metrics* config section names it
  as what those knobs feed.
- `scripts/install.sh`'s logrotate rationale was inverted (w08L6 deep-dive):
  the man page says `size` is mutually exclusive with the time interval — it
  does NOT rotate "only on the interval"; `maxsize` is what considers both
  size and age. The comment now states that truth; the shipped policy
  (`weekly` + `maxsize 64M`) already matched it — no directive moved, and
  `WorkermanLogRotationPinTest` guards the directives through this rewrite.

### Fixed [w08L6] — review wave: graceful-stop budget pinned under the unit's, workerman.log rotation drop-in, tunnel JWT wiring guard, entry-asset URL composition, literal-safe bootstrap injection, source-map deny prose, README grant-list truth pass — 2026-11-06

- `start.php` now pins `Worker::$stopTimeout = 20`. Workerman SIGKILLs each
  worker two seconds (vendor default) after a stop/reload signal — while the
  shipped systemd unit grants `TimeoutStopSec=30` — so every `systemctl stop`
  cut relay tunnels and in-flight proxy streams 28 seconds early. The pin
  keeps the daemon's own escalation strictly under the unit's budget; the
  pairing is now enforced by `StopTimeoutBudgetTest` (either side moving
  alone reddens there). No unit-file change: this reclaims budget the
  service already had.
- `scripts/install.sh` ships a logrotate drop-in
  (`/etc/logrotate.d/phlix-hub-workerman`) for Workerman's own log — the one
  of the hub's six log files with no self-rotation (the five Monolog channels
  rotate internally). Written on fresh install, rewritten on `--update`,
  removed on uninstall alongside the sysctl/PAM drop-ins the installer
  already owns; `copytruncate` (the daemon inherits the open fd, rename-based
  rotation would freeze the live log) and `maxsize` bounding are pinned by
  `WorkermanLogRotationPinTest` against future rewrites of the script.
- New wiring guard `TunnelManagerJwtWiringTest`: the container-built
  `TunnelManager` must carry a REAL `EnrollmentJwtService` (typed DI boundary
  — null is rejected there, not injected), and `acceptServer()` must thread
  that same instance into every `Tunnel`. The tunnel HELLO validator treats a
  null service as test-only "skip validation", so a silent wiring drop would
  have fail-opened enrollment auth on :8802 with zero test signal; this
  closes that.
- `ViteAssets::getEntryJsPath()` was renamed `getEntryJsUrl()` and now
  composes the vite base: manifest `file` values are base-relative
  (`assets/index-X.js`) under base `/assets/app/`, so the old `'/' . file`
  string was neither a path under `public/` nor a fetchable URL — it 404'd in
  every direction (its sole caller discarded it as a manifest-existence
  probe, which is the only reason nothing felt it). `ViteAssetsEntryUrlTest`
  pins the composition against the committed bundle: the returned URL maps
  1:1 onto an existing file.
- The SPA shell's `window.__PHLIX__` bootstrap injection moved to a
  `preg_replace_callback` seam (`injectBootstrapBlock`): in the old
  `preg_replace` replacement string, `$N` sequences are back-references —
  measured, a literal `$1` inside the injected block vanished even with no
  matching group. Today's config grammars are `$`-free, so this closes the
  trap for every future field rather than papering a live bug. The fail-loud
  HUB-m18 posture (exactly one `<head>` anchor or 503) is preserved and now
  pin-tested directly, dollars included.
- Source-map posture documented truthfully: the `DENIED_STATIC_EXTENSIONS`
  docblock no longer carries a per-release file count (the `map` deny is
  count-independent; the committed-build prose now says so and
  `web-ui/vite.config.ts` gained the matching law comment at `sourcemap:
  true` — maps stay on-disk for operator symbolication, the static leg keeps
  404ing them to browsers).
- README grant truth pass (both copies): the quick-start one-liner and the
  production GRANT block dropped `DROP` from their privilege lists, matching
  what `scripts/install.sh` actually grants, and the note claiming migration
  049 needs `DROP` was rewritten to the executed evidence — on MySQL 8.0.46
  a user holding exactly the documented grants (no `DROP`) applied the full
  37-migration fresh-install chain including 049's composite
  `ALTER TABLE … DROP INDEX` path: index drops ride the `ALTER` privilege.

### Fixed [w07L8] — review wave: batched federation session reaper, liveness parity on the pool's blocking borrow, signing-key overlap doc truth, `DROP` in the canonical GRANT, `HUB_PORT`-aware image healthcheck, metrics config single-sourced — 2026-11-06

- `FederationSessionManager::reapDeadSessions()` now ends each dead session with
  ONE batched `UPDATE … WHERE id IN (:sid0, …)` per table per chunk (bounded at
  500 ids, named binds only) instead of two single-row statements PER session,
  and de-duplicates peer ids so N dead sessions of one peer rewrite that peer
  exactly once. A mass eviction (link flap / peer restart storm) no longer
  serialises thousands of round-trips through one blocking reaper tick.
  Statement-shape and bind-map pins replace the old per-row call-count pin
  (5 → 3 queries for two dead sessions) in the same commit, measured from the
  rotation; the returned count and the audit log keep counting every reaped row.
- `PooledMySQLConnection::acquire()`'s blocking exhaustion borrow (the
  `idle->pop(10.0)` arm) now runs the SAME `SELECT 1` liveness probe as the
  non-blocking arm before leasing: a connection that died while the waiter was
  parked (DB idle-timeout/failover mid-wait) is closed, its slot released, and
  the waiter retried onto a fresh connection instead of receiving a corpse and
  eating "server has gone away" on its first real query. New coroutine-harness
  scenario proves the retire-and-retry (dead hand-off → replacement connection,
  FD closed); the live-hand-off scenario now additionally pins that the blocking
  arm probes at all (red on the parent shape, both measured).
- `Ed25519KeyManager` docblocks corrected to the shipped law: a rotated-out key
  validates enrollment JWTs for the 24-hour OVERLAP window — NOT until the
  token's own (default 7-day) expiry. The class header and `rotate()` now state
  the operator consequence: rotating the signing key requires every paired
  server to re-mint its enrollment JWT within 24 h (the heartbeat re-enrollment
  path does this). Behavior was always the overlap law
  (`EnrollmentJwtService::validateEnrollmentJwt()` and its tests); only the
  prose disagreed.
- README: the canonical `GRANT` (production install) and the quickstart one-liner
  gain `DROP`. Migration `049_invite_token_hash_unique.sql` normalizes a legacy
  index by issuing `ALTER TABLE … DROP INDEX` on its rebuild paths — a privilege
  MySQL gates on `DROP` — which the documented grant set did not include. A note
  records that the grant is consumed only by that migration path.
- Dockerfile: the image `HEALTHCHECK` now probes
  `http://127.0.0.1:${HUB_PORT:-8800}/health` instead of hardcoded `8800`, so a
  hub moved off 8800 via `HUB_PORT` keeps a real health signal rather than
  curling a dead port forever (the `:-8800` default mirrors the daemon's own
  default). `DockerImageContractTest` pin rotated in the same commit to demand
  the HUB_PORT form; start-period and EXPOSE pins untouched and holding.
- `config/server.php`: the inline `metrics` block — a hand-copied twin of
  `config/metrics.php` (same seven env knobs, same explicit-branch boolean law)
  — is replaced by `'metrics' => require __DIR__ . '/metrics.php'`, making that
  file's own header ("threaded via config/server.php") literally true and ending
  the two-copies-of-one-law drift hazard. Env semantics identical; no test
  required the former duplication.

### Chore [player-fps-1106] — re-vendor `@phlix/ui` #v0.99.22 + `/app` SPA regen — 2026-11-06

- Tag-form re-pin of the served SPA's vendored library to v0.99.22 (tag object
  `abc9566c`, peel `a4ede939` == ui master tip, ls-remote-verified): the player page no
  longer re-rasterises live CSS blurs on every video repaint (poster backdrop and ambient
  glow pre-rendered to bitmaps; hidden chrome drops `backdrop-filter`) — field-measured on
  Firefox ~6–9 presented fps → ~24. `web-ui/package.json` + lock surgical 4+/4- (npm 11
  `--package-lock-only`, `NPM_CONFIG_USERCONFIG=/dev/null`); declared edges hold
  (contracts `#v0.5.6`, syncplay `#v0.1.7`). Fresh `npm ci`: `phlix-ui.js` `a3a8aa84`.
- `/app` rebuilt: deterministic ×2 (`diff -r` clean), 198 files, aggregate md5 recipe
  `854531263d9a52bdfa2de37736ef8a3a`; stamp `0.99.22` on `index-CEVDkTRo.js`, zero
  `0.99.21` residue; carrier `PlayerPage-BbWPOZn8-0LrJ6Rbn.js` carries `is-preblurred`.
- Four pin-era docblocks rotated v0.99.21 → v0.99.22 (`HubPageHint.vue`, `i18n/index.ts`,
  `shareLiveness.ts`, `watchPartyWire.ts`); their claims hold at the new pin — v0.99.22
  touched only player internals (no barrel, locale or wire-law change).
- Gates: web-ui `node --test` 152/152; PHP ApplicationStaticAssetCache 17/49,
  SpaBrowserFloor 3/9, SharedUiControllerCsp 43/345, S280ContractsRouteManifestParity 5/16,
  RuntimeNpmGuidanceStrings 10/106, ServerProxyController 1194/5133, UiPinSkewCiWiring
  12/48, SpaBundleCiWiring 7/30, SnapshotCurrencyCiWiring 13/46, UiPinSkewReporter 14/100.
  PHP src untouched.

### Chore [theme-1106] — re-vendor `@phlix/ui` #v0.99.21 + `/app` SPA regen — 2026-11-06

- Tag-form re-pin of the served SPA's vendored library, hub leg of the theme
  persistence cascade (v0.99.21 is the ui cut `01acaa1264736fa9c744fc902044c9ad511b93ba`
  atop v0.99.20: the web-portal theme picker gains SERVER-SIDE persistence —
  GET/PUT `/api/v1/users/me/settings` with once-per-login adoption, a debounced
  queue-PUT and an echo guard (phlix-ui `16431658`), plus picker disclosures,
  catalogue force-refresh at mount and per-user Plugins-page copy). GATE ground
  truth: annotated tag `v0.99.21` (tag object `bf70c58f1f1dc0fbb549cd6f69a3c807875b9a03`,
  peel `01acaa12…`), ls-remote-verified from this lane; codeload tarball HTTP
  200 (26,780,271 bytes); bundles `phlix-ui.js` md5 `7e4c16b5b1bd3c2630e8c1435875f992`,
  `player.js` md5 `fcb3596cf78dc7ecf67228b18b31152e`, PlayerPage carrier
  `BTz2s3yI.js` md5 `5b5ac8271efe2ab3ce8c808bc29ea326`, dist aggregate (house
  recipe `find dist -type f | sort | xargs md5sum | md5sum` from the package
  root) `34c01469d35a5de87eb55ba487ae5368`, 888 dist files (886 + the two new
  declaration files) — all five figures EXECUTED on both the codeload tarball
  tree and the installed `node_modules` tree, not copied from the release
  register. HUB DEGRADATION LAW (honest): the hub serves NO route on either
  verb of `/api/v1/users/me/settings` (ServerProxyController exclusion — route
  absence proven by the ui lane's contract read), so on this host the new
  sync store's single catch makes every settings call a silent no-op: the
  theme choice stays localStorage-only here, zero console errors, zero UI
  regression. No hub routes were added — the hub-themes advisory stays
  owner-gated.
- `web-ui`: tarball pin `v0.99.20 -> v0.99.21`; lock surgical **4+/4−** (`npm
  install --package-lock-only` under npm 11 + `NPM_CONFIG_USERCONFIG=/dev/null`
  rotated exactly the root echo and the ui node's version/resolved/integrity).
  Nested contracts/syncplay legs: MEASURED honest-zero — v0.99.21 declares the
  same `#v0.5.6` / `#v0.1.7` upstream deps as v0.99.20 (tag payload checked),
  so no node rotation was owed. Idempotency proven: re-running
  `--package-lock-only` left the lock sha256 unchanged (`98efeb0c…`). Installed
  bytes verified against source-of-truth: `diff -r` of `node_modules/@phlix/ui`
  vs the codeload v0.99.21 tag tree is byte-identical apart from npm's own
  metadata swap (`- .gitignore` / `+ .npmignore`; dist subtree `diff -r` exit
  0), and all register md5s above hold on the installed dist.
- `public/assets/app` rebuilt: **198 files**, aggregate md5
  `b4de57ee023fda5e29c22cae8fe390b8` (`find public/assets/app -type f | sort |
  xargs md5sum | md5sum` after `cd web-ui && npm run build`); deterministic
  across 2 consecutive clean-slate builds, the second preceded by a fresh
  `npm ci` — the exact posture the S253 `spa-bundle` CI gate reproduces. The
  four era-docblock rotations below were applied BEFORE both builds, so the
  committed bundle reproduces its own source state. The `0.99.21` version
  stamp rides `index-Cf7UEmlf.js`; zero stale `0.99.20` stamp sites remain and
  the dead `.20`-era ui carrier (`BUnWXFam`) is absent. File-set delta sanity:
  125 deletions ↔ 125 additions with hash-stripped label multisets EQUAL
  (computed proof) — unlike the .20 wave's carrier-rename-only delta, here the
  WHOLE lazy-route graph rehashed (both vite hash slots on ~every chunk)
  because .21's theme-sync store now rides in the shared import closure;
  visible renames `PlayerPage-BUnWXFam-CW1Git5c.js ->
  PlayerPage-BTz2s3yI-Wd9lEZbf.js`, `index-nLfwwGHV.js -> index-Cf7UEmlf.js`,
  `index-C7vHkC-H.css -> index-RQ9MNlCN.css`; `.vite/manifest.json` +
  `index.html` modified in place. LAW pins grepped on the new bundle set:
  `users/me/settings` and `/api/v1/themes` both hit `assets/index-Cf7UEmlf.js`
  (+ `.map`) — the .21 persistence feature rides hub's served bundle — and the
  `PlayerPage-BTz2s3yI` carrier appears 5× in the manifest.
- Era-prose: the four pin-era docblocks (`HubPageHint.vue`, `i18n/index.ts`,
  `shareLiveness.ts`, `watchPartyWire.ts`) rotated `v0.99.20 -> v0.99.21` per
  the a73e43b3/31dd1298/2f89e812 cascade precedent, each claim RE-VERIFIED at
  the new pin (the `safeHref` cite still lands on `dist/index.d.ts:218`; the
  relay dial exports still on `dist/index.d.ts:16`; `PageHint` remains
  runtime-barrel-only — 0 hits in `dist/index.d.ts`, 2 in `dist/phlix-ui.js`,
  declaration only at `dist/components/ui/PageHint.vue.d.ts`; the locale
  catalog remains entry-exported at `dist/index.d.ts:255`/`:256`). Test
  rotations: MEASURED ZERO — the `web-ui` node suite reads 152/152 green at the
  new pin (the `ui-pin-currency.test.ts` tripwire follows the pin by design),
  and targeted `--filter
  'Spa|SharedUiController|StaticAsset|UiPinSkew|ViteAssets|RuntimeNpmGuidance'`
  was OK 230 tests / 1325 assertions / 0 failures / 0 errors (identical to the
  .20-era figures; zero new test files, so no durations.json bless owed).
  PHP src untouched (zero changes). `composer validate --strict` OK;
  `scripts/security-audit-check.php` PASS (97 locked packages, 0 advisories);
  the S440 guard surfaces are zero-diff in this commit.
- S181 note (HONEST, superseding the dispatch premise): while this lane ran,
  the ui lane shipped `849e9100 perf(player)` and cut **v0.99.22** (tag object
  `abc9566c…`, peel `a4ede939…` == live master) — so the live newest tag is
  now .22 and the "UI Pin Skew" job, which grades every consumer row against
  the LIVE ladder, is expected to report RED on this push with hub 1 behind —
  NOT because this diff lagged its dispatch (v0.99.21 was the attested newest
  tag when the wave was cut and the pin bump verified), but because
  the estate-wide target just moved. The local sweep at this tree enumerates:
  hub/server rows at `v0.99.21` (1 behind), windows/tizen rows at `v0.99.20`
  (2 behind) — declared cascade lag under the bd47bc5a/a73e43b3/31dd1298/
  2f89e812-era "S181-external sole-red" precedent, greens when a follow-up
  estate wave re-pins all four consumers to the final ladder top. Deploy note:
  this is repo-only; the live hub.phlix host still serves the earlier-era
  bundle — host deploy is the owner's separate call.

### Chore [playback-1106] — re-vendor `@phlix/ui` #v0.99.20 + `/app` SPA regen — 2026-11-06

- Tag-form re-pin of the served SPA's vendored library, hub leg of the
  playback URL-contract cascade (v0.99.20 is the single-commit cure atop the
  v0.99.19 cut: pinned-quality loads consume the server-minted signed
  per-rung mini-master URLs — `playlist_url`/`url` on each variant,
  phlix-server `f4f01949` — VERBATIM, and client-side string surgery never
  touches a signed URL again; the 2026-11-06 hub.phlix "can't play" incident
  class where `_master.m3u8` was appended inside the `sig=` query value is
  structurally dead, with PATH-scoped derivation kept for un-advertised
  rungs). GATE ground truth: ui master
  `e48d8d029cbf81b2e92c93e0a6914765330718b1` = annotated tag `v0.99.20`
  (tag object `bab302e2ef9d124a3f27c54caf6e582e98a6b270`, peel == master),
  ls-remote-verified at dispatch; codeload tarball HTTP 200; bundles
  `phlix-ui.js` md5 `818e5829e510ade58b140ad451b7b10e`, `player.js` md5
  `ca81bb6e71763f6cd80a2494ef40519f`, PlayerPage carriers `BUnWXFam.js` md5
  `675faa2a6427c3fd7413fa2aebbec15e` + `DFDk18x-.cjs` md5
  `46bc42c2f3d0b43281e4968c5e06155c`, dist aggregate (house recipe)
  `f71778fc9314dfecc7bdfb8ed1d1fd9a`, 886 dist files. The sibling release
  register was not yet on disk at this lane's check; all five figures above
  were computed directly from the codeload v0.99.20 tarball — the hard
  supply-chain ground truth.
- `web-ui`: tarball pin `v0.99.19 -> v0.99.20`; lock surgical **4+/4−** (`npm
  install --package-lock-only` under npm 11 + `NPM_CONFIG_USERCONFIG=/dev/null`
  rotated exactly the root echo and the ui node's version/resolved/integrity).
  Nested contracts/syncplay legs: MEASURED honest-zero — v0.99.20 declares the
  same `#v0.5.6` / `#v0.1.7` upstream deps as v0.99.19 (tag payload checked),
  so no node rotation was owed. Idempotency proven: re-running
  `--package-lock-only` left the lock sha256 unchanged (`4007a21d…`). Installed
  bytes verified against source-of-truth: `diff -r` of `node_modules/@phlix/ui`
  vs the codeload v0.99.20 tag tree is byte-identical apart from npm's own
  metadata swap (`- .gitignore` / `+ .npmignore`; dist subtree `diff -r` exit
  0, 886 files), and all five register md5s above hold on the installed dist.
- `public/assets/app` rebuilt: **198 files**, aggregate md5
  `dfb9da93d8165c5a37d923099baeeef9` (same
  `find public/assets/app -type f | sort | xargs md5sum | md5sum` recipe after
  `cd web-ui && npm run build`); deterministic across 2 consecutive clean-slate
  builds, the second preceded by a fresh `npm ci` — the exact posture the S253
  `spa-bundle` CI gate reproduces. The four era-docblock rotations below were
  applied BEFORE both builds, so the committed bundle reproduces its own source
  state. The `0.99.20` version stamp rides `index-nLfwwGHV.js`; zero stale
  `0.99.17`/`0.99.18`/`0.99.19` stamp sites remain and the dead `.19`-era ui
  carriers (`kwMAZlDu`/`DAswZ8i8`) are absent. File-set delta sanity: 103
  deletions ↔ 103 additions with hash-stripped logical sets equal except the
  ui carrier rename `PlayerPage-kwMAZlDu-*` → `PlayerPage-BUnWXFam-*`
  (101 pure content-hash rotations + the 2-file carrier rename) — the new pin
  flowing into hub chunk names; `.vite/manifest.json` + `index.html` modified
  in place. LAW pins grepped on the new bundle set: `playlist_url`,
  `_master.m3u8` and `rung mini-master unavailable` all hit
  `assets/PlayerPage-BUnWXFam-CW1Git5c.js` (+ `.map`) — the .20 URL-contract
  cure rides hub's served bundle.
- Era-prose: the four pin-era docblocks (`HubPageHint.vue`, `i18n/index.ts`,
  `shareLiveness.ts`, `watchPartyWire.ts`) rotated `v0.99.19 -> v0.99.20` per
  the bd47bc5a/ee481593/c511395d/a73e43b3/31dd1298 cascade precedent, each
  claim RE-VERIFIED at the new pin (the `safeHref` cite still lands on
  `dist/index.d.ts:218`; the relay dial exports still on `dist/index.d.ts:16`;
  `PageHint` remains runtime-barrel-only — 0 hits in `dist/index.d.ts`, 2 in
  `dist/phlix-ui.js`; the locale catalog remains entry-exported at
  `dist/index.d.ts:255`/`:256`). Test rotations: MEASURED ZERO — the `web-ui`
  node suite reads 152/152 green at the new pin (the `ui-pin-currency.test.ts`
  tripwire follows the pin by design), and targeted
  `--filter 'Spa|SharedUiController|StaticAsset|UiPinSkew|ViteAssets|RuntimeNpmGuidance'`
  was OK 230 tests / 1325 assertions / 0 failures / 0 errors (zero new test
  files, so no durations.json bless owed). PHP src untouched (zero changes).
- S181 note: the local `scripts/report-ui-pin-skew.php` sweep re-derived at
  this tree reads the HUB row OK at `v0.99.20` (14 rows enumerated); the
  server/windows/tizen rows are STALE at `v0.99.19` — 1 behind — declared
  cascade lag, not this diff (the server re-vendor is the concurrent sibling
  leg; windows/tizen follow). The skew job on this push therefore reports those
  external rows red ON PURPOSE — the bd47bc5a/a73e43b3/31dd1298-era "sole-red
  S181-external" precedent, which greens when the sibling pins land.

### Chore [playback-1106] — re-vendor `@phlix/ui` #v0.99.19 + `/app` SPA regen — 2026-11-06

- Tag-form re-pin of the served SPA's vendored library, hub leg of the
  playback-fix v0.99.19 cascade (the release carries the mini-master rung
  audio law — bare-rung pinned loads point at the per-rung `*_master.m3u8`
  indexes so multi-audio sources stop rendering silent — plus the `.19`
  me-safety leg: `probeRungPlaylist` 404→legacy fallback once per pick, the
  synthesized `Original` audio entry for muxed-HLS feeds, and the stale
  audio-menu cure; hub skips the no-consumer v0.99.18 intermediate and takes
  the final shape in one served bundle). GATE ground truth: ui master
  `a6c9d466a9a8d99076128c0c9928d99de0cc14b7` = annotated tag `v0.99.19`
  (tag object `f9b89669d6d9e567373bd21f4ea7601dad4f497e`, peel == master),
  ls-remote-verified at dispatch; bundles `phlix-ui.js` md5
  `feadba0155082abfd8178f0a19ebaf4d`, `player.js` md5
  `9af331187aff3c7a7a555c7216e7ff07`, PlayerPage carriers `kwMAZlDu.js` md5
  `2aba040e291a38be42da1a7e7d99f4b6` + `DAswZ8i8.cjs` md5
  `14a50c008b001f47f6b697d047513f27`, dist aggregate (house recipe)
  `7edf06dc3d4da48be3d447d2bd7392d8`, 886 dist files — all equal to the ui
  release register.
- `web-ui`: tarball pin `v0.99.17 -> v0.99.19`; lock surgical **4+/4−** (`npm
  install --package-lock-only` under npm 11 + `NPM_CONFIG_USERCONFIG=/dev/null`
  rotated exactly the root echo and the ui node's version/resolved/integrity).
  Nested contracts/syncplay legs: MEASURED honest-zero — v0.99.19 declares the
  same `#v0.5.6` / `#v0.1.7` upstream deps as v0.99.17 (tag payload checked),
  so no node rotation was owed. Idempotency proven: re-running
  `--package-lock-only` left the lock sha256 unchanged (`61811a9b…`). Installed
  bytes verified against source-of-truth: `diff -r` of `node_modules/@phlix/ui`
  vs the codeload v0.99.19 tag tree is byte-identical apart from npm's own
  metadata swap (`- .gitignore` / `+ .npmignore`; dist subtree `diff -r` exit
  0, 886 files), and all five register md5s above hold on the installed dist.
- `public/assets/app` rebuilt: **198 files**, aggregate md5
  `ae35cf446d19333f4aebe3296cc5cdd6` (same
  `find public/assets/app -type f | sort | xargs md5sum | md5sum` recipe after
  `cd web-ui && npm run build`); deterministic across 2 consecutive clean-slate
  builds, the second preceded by a fresh `npm ci` — the exact posture the S253
  `spa-bundle` CI gate reproduces. The four era-docblock rotations below were
  applied BEFORE both builds, so the committed bundle reproduces its own source
  state. The `0.99.19` version stamp rides `index-B5ape8FZ.js`; zero stale
  `0.99.17`/`0.99.18` stamp sites remain, the dead `.18`-era ui carriers
  (`B9VdsRF6`/`CUXjKXBl`) are absent, and no `.17`-era `PlayerPage-DWjFG2nP`
  references survive. File-set delta sanity: 125 deletions ↔ 125 additions with
  EQUAL logical name sets — every moved file is a content-hash rotation only
  (the ui carrier rename `PlayerPage-DWjFG2nP-*` → `PlayerPage-kwMAZlDu-CkpiI_95.js`
  is the new pin flowing into hub chunks); `.vite/manifest.json` + `index.html`
  modified in place. LAW pins grepped on the new bundle set: `_master.m3u8` and
  `rung mini-master unavailable` both hit `assets/PlayerPage-kwMAZlDu-CkpiI_95.js`
  (+ `.map`) — the .19 player cure rides hub's served bundle.
- Era-prose: the four pin-era docblocks (`HubPageHint.vue`, `i18n/index.ts`,
  `shareLiveness.ts`, `watchPartyWire.ts`) rotated `v0.99.17 -> v0.99.19` per
  the bd47bc5a/ee481593/c511395d/a73e43b3 cascade precedent, each claim
  RE-VERIFIED at the new pin (the `safeHref` cite still lands on
  `dist/index.d.ts:218`; the relay dial exports still on `dist/index.d.ts:16`;
  `PageHint` remains runtime-barrel-only — 0 hits in `dist/index.d.ts`, 2 in
  `dist/phlix-ui.js`; the locale catalog remains entry-exported at
  `dist/index.d.ts:255`/`:256`). Test rotations: MEASURED ZERO — the `web-ui`
  node suite reads 152/152 green at the new pin (the `ui-pin-currency.test.ts`
  tripwire follows the pin by design), and targeted
  `--filter 'Spa|SharedUiController|StaticAsset|UiPinSkew|ViteAssets|RuntimeNpmGuidance'`
  was OK 230 tests / 1325 assertions / 0 failures / 0 errors (zero new test
  files, so no durations.json bless owed). PHP src untouched (zero changes).
- S181 note: the local `scripts/report-ui-pin-skew.php` sweep re-derived at
  this tree reads the HUB row OK at `v0.99.19` (14 rows enumerated); the
  server/windows/tizen rows are STALE at `v0.99.17` — 2 behind — declared
  cascade lag, not this diff (the server re-vendor is the concurrent sibling
  leg; windows/tizen follow). The skew job on this push therefore reports those
  external rows red ON PURPOSE — the bd47bc5a/a73e43b3-era "sole-red
  S181-external" precedent, which greens when the sibling pins land.

### Chore [playback-1106] — re-vendor `@phlix/ui` #v0.99.17 + `/app` SPA regen — 2026-11-06

- Tag-form re-pin of the served SPA's vendored library, hub leg of the
  playback-fix v0.99.17 cascade (the fix cures the hosted-web player: an
  autoplay-forced mute leaked into every later media item of a session;
  server's web-ui lands the same bump in its own queued lane). GATE ground
  truth: ui master `b958fb574744bb490ff573d70f7fbe134bdf721f` = annotated tag
  `v0.99.17` (tag object `4515df9c1d84f5e276032c4e219054913212aaab`,
  peel == master), ls-remote-verified at dispatch; the release carries the ONE
  player fix (`autoplayMuted` law in `src/stores/usePlayerStore.ts`, shipped in
  the shared chunk `usePlayerStore-BpohCwDP.js` + `.cjs` twin) plus its release
  fold; bundles `phlix-ui.js` md5 `e00ff69ccfb857c9ec011ded49fbe042`,
  `player.js` md5 `903b503cfeee4e22420d653a0dae590a`, 886 dist files — all
  equal to the ui release register.
- `web-ui`: tarball pin `v0.99.16 -> v0.99.17`; lock surgical **4+/4−** (`npm
  install --package-lock-only` under npm 11 + `NPM_CONFIG_USERCONFIG=/dev/null`
  rotated exactly the root echo and the ui node's version/resolved/integrity).
  Nested contracts/syncplay legs: MEASURED honest-zero — v0.99.17 declares the
  same `#v0.5.6` / `#v0.1.7` upstream deps as v0.99.16 (tag payload checked),
  so no node rotation was owed. Idempotency proven: re-running
  `--package-lock-only` left the lock sha256 unchanged (`2ef1a541…`). Installed
  bytes verified against source-of-truth: `diff -r` of `node_modules/@phlix/ui`
  vs the codeload v0.99.17 tag tree is byte-identical apart from npm's own
  metadata swap (`- .gitignore` / `+ .npmignore`; dist subtree `diff -r` exit
  0, 886 files), and the two register bundle md5s above hold on the installed
  dist.
- `public/assets/app` rebuilt: **198 files**, aggregate md5
  `6a9277fce91f4ae1241c6ff527ad600c`
  (`find public/assets/app -type f | sort | xargs md5sum | md5sum` after
  `cd web-ui && npm run build`); deterministic across 2 consecutive clean-slate
  builds (directory purged before each). The four era-docblock rotations below
  were applied BEFORE both builds, so the committed bundle reproduces its own
  source state directly (no pre-rotation intermediate, unlike the v0.99.16
  sequence). The `0.99.17` version stamp rides `index-DDfBuSqH.js`; zero stale
  `0.99.16` stamp sites remain in the bundle; the autoplay-mute fix rides
  `assets/usePlayerStore-BpohCwDP-NzbVD84q.js`.
- Era-prose: the four pin-era docblocks (`HubPageHint.vue`, `i18n/index.ts`,
  `shareLiveness.ts`, `watchPartyWire.ts`) rotated `v0.99.16 -> v0.99.17` per
  the bd47bc5a/ee481593/c511395d cascade precedent, each claim RE-VERIFIED at
  the new pin (the `safeHref` cite still lands on `dist/index.d.ts:218`; the
  relay dial exports still on `dist/index.d.ts:16`; `PageHint` remains
  runtime-barrel-only; the locale catalog remains entry-exported). Test
  rotations: MEASURED ZERO — the `web-ui` node suite reads 152/152 green before
  and after (the `ui-pin-currency.test.ts` tripwire follows the pin by design),
  and targeted `--filter 'Spa|SharedUiController|StaticAsset|UiPinSkew|ViteAssets|RuntimeNpmGuidance'`
  was OK 230 tests / 1325 assertions / 0 failures / 0 errors at parent and at
  tip (zero new test files, so no durations.json bless owed). PHP src
  untouched (zero changes).
- S181 note: local re-derived sweep at this tree reads the HUB row OK at
  `v0.99.17` (14 rows enumerated); the server/windows/tizen rows are STALE at
  `v0.99.16` — declared cascade lag, not this diff (the server web-ui re-pin is
  queued; windows/tizen have no v0.99.17 consumer in-flight). The skew job on
  this push therefore reports those external rows red ON PURPOSE — the
  bd47bc5a-era "sole-red S181-external" precedent, which greens when the sibling
  pins land.

### Fixed [hub-updates-fastly-fallback] — the core update check falls back
to `api.github.com` when the Fastly-hosted `raw.githubusercontent.com`
marker leg fails (operator read-timeout self-heal) — 2026-11-05

- Symptom: the admin banner "Update check is not working — read
  185.199.111.133:443 timeout after 10 seconds". `raw.githubusercontent.com`
  is served from GitHub's Fastly anycast POPs; on the operator host a read
  against one POP completes the TCP connection but returns no bytes within
  the socket timeout. Workerman's `AsyncTcpConnection`/`ConnectionPool` dials
  ONLY the first `getaddrinfo` answer, so a single dead POP poisons every
  fetch regardless of the other three addresses — the marker leg is
  unrecoverable from that host by retry alone. (Error provenance:
  `vendor/workerman/http-client/src/ConnectionPool.php`
  `read <addr> timeout after <n> seconds`, surfaced as
  `CoreUpdateStatus.lastError` by `AdminUpdatesController`.)
- Fix, inside `AsyncVersionMarkerFetcher` so the
  `VersionMarkerFetcherInterface` and config surface are unchanged: a
  transport error whose URL matches the raw-github shape re-issues ONCE
  against `https://api.github.com/repos/{owner}/{repo}/contents/{path}?ref={ref}`
  with `Accept: application/vnd.github.raw`. That host lives on GitHub's own
  `140.82.x` infrastructure — NOT Fastly — and the raw-accept response is the
  bare file bytes, so `MAX_BODY_BYTES` and the downstream `MARKER_PATTERN`
  are unaffected. One fallback leg, no ladder; it runs through the SAME
  single-shot `$complete` latch, so a caller still gets exactly one
  completion. A fallback failure combines both messages
  (`<primary> (fallback: <secondary>)`); non-github URLs (an operator mirror
  via `HUB_UPDATES_MARKER_URL`) get no second request, and a successful
  primary leg still costs exactly one request.
- Tests: `AsyncVersionMarkerFetcherTest` grows 11→19 (a github raw error falls
  back and succeeds; both-fail combines; non-github errors do not; github
  success does not; the byte cap re-applies to the fallback body; the ref/path
  are carried verbatim for master / a version tag / a nested path). The
  `RecordingVersionHttpClient` double now records every leg. Mutation probes
  M1 (strip fallback), M2 (widen trigger to any URL) and M3 (drop the Accept
  header) each redden the covering tests.

### Fixed [hub-install-php-uv-pin] — php-uv now builds from a pinned
immutable commit (e56d640 = tag v0.3.1) on every hub surface, replacing the
floating `--depth=1` HEAD clone — fresh-install/CI parity, owner ruling
(HOST-5 addendum #5) — 2026-11-06

- Why: `phlix_build_uv` in `scripts/install.sh` and both
  `Build and enable php-uv` steps in `.github/workflows/ci.yml` cloned
  bwoebi/php-uv at HEAD with no checkout — non-reproducible builds and a
  supply-chain surface, the exact condition the server recipe retired with
  S309 (whose 670a609 pin had itself aged nearly three years; the owner
  ruled to rotate the estate's php-uv pin to current upstream HEAD, which
  the production host already runs).
- Pin: e56d640371a5d99eea2e9437cf4739c82e82d99e — re-verified the same day
  via `git ls-remote https://github.com/bwoebi/php-uv.git HEAD
  refs/tags/v0.3.1`: upstream master HEAD AND the commit tagged v0.3.1
  (lightweight tag — its ref resolves directly to the same full-40). Delta taken from the 670a609 era (11 commits): orphan-ADDREF
  refcount-leak fix (issue #118), three arginfo-error fixes, deleted .dep
  build cruft, PHP 8.6 build fixes, the 0.3.1 release prep itself.
- Shape mirrors the server's S309 durable idiom: FULL clone (never
  `--depth=1` — a shallow clone reaches only the tip, so a fixed SHA goes
  uncheckoutable the moment upstream moves), detached checkout of the
  full-40 pin, rev-parse self-verify that fails LOUD (die / red job) on
  mismatch. The `already loaded — skipping build` idempotence guard and
  the ini write path are untouched; no hub test pins a uv SHA (grep census
  over tests/ + docs/ + scripts/: zero hits), so no tripwire rotated.
- Lockstep law: the phlix-server `install.sh` / CI /
  `docker/Dockerfile.base` PHP_UV_REF pins rotate to the same commit in
  the sibling server lane (e4ac0c86); both repos' pins move in one wave
  from here on, as documented inline in both recipes.

### Fixed [hub-install-xdebug-disarm] — the production install path no
longer installs or enables xdebug, and `--update` dis-migrates an
enablement an older recipe left — coroutine-teardown GPF class, owner
ruling (HOST-5 Q6/Q8, live-host cure confirmed by HOST-6) — 2026-11-05

- Why: every fault observed in the whole swoole-era host evidence set was
  a general protection fault INSIDE xdebug.so at coroutine teardown
  (HOST-5 Q6 — kernel attribution, 6/6 post-rebuild probe traps and the
  3 pre-rebuild exit-139s; crash locus `Socket::ssl_shutdown` in a
  coroutine-SHUTDOWN interaction). The hub runs swoole-HOOKED workers
  (S433 boot line delivers mask 0x42fe) — the exact regime where the
  fault lives. The owner removed the conf.d enablement on the live host
  and restarted: 0 xdebug segments in all 38 processes, 0 faults since
  (HOST-6 "DEAD CLASS"). Owner ruling: "if xdebug is a problem it should
  be disabled and possibly removed from the scripts/install.sh from hub
  and server which both set it up and enable it."
- `scripts/install.sh` production-path removals: `php-xdebug` dropped
  from the apt package list; the whole `phlix_install_xdebug` generator
  (its `zz-xdebug.ini` write + `/tmp/xdebug` world-dir + trigger-value
  comment block) and both toggle helpers (`phlix_xdebug_enable`,
  `phlix_xdebug_disable`) are gone — zero call sites remain; the update
  and fresh-install paths now call the new `phlix_disarm_xdebug`.
- `phlix_disarm_xdebug` (the dis-migration): detects an armed host via a
  visible conf.d `*xdebug*.ini` enablement or a loaded-now `php -m`;
  dis-ables with `phpdismod -v ALL -s ALL xdebug` when available
  (the script's existing ftp-disarm idiom) and always sweeps the visible
  conf.d afterwards — phpdismod cannot know about the plain
  installer-generated `zz-xdebug.ini`. Removes the ENABLEMENT, never
  purges the package (installed-but-disarmed is inert; package removal
  is the operator's call). Fail-soft by design: missing tool, failing
  phpdismod, or an unremovable entry warns and continues — an update
  never aborts over a debugger. Prints a one-time NOTICE citing the
  teardown-GPF class, with an honest INCOMPLETE variant when a removal
  could not be performed. Idempotent: a clean host is a silent no-op.
  Verified on executed harness: clean/armed/absent-phpdismod/perm-fail
  ×4 scenarios, both notice branches, RC=0 throughout.
- Docs truth: the README Configuration rows for `XDEBUG_MODE`/
  `XDEBUG_TRIGGER` no longer cite the (now nonexistent) installer-
  generated bare-metal ini — the container `[xdebug]` block reference is
  kept (still live as an opt-in if a debug-capable base ever ships) and
  the docker/php.ini disclosure comment now states the bare-metal path
  was removed rather than pointing at it as "the path that really gets
  Xdebug". Stale line-number cites on the touched rows rotated to
  section references.
- Tripwires: xdebug appears in NO production extension contract —
  `scripts/assert-required-extensions.php`, `RequiredPhpExtensionsTest`
  and `CrossRepoPathAssertCiWiringTest` carry zero mentions (measured,
  nothing to re-pin). The CI-COVERAGE uses stay untouched BY DESIGN:
  the workflow's `coverage: xdebug` shape and the test-support isolation
  family (`SwooleShutdownIsolation`, `SwooleFixtureProcess`, fixtures,
  throttle-load test) exist precisely because CI collects coverage under
  xdebug — `StaticAnalysisScopeTest` even pins that the phpstan job
  deliberately lacks it. Targeted suites
  `RequiredPhpExtensionsTest|StaticAnalysisScopeTest|AdminUpdatesRouteRegistration|CoreUpdateCheckService|CoreUpdateCheckWorker|HubRestartController|CrossRepoPathAssertCiWiring|CoverageArtifactGate`:
  154 tests / 659 assertions identical before and after (zero reds —
  honest zero, no re-pin was owed). `bash -n scripts/install.sh` clean.
- Sibling law: the phlix-server half of the owner ruling is owned by its
  own lane (server tip still carries its installer — untouched here).


### Fixed [hub-install-swoole-pin] — scripts/install.sh compiled Swoole from floating master: pinned `--branch v6.2.4` + server-idiom rev-parse self-verify; the refuted kernel-floor comment replaced with measured truth (HOST-5 Q5 disposition (ii)) — 2026-11-05

- The floating clone (pre-fix :295): `git clone --depth=1` with NO `--branch`
  and NO verification — every fresh hub install compiled an unreviewed moving
  master. Fresh installs now clone release tag v6.2.4, the exact build the
  owner's production hub runs (HOST-5 Q1: `php --ri swoole` 6.2.4; host
  /root/swoole-src HEAD equals the tag's peel — v6.2.4 is a lightweight tag
  AT c7e514509451beafd4d70ce5b78943d51e76381c, re-verified in this lane via
  `git ls-remote https://github.com/swoole/swoole-src` AND a live
  `--depth=1 --branch v6.2.4` clone that resolved exactly there). A
  `swoole_head` rev-parse assert now dies LOUD before anything is compiled
  if upstream force-moves the tag. The idiom mirrors phlix-server's S482
  pin (clone `--branch` + self-verify + move-together comment) so both
  recipes drift together. The hub still carries no analogue of the server's
  ThirdPartyClonePinGuardTest — porting one is a follow-up candidate; until
  then the pin-move law is stated in the in-product comment. The
  skip-conditional is untouched: already-loaded hosts still print "Swoole
  already loaded — skipping build", so the owner's 6.2.4 binary is safe on
  `--update` and re-install (HOST-5 Q5 read-verified the gate fires).
- The refuted comment (pre-fix :299-303) claimed the uring flags "build on
  any kernel but only activate at RUNTIME on Linux kernel >= 5.6; older
  kernels silently fall back to epoll" — FALSE per the server-side S200
  measurement: the 6.2.x io_uring path needs kernel 6.9 and its ctor
  REJECTS anything older (FATAL at ring init, exit 1); no silent fallback
  exists once the flags are compiled in. The replacement paragraph carries
  the measured floor, the S163 docker-seccomp divergence note (flags ON on
  hosts, OFF-gated in the image), an honest "not re-measured at 6.2.4"
  disclosure, and the healthy-host observation (kernel 7.0, io_uring +
  uring_socket active in production — HOST-5 Q1/Q7).
- Flag parity MEASURED, not assumed: HOST-5 claimed the hub omitted
  `--enable-zstd`/`--enable-brotli`. Disk refutes it — git blame (8fc1bfe21)
  shows both flags have been in the hub list since the block was written,
  and the 16 configure flags are byte-parity with the server's. Nothing was
  added for that (a comment records the fact so a future audit cannot
  double-"fix" it); no debug/trace flags were added either (HOST-5 Q9:
  diagnostic-only, deliberately kept out of the recipes).
- Evidence: the four suites referencing `scripts/install.sh`
  (AdminUpdatesRouteRegistration / CoreUpdateCheckService /
  CoreUpdateCheckWorker / HubRestartController — they pin the update-command
  string and ExecReload signal, not the build function) ran serially:
  OK (74 tests, 274 assertions). `bash -n` clean; shellcheck surfaces only
  the pre-existing SC2120 pair also present at the parent commit. Repo-wide
  grep found no tripwire carrying a swoole ref (no v6.2.x/SWOOLE_REF/pinned
  SHA outside the clone line itself), so nothing needed re-pinning from a
  measured red; docs carry no build-recipe version prose to keep truthful.

### Changed [hub-handshake-bound] — the inbound WS-upgrade deadline default moves 10 s → 30 s; the guard's timer-id-0 prose corrected; the fire-path identity gate gains test teeth (REVIEW-HUB-GUARD F-A/F-B/F-C + §5) — 2026-11-05

- The adversarial review of `2138def5` (`.reviews/2026-11-05/REVIEW-HUB-GUARD.md`,
  verdict SHIP, 0 critical / 0 major / 3 minor) landed its fix-now class here;
  the [hub-handshake-timeout] entry below stays verbatim history.
- Bound: `InboundHandshakeGuard::DEFAULT_TIMEOUT_SECONDS`, the
  `relay.ws_handshake_timeout_seconds` config default and the docs/websockets.md
  paragraph all move 10.0 → 30.0. §5 math: the worst LEGITIMATE client class —
  a retransmit storm (initial-SYN loss, Linux RTO 1 s doubling) — burns ≈ 7 s
  before TLS even starts and can reach ≈ 9-11 s total, so 10 s sat at the edge
  of closing real cellular clients; the stall class the guard defends against
  holds sockets for MINUTES (10 min observed live), making the slack
  near-free detection cost. Healthy-path truth unchanged: <1 s. The env knob
  keeps its real name, the `0`-off law and the boundary parse; the
  resolveTimeoutSeconds default goldens were re-pinned from measured red.
- F-A: the guard's own CONFIG GATE docblock named the env
  `HUB_WS_HANDSHAKE_TIMEOUT_SECONDS` — one word short of the `HUB_RELAY_WS_`
  name the code/config/docs carry; corrected (an operator following the
  docblock was setting a variable nothing reads).
- F-B: the "Events\Event AND StreamSelect allocate their first timer id 0"
  claim was FALSE for StreamSelect (vendor `Events/Select.php:108` starts at
  1; Ev and Swoole likewise). Guard class/property/arm comments, the scripted
  driver header and the test header now state the truth: Event CAN return 0;
  the fake allocating from 0 is the STRICTER-than-production adversarial
  choice; ids are keyed by identity, never by truthiness.
- F-C: mutation M2 (weakening the fire-path identity clause to a bare null
  check) had SURVIVED the original suite — no test re-armed a connection
  while the stale callback was still fireable. New
  `testStaleCallbackIsInertWhenTheSlotWasReArmedByIdentity` builds exactly
  that scenario (arm id 0 → cancel → re-arm id 1 on the same object → fire
  the stale id inert, no act/no log/no slot loss → fire the live id for the
  one WARN + close). Locally measured: planted M2 reddens EXACTLY this test
  (16/1F), clone-free probe restored byte-exact (cmp). The SyncPlay
  behavioral half of the finding stays structurally pinned (2x cancel-site
  scan) per the reviewer's own "not blocking" disposition — production
  analysis shows double-arming one object is unreachable through the wiring.

### Added [hub-handshake-timeout] — config-gated inbound WS-upgrade deadline on :8802/:8803/:8804; a stalled TLS client can no longer squat on the hub (HOST-3 H3-3) — 2026-11-05

- Context (live-host review `.reviews/2026-11-05/HOST-3.md`, item 5 / flag H3-3):
  the hub had NO repo-side policy for connections that complete TCP+TLS on a WS
  listener and then never send the HTTP upgrade — observed live the hub held one
  inbound ~10 minutes (the ~2-minute cutoff the sibling [hub-relay-obs] entry
  recorded is the OS/vendor timer plus client-side destruction, not hub
  judgement). Silent sockets are how this program lost hours; the hub must not
  keep them.
- New `src/Relay/InboundHandshakeGuard.php`: `compose()` wraps each guarded
  worker's `onConnect` (the inner `InboundPackageCap::onConnect()` ALWAYS runs
  first, then a one-shot non-persistent `Timer::add` arms for the configured
  seconds); `onWebSocketConnect` cancels on its first statement and every
  guarded `onClose` cancels as its first action. At expiry the connection is
  closed with ONE WARN — `reason: "handshake_timeout"`, `listener`,
  `remote_ip`, `timeout_seconds`, `elapsed_seconds`, `bytes_read`/
  `bytes_written` (the F-3 fingerprint fields; ZERO payload bytes anywhere,
  redaction law canary-pinned). A `close()` against a dead socket is caught and
  logged; an identity gate (the slot stores the armed timer id and fire compares
  it) plus a STATUS_ESTABLISHED gate make double-fire and post-cancel races
  inert. Workerman 5.2's Select/Event drivers allocate the FIRST timer id 0, so
  no sentinel is used — cancel deletes id 0 and the gate compares identity, not
  nonzero-ness (the M-S1 class, avoided deliberately).
- Config gate: `relay.ws_handshake_timeout_seconds` in `config/server.php`,
  sourced from `HUB_RELAY_WS_HANDSHAKE_TIMEOUT_SECONDS`, default `10.0` (ON).
  `0` disables, mirroring the adjacent `reconnect_drain_grace_seconds` law.
  Negative/non-numeric values fall back to the default rather than silently
  switching the guard OFF — a typo must not become policy. An arm failure (no
  event loop yet) is contained as one loud ERROR line instead of killing the
  accept path.
- Surfaces governed: `:8802` RelayWorker, `:8803` ClientRelayWorker,
  `:8804` SyncPlayRelayWorker. Federation `:8805` is deliberately NOT governed
  (owner-reel; source-scan pins assert the guard string is absent there while
  the package cap stays). Successful clients see zero wire change: the guard
  only ever closes sockets that had NOT upgraded, and `Application` threads the
  resolved seconds into all three constructors.
- Tests: `tests/Unit/Relay/InboundHandshakeGuardTest.php` (15 tests,
  136 assertions) + `tests/Support/ScriptedEventDriver.php` (named
  `EventInterface` fake with scripted fire — zero real sleeps; `offDelay`
  records cancellation but LEAVES the callback fireable, adversarially pinning
  the identity gate). Red-first measured at the parent: 15 tests / 15 errors
  (`Class Phlix\Hub\Relay\InboundHandshakeGuard not found`). Pinned: a silent
  inbound is closed exactly once at the bound and its WARN context field-set is
  pinned CLOSED-WORLD; a canary enrollment JWT on the connection is absent from
  the log; a timely upgrade cancels (`cancelled === [0]` — id 0 is a real id)
  and a late fire is inert; double-fire closes once; an already-CLOSING socket
  is neither closed again nor logged; a throwing close is contained; `0`
  disables while the package cap still lands through `compose`; a real
  `TcpConnection` gets the cap through the composed callback; source scans
  assert compose + exactly two cancels per governed worker and federation
  absence. The duration cache is re-blessed from one serial Unit profile IN
  THIS COMMIT — new files are blessed as they are added (S468 law).

### Fixed [hub-relay-obs] — relay-channel observability for silent HELLO-boundary rejects (F-4) and tunnel-less connection closes (F-3) — 2026-11-05

- Context (live-host review `.reviews/2026-11-05/HOST-2.md`, flags F-3/F-4): the
  relay channel logged the Tunnel-side HELLO rejects, but the earlier wire-shape
  boundary in `RelayWorker::handleHello()` closed connections in total silence,
  and peers whose TLS handshake stalled (observed live: ~1.5 kB ClientHello-only,
  hub-side CLOSE_WAIT) were destroyed by the vendor transport and surfaced in
  `onClose()` with no tunnel ever registered — also invisible. Operators could
  see neither class of dropped connection on the production host.
- `RelayWorker::rejectHelloBeforeTunnel()` — the three boundary rejects (JSON
  parser throw, non-object JSON, absent/empty `server_id`) now warn with the
  reject reason, a machine-readable `shape_failure` class and `remote_ip`. The
  close reasons on the wire are byte-identical (`invalid_hello` /
  `missing_server_id`); the pre-existing pins in `RelayWorkerTest`
  (`testMalformedHelloClosesConnection` / `testHelloMissingServerIdClosesConnection`)
  stayed green UNMODIFIED — the zero-behavior-change proof. REDACTION LAW is
  documented at the helper and pinned with teeth: a HELLO payload can carry the
  server's durable enrollment JWT (bearer credential) and is NEVER logged — the
  suite plants a fake token in a rejected HELLO and asserts its absence from the
  capture.
- `RelayWorker::onClose()` — restructured to the early-exit guard form; a close
  with no registered tunnel now logs one INFO lifecycle line naming the event,
  with `remote_addr` and the cumulative byte counts (the ClientHello-only
  fingerprint: ~1.5k read, 0 written, versus 0/0 for instant probes). Nothing
  payload-derived is on this path, so no redaction duty attaches. Log-only: the
  unregistered connection was and remains simply ignored. The ~2-minute
  handshake cutoff itself belongs to the OS/vendor timer, not repo code —
  inventing a repo-side timer would be a behavior change and was deliberately
  not done.
- `tests/Support/Relay/tls_relay_child_server.php` (the real-TLS E2E child) now
  bootstraps `LoggerFactory` once, pinned into the test-owned marker dir —
  mirroring the production process, where DI core-services initialises the
  factory before the relay worker logs (the new boundary lines execute on the
  E2E's real `missing_server_id` reject path; caught by that suite, fixed in
  this commit).
- Tests: `RelayWorkerObservabilityTest` — 5 tests / 50 assertions, four
  red-first at the parent, the fifth a negative guard pin (a tunnelled close
  never logs the without-tunnel line). Blessed into
  `scripts/parallel/test-durations.json` in the same commit (runner law).
- No new error codes, no wire or schema change, no migrations.

### Fixed [hub-relay-tls] — :8802 TLS boot material made fail-fast; signpost scheme tracks config; real-TLS loopback E2E pins the inbound relay handshake — 2026-11-05

- Context (owner-host investigation `.reviews/2026-11-05/HOST-1.md`): the hub's
  relay listener already serves real TLS today when configured — the reported
  "hub-side relay TLS is dead code / `SyncPlay/SyncPlayRelayHttp.php`
  `handleSslConnection()`" root-cause matches NOTHING in this repository (the
  file never existed in any commit; `stream_socket_enable_crypto` lives only in
  vendored Workerman's ACCEPT path, which the live host proved functional with
  a strict `openssl s_client` handshake + WS upgrade). The stall root-causes on
  the SERVER's Swoole-loop TLS client, owned by the sibling server lane
  (phase-2). This entry lands what the disk audit DID find missing:
- `RelayWorker::relayTlsContext()` — the bind-time ssl context (AEAD-only
  ciphers, secp384r1, compression off, security level 2) is now a single public
  canonical builder, consumed by production `start()` and by the new E2E child,
  so docs/tests/production can no longer drift.
- `RelayWorker::assertTlsMaterialReadable()` — new pre-bind fail-fast:
  `HUB_RELAY_TLS=true` with a configured-but-unreadable
  `HUB_RELAY_TLS_CERT`/`KEY` path now aborts boot with an actionable error
  naming the env var, the path and both ways out, instead of half-booting and
  dying cryptically inside `stream_socket_server()` (red-first: the parent
  happily built a Worker around nonexistent paths). Absent TLS config behaves
  exactly as before — plaintext default, one loud advisory,
  `HUB_RELAY_REQUIRE_TLS` refusal all UNCHANGED (default-off estate law).
- `RelayController` (:8800 signpost) — `X-WS-Endpoint` / `ws_endpoint` /
  message SCHEME now tracks `HUB_RELAY_TLS` (`wss://…:8802` on a TLS bind)
  instead of the hardcoded `ws://`; a steered scheme that contradicts the
  listener is the endless-reconnect footgun the server's own docs name.
  Default-off behavior byte-identical (`ws://`); the fixed-`8802`-port
  limitation stands unchanged (documented).
- Tests: `RelayWorkerTlsMaterialTest` (context shape + guard laws);
  `RelayWorkerTlsHandshakeE2ETest` + `tests/Support/Relay/tls_relay_child_server.php`
  — the FIRST real-TLS INBOUND :8802 proof: genuine `RelayWorker::start()`
  output bound by a child workerman process, strict stream client (throwaway
  CA, verify_peer + peer_name against the leaf IP SAN, literal 127.0.0.1 dial
  per venue law e5f5dd9), TLS1.2/1.3 handshake → WS 101 + accept-hash →
  masked HELLO deframed into production `handleHello()` → 'missing_server_id'
  verdict received over the encrypted socket; the other-CA leg must die at the
  handshake and the listener must survive it whole.
  `RelayWorkerTlsPostureTest` secure-path fixture flipped from deliberately
  absent /tmp paths to readable scratch PEMs — the pinned law (no advisory +
  ssl transport on the secure bind) is unchanged; only the fixture could not
  survive the new pre-bind guard, and passing unreadable material there was
  never intended behavior.
- `FederationMasterDialConstructionTest` (src `wss://`-literal tripwire)
  amended with ONE named announcement exemption for the new signpost steer:
  the hub PROVIDES :8802 and only ANNOUNCES its URL there — the literal can
  never reach a client constructor from an HTTP controller. The exemption is
  reciprocally pinned (named file must still announce; must stay free of
  `AsyncTcpConnection` and `->transport`), so dial-side strictness keeps the
  full-strength sweep and the carve-out cannot silently grow or rot.
- Docs: `docs/websockets.md` :8802 section gains the fail-fast material law and
  the scheme-tracking signpost truth; `openapi.yaml` `x-phlix-websockets` :8802
  entry gains a `tls:` block stating shipped-vs-default honestly.
- No new wire codes; no listener-default flips; :8803/:8804/:8805 untouched.

### Chore [wave-5] — re-vendor `@phlix/ui` #v0.99.16 + `/app` SPA regen — 2026-11-04

- Tag-form re-pin of the served SPA's vendored library, hub leg of the wave-5
  consumer cascade (the last JS-family member: server/tizen/windows/mobile all
  landed at #v0.99.16 origin-verified before this push). GATE ground truth: ui
  master `4d89b3a7d98aa3b22cea59ee6e74ee6594a5ea89` = annotated tag
  `v0.99.16` (tag object `743a4b382bfa2667ef82e78ba156fbb7e8d5cfc7`),
  ls-remote-verified same-window; delta vs v0.99.15 is the contracts pin
  `#v0.5.5 -> #v0.5.6` plus the dist version-stamp literal (bundles
  `phlix-ui.js` md5 `a43ff080…`, `player.js` md5 `372d2c51…`, 886 dist files —
  equal to the RELEASE-UI-v09916 register).
- `web-ui`: tarball pin `v0.99.15 -> v0.99.16`; lock surgical **7+/7−** (`npm
  install --package-lock-only` under npm 11 + `NPM_CONFIG_USERCONFIG=/dev/null`
  rotated the root echo, the ui node's version/resolved/integrity and its
  contracts dep-spec; the resolver left the nested `node_modules/@phlix/contracts`
  node at `0.5.5@e2159816`, so it was hand-rotated to
  `0.5.6@c89c8420cd4d50e51f232885754cb74c92a9e05c` — the v0.5.6 tag peel,
  ls-remote-verified — and the edit proven IDEMPOTENT by a re-run of
  `--package-lock-only` (lock sha256 unchanged: `cfc1572e…`). NESTED syncplay
  leg: MEASURED honest-zero — the lock/installed nodes already carry
  `0.1.7@1a80b1d1` (rotated by the gate-2 lane) and the v0.99.16 payload holds
  `#v0.1.7` (tag-tree checked), so no rotation was owed. Installed bytes
  verified against source-of-truth: `diff -r` of `node_modules/@phlix/ui` vs
  the codeload v0.99.16 tag tree is byte-identical apart from npm's own
  metadata swap (`- .gitignore` / `+ .npmignore`; dist subtree `diff -r` exit
  0, 886 files); the contracts trio in `node_modules` carries `5d1783a7`
  (held) / `90b79e35` (moved — regen #36) / `8c92c070` (held), matching the
  release register.
- `public/assets/app` rebuilt: **198 files**, aggregate md5
  `00952dc68fedb0b3f116567d7b787733`
  (`find public/assets/app -type f | sort | xargs md5sum | md5sum` after
  `cd web-ui && npm run build`); deterministic across 2 consecutive clean-slate
  builds (directory purged before each). Disclosed shape: the first pre-docblock
  build produced aggregate `b957ef88…`; the era-prose rotation legitimately
  moved the maps (sourcemap `sourcesContent` embeds the docblocks) — the
  COMMITTED bundle is the final source state, proven by re-build reproducing
  `00952dc6…`. The `0.99.16` version stamp rides `index-XOWspFR8.js`; zero
  stale `0.99.15` stamp sites remain in the bundle.
- Era-prose: the four pin-era docblocks (`HubPageHint.vue`, `i18n/index.ts`,
  `shareLiveness.ts`, `watchPartyWire.ts`) rotated `v0.99.15 -> v0.99.16` per
  the ee481593/bd47bc5a cascade precedent, each claim RE-VERIFIED at the new
  pin (the `safeHref` cite still lands on `dist/index.d.ts:218`; the relay dial
  exports still on `dist/index.d.ts:16`; `PageHint` remains runtime-barrel-only;
  the locale catalog and dial primitives remain entry-exported). Test
  rotations: MEASURED ZERO — targeted
  `--filter 'Spa|SharedUiController|StaticAsset|UiPinSkew|ViteAssets|RuntimeNpmGuidance'`
  green before and after the regen (229 tests / 1314 assertions / 0 failures /
  0 errors / 0 skipped; parent 229T/1314A == tip — zero new test files, so no
  durations.json bless owed). PHP src untouched (zero changes).
- S181 note: local re-derived sweep at this tree reads ALL CURRENT — 14 rows /
  0 blocking across the 7-probe universe (hub/server/tizen/windows ui pins at
  `v0.99.16`; windows/tizen/mobile/ui contracts at `v0.5.6`; expected ABSENT
  rows honest); the skew job on this push is the CI attestation.

### Chore [endgame gate2] — re-vendor `@phlix/ui` #v0.99.15 + `/app` SPA regen — 2026-11-04

- Tag-form re-pin of the served SPA's vendored library, hub half of endgame
  gate 2 (owner verbatim: the ui rebuild+tag "needs done too ... for ui server
  and hub"). GATE-1 ground truth: ui master `36c04fbe792bbb8d04d01719d8c1829b1b9fadf4`
  = annotated tag `v0.99.15` (tag object `74c9e1e3fded7563b3c59c5ce27e9ee1b07b501b`),
  origin-verified by the release lane.
- `web-ui`: `@phlix/ui` tarball pin `v0.99.14 -> v0.99.15`; lock surgical
  7+/7- (`npm install --package-lock-only` under npm 11 +
  `NPM_CONFIG_USERCONFIG=/dev/null` rotated the root echo, the ui node's
  version/resolved/integrity and its syncplay dep-spec; the nested
  `node_modules/@phlix/syncplay` node was left at `0.1.6@081687742` by the
  resolver, so it was hand-rotated to `0.1.7@1a80b1d1c` — the v0.1.7 tag peel —
  and the edit proven IDEMPOTENT by a re-run of `--package-lock-only`
  (byte-identical lock). Installed bytes verified against source-of-truth: the
  vendored `dist/phlix-ui.js`/`dist/player.js` md5s equal the GATE-1 register's
  (`3bad5b07…`/`330cc731…`) and the syncplay tree is byte-ident to the v0.1.7
  tag (the v0.1.6 npm git-cache staleness class from gate 1 did NOT fire).
- `public/assets/app` rebuilt: 198 files, aggregate md5
  `cc186bfb434912e5e8b27ec5e4dd0a69`
  (`find public/assets/app -type f | sort | xargs md5sum | md5sum` after
  `cd web-ui && npm run build`); deterministic across 4 consecutive builds and
  re-proven byte-identical from a clean slate (committed bundle restored,
  `.vite` caches purged) — the S253 gate's own condition. One first-post-edit
  build diverged (stale `public/assets/app/.vite` leftovers); the clean-slate
  proof bounds it to the cache, not the toolchain.
- Leave-gate copy proof (the substantive new vendored surface): the syncplay
  leave-confirm copy is NEW in v0.99.15 — zero `leaveConfirm` at the v0.99.14
  tag, one at v0.99.15 — and `Leave “{name}”? Others lose sync if you host.`
  is present verbatim in `public/assets/app/assets/useMessages-ZsJ3YcDm-zUhbvZQn.js`
  post-regen (absent pre-regen); the `0.99.15` version stamp rides
  `index-Bxu3Kblf.js`.
- Era-prose: the four pin-era docblocks (`HubPageHint.vue`, `i18n/index.ts`,
  `shareLiveness.ts`, `watchPartyWire.ts`) rotated `v0.99.14 -> v0.99.15` per
  the bd47bc5a cascade precedent, each claim RE-VERIFIED at the new pin (the
  `safeHref` cite still lands on `dist/index.d.ts:218`; `PageHint` remains
  runtime-barrel-only; the locale catalog and dial primitives remain
  entry-exported). Test rotations: MEASURED ZERO — targeted
  `--filter 'Spa|SharedUiController|StaticAsset|UiPinSkew|ViteAssets|RuntimeNpmGuidance'`
  green before and after the regen (229 tests / 1314 assertions / 0 failures /
  0 errors / 0 skipped; full PHP suites held off per S439 — a concurrent
  server lane).
- S181 note: hub's own pin row is CURRENT after this commit; the gate's
  windows/tizen rows are graded against those repos' live master pins, which
  hold `#v0.99.14` until endgame gate 3 lands — the skew job's verdict on this
  push reflects that staggered state, not a hub defect.

### Docs — forward-correction: the hub DOES track a public/ directory (the SPA bundle); what was deleted is public/index.php — and the DERIV-HUB-3 "11" counts files, not cites — 2026-11-04

- **Serving-layout prose (corrects the DERIV-HUB-2 bullet below, 229a58d8):** that entry claimed
  "the hub has no `public/` directory and never served through one". Over-reach. `public/` IS
  tracked — `public/assets/app/**` (198 files) is the committed SPA bundle, read at runtime by
  `SharedUiController` (its :86 docblock names `public/assets/app/index.html`). The accurate
  claim is the source queue row's own (`.reviews/2026-11-03/FIX-QUEUE-DERIVED.md:49`): the hub
  has no `public/index.php` — public/assets only. The old `public/index.php` shim was DELETED
  by 829e3855 ("refactor(workerman): drop public/index.php shim"), which `start.php`:19's
  entry-point law states outright. What died was the PHP entry shim, not the directory. The
  DERIV-HUB-2 cure itself (CoreServicesProvider cite → `start.php`) is untouched and true.
- **Bare-cite count phrasing (clarifies the DERIV-HUB-3 bullet below, 229a58d8):** "the 11
  remaining bare `updates.md #50` docblock cites" — 11 is the FILE count (8 src + 3 test
  headers); the qualified cite INSTANCES are 21 (18 src + 3 tests, per the bullet's own
  enumeration). Completeness stands: zero bare cites remain at tip. Noted here so the landed
  number never reads as an instance census.
- Found by the read-only content review `.reviews/2026-11-03/REVIEW-DERIVED-CON-HUB.md`
  (F1 Minor / F2 Info, subject 229a58d8). Prose truth only: zero code, spec, or wire movement.
  Per the append-only law the 229a58d8 bullets stand VERBATIM above — this entry is their
  forward correction.

### Changed — derived-cures wave: entry-point cite truth, qualified legacy changelog cites, InviteLink permission spec truth — 2026-11-04

- **DERIV-HUB-2 (zombie docblock, cured):** `CoreServicesProvider` class-header prose claimed its
  `db_config_path`/`logger_config_path` container entries are supplied "on every request via
  `public/index.php`" — the hub has no `public/` directory and never served through one; the sole
  HTTP entry point is `start.php` (its :202-203 inject both entries; :19 states the law). Cite now
  reads `start.php`. Behavior untouched.
- **DERIV-HUB-3 (bare cites, cured):** the 11 remaining bare `updates.md #50` docblock cites —
  8 src files (ServerProxyController, UserQuotaController, ConnectionResponseSink,
  RelaySessionManager, Tunnel, TunnelManagerInterface, TunnelManager, ClientConnection) plus 3
  same-class test headers (ConnectionResponseSinkTest, UserThrottleRouteRegistrationTest,
  TokenBucketTest) — qualified to `phlix-docs docs/old/updates.md #50`, the form the landed #48
  batch established. Prose-only; zero lines exceed the 120-column corpus floor.
- **DERIV-HUB-4 (spec over-claim, cured):** the `InviteLink.permission` schema description in
  `openapi.yaml` claimed "The create handler passes ANY non-empty string through (documented
  behavior)". It never did: `InviteLinkHandler::createInviteLink` admits only `read`/`readwrite`
  (strict `in_array` guard, :69-71) and throws `InvalidArgumentException('Invalid permission
  level', 400)` before persisting; `InviteLinkController::createInviteLink` maps that code-400
  arm to `400 invalid_request` carrying the crafted message. The operation's request-body param
  already declared `enum: [read, readwrite]` — the schema description contradicted it. Description
  now states the acceptance set, the pre-persist 400, and the stored-echo law. Same-class prose
  lies corrected in place: the controller's 201 echo comment (`any-string passthrough` → stored
  value) and two `InviteLinkControllerTest` comments — the mocked handler double stands in for an
  ACCEPTED permission (the real 400 path is unreachable under the double); the test pins the 201's
  verbatim DTO echo, not server acceptance. Historical fe7be52b-era bullets above stand VERBATIM
  per the append-only law; this entry is their forward correction. No wire shape, status code,
  or error envelope moved.
- **DERIV-HUB-1 (E2 triage, hub-side): zero raw-Throwable survivors, no commit owed.** The flagged
  getMessage-in-JSON arms are typed-domain catches with crafted messages (RelayController :105 —
  `JwtHeader::kid` returns null, never throws; ServerClaimController :155/:167/:234 → `mapError()`
  matches code strings, constant per-arm messages, default arm constant `An unexpected error
  occurred` + `hub.internal_error`), log-only arrays (HubRestartController :171 — wire carries the
  constant `Restart could not be scheduled`), or the central catch sending the constant
  `Internal Server Error` envelope (Application :2428, never-echo law at :2432-2434). Proof-lines
  recorded in `.reviews/2026-11-03/FIX-DERIVED-HUB.md`.
- **DERIV-HUB-5 (TLS wire-halves): already aligned, no commit owed.** `TlsCertificateManager`
  `NOT_IMPLEMENTED_MESSAGE` (:43-47), the 501 `Link: <…hub-admin/tls>; rel="help"` header and the
  `docs` field emitted by `SubdomainController::refreshCertificate` (:183-189) all cite the same
  live absolute docs URL since the landed 0de93ad0 (HUB-17) cure; the row premise was stale.

### Changed — route snapshot currency-sync to server `58530ec2` + contracts export re-vendor (412 → 415 tuples) — 2026-11-04

- **The standing `Server Route Snapshot Currency` red, cured.** Live phlix-server master carries
  three tuples the vendored S332 snapshot did not: the watch-history alias pair
  (`GET /api/v1/me/history` + `GET /api/v1/users/me/history`, server `a86e0999`) and
  `GET /api/v1/servers/{id}` (server `8bb435cf`) — 412 → 415. Content drift is exactly what the
  gate reddens on; this commit executes the sanctioned fix in one lockstep (S492/1fc81886 precedent):
  `dump-phlix-server-route-manifest.php` re-run against server `58530ec2` — whose route content is
  byte-identical to live master (the last content-changing server commit is `8bb435cf`; the two
  wire-guard tables show zero motion from there to the tip, and an independent dumper re-run at
  `58530ec2` reproduced the fixture byte-for-byte), `S332_EXPECTED_SERVER_SOURCE_SHA` bumped to the
  same sha, and the vendored contracts export (`Fixtures/contracts-server-route-manifest.json`)
  re-vendored byte-identical from `@phlix/contracts` `1de13a0` `dist/server-route-manifest.json`
  (regen #36 — md5 `90b79e35…`).
- **Why the snapshot pins `58530ec2` rather than the moving tip:** S280's both-copies-same-sha
  parity law binds the hub fixture's `source_sha` to the sha stamped by the upstream contracts
  export it vendors, and regen #36 carries `58530ec2`. The tip has since advanced by
  provenance-only motion, so the S492 job prints its designed NON-BLOCKING lag `::warning::`
  (content digest equal = CURRENT) instead of a zero-warning landing — the trade the owner's
  batch39-F2 ruling explicitly accepts while server master moves under an active campaign.
- **Cross-mechanism identity re-proven at the new tip:** the boot-derived fixture digest
  (`69441e34…`) equals the constant-parsed digest the currency script derives from the two
  server wire-guard tables at the same commit — the S492 gate's faithfulness claim survives the
  regen, and its prologue era counts (`376+50−11=415`) rotate with it.
- **S107 deny enumeration re-derives UNCHANGED from the grown snapshot:** all three new tuples are
  GET read rails — no write verb under an allowlisted read prefix — so the deny list and the
  residual-disposition table hold; the pin test confirms, not the prose.
- **Gate constants moved honestly:** `S280_EXPECTED_ROUTE_COUNT` 412 → 415 (breakdown prose now
  376 Application + 50 WebPortal − 11 shared), the non-vacuity test method re-named to
  `…FourHundredFifteenTuples`, the survival token re-suffixed `@415-90b79e35`, and the
  vendored-bytes md5 pin refreshed to `90b79e355055307d5ba2cc0ef98e2300`. The cs#47 lane ritual
  token deliberately holds (wave marker, not a per-regen counter).

### Fixed — HUB-09: password-success toast renders one sentence, one way — 2026-11-04

- `HubSecuritySettingsPage` rendered the same sentence with and without a
  terminal period depending on which branch fired: the API arm ships
  `Password updated successfully` (no period — the terminal-period house law
  for wire copy) while the fallback literal carried one. The toast slot now
  normalizes — API text gains its sentence-final period, the fallback reads
  through the same rule — so one sentence cannot appear two ways. Page-code
  pins (POST path, no-webauthn law) untouched; the node-test suite is green
  unmodified (152/152); the committed SPA bundle is regenerated in the same
  commit — deterministic ×3 builds byte-identical from clean `npm@11 ci`, the
  entry-chunk change cascading content-hash renames across all 103 chunks
  (208 assets + `index.html` + `.vite/manifest.json`); a clean-source control
  rebuild reproduced the previous commit byte-exactly (the venue is
  deterministic), and the 93 bundle-gate tests needed zero pin rotation.

### Docs — info batch 3: exception-barrier boundary law, relay-strip mirror pointer, tls.md cite tail ×3, m46 site-count truth + config residue, wave-1 failure-mode precision (HUB-68/69, HUB-17 tail) — 2026-11-04

- **HUB-68 — `FederationWorker`'s header speaks the barrier's boundary.** The
  S312/M-HUB-03 contain-per-dispatch exception barrier is attested at the
  :8805 federation venue only; the :8802/:8803/:8804 sibling relay workers
  name their frame handlers without an attested barrier of this kind, and the
  class header's silence read as blanket assurance. One boundary sentence
  added, symbol-only cites per the batch-1 HUB-70 law.
- **FIX-SRV-M16 hub-side mirror.** `ServerProxyController::STRIPPED_REQUEST_HEADERS`
  now records that phlix-server re-defends the same headers at its own edge
  (`RelayConsumer::buildRequest()` → `isForwardedTrustHeader()`, server
  `510bb43d`) — the strip is a belt, and neither peer may depend on the other.
- **tls.md cite tail closed (3).** Batch 1's register qualified
  `DnsAliasManagerTest:77` (proof: the line now reads
  `phlix-docs/docs/hub-admin/tls.md`); the remaining bare sites carry the
  repo prefix too — the allocation-law docblock, its fabricated
  `provisionCertificate` mock message (re-aligned byte-for-byte to the live
  `TlsCertificateManager::NOT_IMPLEMENTED_MESSAGE`, which ships the docs-site
  URL; the test asserts only the message prefix, zero pins moved), and
  `HubServerPathContractTest`'s `SERVER_SUBDOMAIN_PATH` docblock pair. A
  repo-wide sweep finds no unqualified `docs/hub-admin/tls.md` comment cites
  remaining; the two wire-visible sites (501 message and `Link:` header)
  stay absolute-URL exactly as batch 1 deliberately left them.
- **m46 site-count truth + its genuine miss.** The `(S75 / updates.md #48)`
  qualification record claims "all five sites"; `git show f2c9cc91` carries
  SIX qualifying hunks (Application.php ×2, HubServicesProvider.php,
  AdminUpdatesController.php, CoreUpdateCheckService.php,
  CoreUpdateCheckServiceTest.php). The record stands verbatim; this is the
  correction. And the sweep left a seventh site unqualified —
  `config/updates.php:4` (already bare at `f2c9cc91^`) — now carrying the
  same `phlix-docs docs/old/updates.md #48` form as its six siblings.
- **HUB-69 — wave-1 entry-3 failure-mode precision.** The recorded "dies on
  `Unknown database 'phlix_hub'`" holds when the `phlix_hub` user
  pre-exists; on a truly clean machine the user is absent too, so the first
  death is MySQL 1045 Access denied. The cure covers both worlds (its
  `sudo mysql` line creates user AND database); the record stays verbatim
  and this note sharpens the diagnosis.

### Docs — info batch 2: php.ini xdebug inertness disclosure, README `.env.example` absence cross-ref, list-shape convention law, reason-free close-code pointer, empty-slot-safe refusal wording (HUB-20/27/30/32/72) — 2026-11-04

- **docker/php.ini `[xdebug]` carries its own truth (HUB-20).** The container base
  (`ghcr.io/detain/phlix-base`, built from the phlix-server repo's `Dockerfile.base` —
  symbol cite) never installs the extension, so the section was inert weight implying a
  debug story the image does not have. The block now discloses the inertness, the
  bare-metal split (the installer's own generated ini — never this file), the measured-live
  `${XDEBUG_MODE:-off}` expansion syntax, and the entrypoint's `/tmp/xdebug` pre-creation.
  Comment-only: zero directive bytes moved.
- **README quick start answers the `.env.example` question in place (HUB-32).** The rationale
  existed but sat buried in the Configuration reference's `XDEBUG_TRIGGER` row — deliberate
  removal (nothing loads `.env` files; the former example leaked `XDEBUG_TRIGGER` as plain
  text). The quick start cross-refs it now, discharging the ipd finding without resurrecting
  the footgun.
- **List-shape law named at its paginated exemplar (HUB-30).** `AuditLogController`'s class
  docblock states the convention the fedev review banked: pagination metadata rides only
  where the repository can truncate; every other hub list ships the full array under its
  snake_case resource key; new surfaces must choose deliberately.
- **Reason-free close frames point at their meaning (HUB-27).** Devtools show a bare
  4401/1013/1011 by design; the `WebSocketCloseFrame` docblock now names the two places a
  human decodes it — the docs/websockets.md "Rejection close codes" table and the rejecting
  emitter's docblock.
- **Leaf-refusal lines stopped claiming a link state they cannot see (HUB-72).** The
  identity-guard arms fire both when a successor displaced the slot and when
  `guardIncomingFrame`'s deliberate slot-first teardown left it EMPTY; the old "superseded
  socket … live link intact" wording was forensically misleading during a budget flood
  (REVIEW-HUB-MIN5). Reworded to the true-in-both-shapes "non-current socket — refused",
  with the empty-slot case disclosed in the docblock. The refusal behavior itself is the
  pinned law and is untouched; zero test asserted the old string (measure-from-red: no pin
  rotation).
- **Pointered, not taken here:** HUB-05 (quota copy would need const→method runtime
  interpolation — structural, reviewer's own "not a defect"), HUB-08 (429/maintenance copy
  honesty — "consistency note only", wire-value change = owner copy call), HUB-15
  (migration 030 bare MODIFYs — DDL guard against the checksum-reapply law, "align if ever
  touched"). Register: `.reviews/2026-11-03/FIX-INFO-2H.md`.

### Docs — hubby.md ghost cites eradicated; cross-repo doc cites qualified (review hub__ipd, HUB-m46, 2026-11-04)

- Fourteen `(hubby.md H1.N)` cite phrases — six in `src/Application.php`, two in
  `HubServicesProvider.php`, two controller class headers, four route-test docblocks — named a
  planning document the repo never vendored. The surrounding sentences already carry the real
  content ("Shared admin console … routes — the @phlix/ui AdminXApi calls …"), so the ghosts were
  dropped without replacement in comments; the two controller headers now read
  `(shared admin console parity)`.
- `(S75 / updates.md #48)` qualified to `(S75 / phlix-docs docs/old/updates.md #48)` at all five
  sites — the document lives in the phlix-docs archive, not this repo.
- Five `docs/hub-admin/tls.md` comment cites qualified to `phlix-docs/docs/hub-admin/tls.md`
  (target disk-verified; `https://detain.github.io/phlix-docs/hub-admin/tls` returns 200). Two
  wire-visible sites deliberately untouched: `TlsCertificateManager::NOT_IMPLEMENTED_MESSAGE` and
  the SubdomainController 501 `Link:` header — message-pin blast radius, deferred to the fedev
  wire batch per the wave-3 register; the 501 JSON body already carries the absolute docs URL.
- Every edit replaced text inside its own line — zero line-number drift (the contracts
  `verify:cites` ±3 tolerance never sees a shift). Gates: targeted phpunit 102 tests/414
  assertions OK, phpcs PSR-12 and repo standard clean, phpstan `[OK]` on all nine changed src
  files (CI-faithful ini scan).

### Docs — two-level TOC: every H2 and H3, the law stated inline (review hub__writer, HUB-m33, 2026-11-04)

- The TOC enumerated the eight numbered install steps and then stopped descending — Troubleshooting's
  six symptom headings, the section you actually need at 2 a.m., were absent from the map. The
  replacement is mechanical: every H2 and H3 in document order, GitHub-slug anchors, and an inline
  HTML comment recording the descent rule so future edits extend rather than re-litigate depth.
- Generated by a fence-aware heading walk, not by hand. All 33 pre-existing anchors are preserved
  verbatim (one label gained its heading's full `(operator walkthrough)` tail; its anchor was
  already correct); a post-edit validator proves every TOC anchor resolves to a live heading and
  every H2/H3 appears exactly once.

### Docs — the shipped systemd unit's Documentation= pointed at a dead domain (review hub__writer, HUB-m32, 2026-11-04)

- README and `scripts/install.sh` both shipped `Documentation=https://docs.phlix.media` in the
  `[Unit]` section — a host that does not resolve, from the same placeholder family the
  `HUB_PUBLIC_DOMAIN` default is made of. Replaced with `https://detain.github.io/phlix-docs`
  (live-verified 200). `bash -n` clean; no test or gate reads the replaced lines.

### Docs — the eight untagged code fences got language tags (review hub__writer, HUB-m31, 2026-11-04)

- `docs/websockets.md` (the 4/1/2/N frame-layout diagram plus five copy-paste `ws://` endpoint
  fences), `docs/ui-asset-rebuild.md` (the asset-flow diagram) and the README project-structure
  tree were bare ``` fences — losing highlighting and the copy affordance on the rendered page,
  and letting proportional-font renderers misalign the ASCII diagrams. All eight now ```text;
  zero content touched.

### Docs — the chain's tail disclosure gap recorded: 7de89021 and d667a20b (review hub__asphp R3, minor F-R3-5, 2026-11-04)

- The chain's own disclosure standard (35a9e440, retroactively recording
  8feedd50's missing entry under the 256f8ab4 bless-forward-fix precedent)
  was re-broken by the chain's tail: both commits landed with subject-only
  bodies and no CHANGELOG entry. Recorded here, prepended — history stays
  verbatim:
- `7de89021` (prose-only, forgivable class): the register truth pass —
  class-header item 5 now states the validate-then-charge law and the
  FrameBudgetTest wiring-pin comment re-anchors (rescue Minor 3's
  register-prose cure).
- `d667a20b` (behavioral-class forward-fix, zero body): +5 lines in
  `FederationWorker::onWebSocketConnect` — `$clientIp` initialised to `''`
  before the connect gate's try, silencing psalm's
  `PossiblyUndefinedVariable` across the catch boundary. Semantically
  inert (a non-null `$state` proves the resolve+hit pair ran, and that
  assignment precedes every read), but it is src/ and the permanent record
  was one step behind the code.

### Fixed — immediate rejection arm contained: symmetric close() throw-safety inside WebSocketCloseFrame::reject (review hub__asphp R3, minor F-R3-4)

- 36cd1f1a wrapped the DEFERRED rejection arm ("a close() that throws
  there would escape the arm and take the whole worker down") but left the
  POST-handshake arm's identical `$connection->close($frame, true)` bare —
  and that is the arm the frame-budget rejection actually reaches
  (FederationWorker::onMessage calls `reject()` OUTSIDE its dispatch try).
  The lane's own test corpus mirrored the asymmetry: the deferred arm had
  a throwing-close pin; the immediate arm never threw in any test.
- Cure: the immediate arm gets the same try/log/swallow containment —
  one attributed error line (`rejection close failed — contained`, code +
  reason), worker survives. The method docblock now states the law for
  both arms.
- Pin: `WebSocketCloseFrameTest::testImmediateRejectionArmContainsAThrowingClose`
  — red-first, measured at the parent (the planted `RuntimeException`
  escaped `reject()` verbatim; PHPUnit error, stack printed); suite OK
  8 tests/22 assertions (+1 test) post-cure. psalm both corpora, phpcs
  both standards, phpstan green on the changed files.

### Fixed — leaf-side frame-budget charge leg folded into the :8805 barrier (review hub__asphp R3, major F-R3-1)

- `FederationPeerManager::guardIncomingFrame()` ran `$limiter->hit()` BARE,
  outside the seam's own try — and the production caller (the leaf onMessage
  closure) is deliberately a bare route to the seam. A throwing limiter
  (`DbRateLimiter::hit` issues uncaught queries; a dead pool is the ordinary
  production shape) escaped into Workerman's callback funnel and took the
  count=1 :8805 worker down via `Worker::stopAll(250)` — dropping every
  other live leaf link. This was the third of the venue's three limiter
  sites and the only one the R2 survivor sweep left uncured and
  undisclosed (F-R3-1; the two master-side siblings landed at 36cd1f1a and
  142e5825).
- Cure mirrors the master-side frame gate verbatim: catch `Throwable`, one
  named containment line (`frame limiter threw — failing open (unlimited)`
  with peer id + reason), treat as unlimited, proceed. The guard's docblock
  now states the third fail-open arm.
- Pin: `FederationPeerManagerFrameBudgetTest::testThrowingFrameLimiterFailsOpenWithOneContainmentLine`
  — red-first, measured at the parent: the `RuntimeException` escaped
  `FederationPeerManager.php:1222` verbatim (PHPUnit error, stack printed);
  post-cure the suite is OK 11 tests/37 assertions (+1/+5), the pin asserts
  fail-open verdict, exactly one containment line, link intact, no ladder
  armed. No bless row owed (pre-existing file row); psalm both corpora and
  phpcs both standards green on the changed files.

### Fixed — psalm (tests) red since 42693425 cured: the frame-budget recorder is a named fixture (review hub__asphp R3, major F-R3-3)

- The CI "Psalm (tests)" job had been RED on every hub push since
  42693425: `FederationPeerManagerFrameBudgetTest::recordingLimiter()`
  returned its inline anonymous class through an intersection `@return`
  (`RateLimiterInterface&object{hits: list<string>}`) that psalm cannot
  infer — InvalidReturnType + InvalidReturnStatement (psalm.dev/011/128).
  Measured red at the tip in the docker psalm venue (`--config=psalm-tests.xml`,
  CI's command; the venue image lacks swoole, so three untouched files emit
  known Swoole-absence noise — unrelated to this finding); origin-attributed
  at jobs 126431972384 (42693425),
  126432374699 (a86aa2a6), 126432835997 (cb345a84), 126433109137
  (fe7be52b), 126434445854 (36cd1f1a).
- Cure: the double is hoisted verbatim (window numbers included) into
  `tests/Support/Federation/RecordingFrameBudgetLimiter.php` — a named
  class implementing `RateLimiterInterface` with a typed public
  `list<string> $hits`, no intersection needed (S306's own hoist law:
  PSR-12 allows one class per file). Zero production behavior change;
  the suite's 10 pins pass unchanged. `tests/Support/RecordingRateLimiter`
  was deliberately NOT reused — its 4/900 login-window numbers would
  silently re-shape this suite's fixture narrative. No bless row owed:
  the ParallelTestRunner fail-loud law covers `*Test.php` files only,
  and the touched test file's row already exists.

### Fixed — error-code census rotated for the chain's own extractions (review hub__asphp R3, major F-R3-2)

- Hub master CI had been RED on every push since cb345a84: the
  `CODE_RIDING_VARIABLE_SITES` census in
  `tests/Unit/Contracts/ErrorCodesContractTest.php` still registered
  `Federation/FederationPeerManager.php::establishConnection` after
  cb345a84 moved the Workerman onError arm body into `handleLeafError`,
  and 36cd1f1a's `'code' => $code` log line added a new code-riding site
  in `Relay/WebSocketCloseFrame::reject` that was never enumerated — the
  registry was not rotated in the same commits as the extractions.
- Cure as the gate instructs: the stale key is renamed to
  `handleLeafError` carrying the same reason (numeric socket error, LOG
  only, never a wire body), and `reject` joins the excluded section
  (numeric WS close code in the contained rejection arm's LOG context;
  the wire frame is built by `bytes()`). Measured red at d667a20b — the
  drift message's Added/Removed sets verbatim — green after the
  rotation; origin-attributed at cb345a84 job 126432836021, fe7be52b
  job 126433109351, 36cd1f1a job 126434445819.

### Fixed — third :8805 survivor-sweep site: frame-limiter gate made throw-safe (review hub__asphp R2, minor)

- `FederationWorker::onMessage()`'s per-peer frame budget ran
  `$limiter->hit()` in the bare pre-dispatch region — the S312 barrier
  contains the controller dispatch, not the gate above it — so an
  exploding limiter backend threw through the count=1 resident worker
  (the same stopAll class as the two sites cured before it). The gate
  now wraps the probe: one named error line (`frame limiter threw —
  failing open (unlimited)`) and the frame still dispatches — fully
  symmetric with the connect gate.
- Pin: `FederationWorkerRateLimitTest::testFrameLimiterThrowingOnHitFailsOpenToDispatch`
  (red-first: measured the throwable escaping `FederationWorker.php:591`
  pre-cure; the controller's own `Missing frame type` refusal is the
  reached-dispatch marker). The connect leg's fixture refactored onto
  the shared `explodingLimiter()` helper.

### Fixed — survivor-sweep residue: rejection arm and connect throttle made throw-safe (review hub__asphp R2, minor)

- `WebSocketCloseFrame::reject()`'s pre-handshake deferred arm closed bare:
  a throwing `close()` inside that event-loop arm (socket already dead
  mid-teardown) escaped Workerman's callback funnel and took the resident
  federation worker down. The arm now contains it — one attributed error
  line (`rejection arm close failed — contained`, code + reason), then
  swallows.
- `FederationWorker::onWebSocketConnect()`'s connect throttle ran its
  proxy-resolve + `hit()` UNGUARDED while its comment claimed fail-open;
  only limiter RESOLUTION was caught. A throwing limiter backend (an
  exploding cache probe) killed the connect path instead of degrading it.
  The gate now wraps both calls: a throw becomes one named error line
  (`connect limiter threw — failing open (unlimited)`) and the connect
  falls through to DB validation — unlimited but alive. The claim is now
  literally true for both failure arms.
- Pins: `WebSocketCloseFrameTest::testDeferredRejectionArmContainsAThrowingClose`
  and `FederationWorkerRateLimitTest::testConnectLimiterThrowingOnHitFailsOpenToValidation`
  (red-first: both measured the escaping throwable pre-cure).

### Fixed — the invite-link 201 echoes the effective fields (review hub__webux, HUB-m29, 2026-11-05)

- `createInviteLink()` coerced silently: `max_uses` fell to 1 unless
  numeric, `expires_in` to "never" unless a positive number,
  `permission` passed ANY non-empty string through, blank
  `library_id` became null — but the 201 only carried
  `{url, token, expires_at, id}`, so the inviter could not see what
  had actually been created.
- The 201 body now ALSO echoes `permission`, `max_uses` and
  `library_id` — read from the created MODEL (the same source the
  list endpoint serves), making the echo server-side truth rather
  than a request parrot. Wire-ADDITIVE keys; openapi pre-flight:
  the `InviteLink` schema already declared `additionalProperties:
  true`, and it gained honest `permission`/`library_id` property
  rows this time. `OpenApiSpecMatchesRouterTest` and redocly lint
  (38 pre-existing warnings, count unchanged) verified green.
- Tests: the 201-success pin gained the effective-field asserts, and
  `testCreateInviteLinkEchoesCoercedEffectiveValues` drives the typo
  shapes (`max_uses: "two"`, `expires_in: 0`, `permission:
  "godmode"`) with a handler double asserting the NORMALIZED
  arguments it receives — the visible-passthrough of `godmode` is
  now the documented, shown behavior instead of a silent one.

### Fixed — leaf close/error arms re-check the connection identity (review hub__asphp, R2 Major, 2026-11-04)

- The finding: the message/handshake legs compare the event's socket by
  identity; the leaf link's `onClose`/`onError` arms did not. Acting on a
  late event from a SUPERSEDED socket ran `scheduleReconnect()`, whose
  cleanup closes whatever occupies the slot — a stale event therefore tore
  down the live successor link (cross-generation teardown).
- Cure: both arms are now bare routes to identity-guarded handlers
  `handleLeafClose()`/`handleLeafError()` — `$conn !== masterConnection`
  refuses the event with one attributed stale line and touches nothing;
  live events keep the historical posture (ladder, warning with code +
  reason) under the same backstop catch. Corollary law moved with it: the
  budget drop in `guardIncomingFrame()` clears the slot BEFORE closing, so
  its teardown is exactly the shape the guards refuse — the drop now arms
  its OWN ladder explicitly (the historical destroy()-side-effect re-arm
  would have stranded the link under the new guards); the null-slot shape
  stays side-effect-free (pinned).
- Pins (red-measured at the pre-cure tip: 4 errors, methods absent):
  stale-close refused / successor survives, live-close still hands the
  capped ladder (5 s head), stale-error refused payload-free, live-error
  logs attributed + arms once. Barrier source pin rotated to assert the
  guard AND the catch at the handler seat; the frame-budget suite's
  production-faithful fake now drives the real handler refusal and measures
  the guard's self-arm.

### Fixed — the 429 auth envelope gains its human sentence (review hub__enduser, HUB-m13, 2026-11-05)

- `AuthController::rateLimited()` was the one failure frame in the class
  that skipped the house `errorFrame()` law — the body was a bare
  `{error, code}` with no `message`, so a throttled human saw a machine
  token. The frame now carries `'Too many attempts — try again in N
  seconds.'` with N equal to the `Retry-After` header (pinned as an
  equality on both the login and register legs, so header and sentence
  can never drift apart).
- Wire-ADDITIVE: status, `Retry-After` and `code: rate_limited` still
  match the central `Application::rateLimitResponse()` mapping (the
  docblock now names the exact match set instead of a blanket claim);
  the `message` key is already legal under the openapi `Error` schema's
  declared legacy-mirror field. No new codes, no consumer breakage.

### Fixed — the leaf link's frame budget charges only protocol-shaped frames (review hub__asphp, R2 Major, 2026-11-04)

- The finding: `handleInboundLeafFrame()` armed the shared per-peer limiter
  BEFORE any shape validation, so a burst of malformed junk from a hostile
  master-side peer spent the victim's own budget down to the drop — the
  link-teardown penalty for flood was applied by the flood itself
  (DoS amplification against a healthy verified link).
- Cure: validate-then-charge. A new non-consuming shape gate
  (`isProtocolShapedFrame()`) sits first in the seam — text frames must
  decode (depth parity with the dispatcher) to an array carrying a string
  `type`, binary frames must satisfy the envelope head law (`0x00` big-endian
  sequence head, minimum 7 bytes) — and malformed frames are dropped FREE:
  no hit, no log amp, link survives. The stateful `FrameDecoder` is
  deliberately never probed (a probe consumes the bytes it screens), so
  post-gate binary frames keep charge-before-decode, honestly bounded: their
  malformed leg recycles the link on the first offense.
- Pins (red-measured at `8feedd50`: the 4-frame junk burst charged 4 hits):
  burst-leaves-budget-untouched incl. the well-formed-after-burst pays-one
  conviction, and the boundary pin that an unknown-TYPE frame is
  shape-well-formed and charged (dispatchability is not shape). Wiring-pin
  law labels rotated in the same commit.

### Fixed — federation hint prose stops advertising controls the SPA does not have (review xrepo__hub-ui, Major 1, 2026-11-04)

- The hub federation page hint closed with "A hub-config save / peer
  relay toggle still dials immediately" — but the SPA exposes no
  hub-config form and no per-peer relay toggle anywhere (verified at ui
  tip 2b0a8ea9: zero callers of either PUT). The endpoints are real and
  the immediate-dial law is true, so the sentence was reworded to say
  what is actually shippable: the re-dial triggers exist today only as
  admin-gated API endpoints (`PUT /api/v1/me/federation/hub-config`,
  `PUT /api/v1/me/federation/peers/:id/relay`) and the page wires no
  control to them. Copy + bundle only; zero behavior change — the
  park-at-cap sentences above are current post 229d3d1 and untouched.
- Bundle: `public/assets/app/` regenerated (clean build ×2, aggregate
  md5 `ac2c315dac77be6d04fc699a48333ff4`; the rotated hash set carries
  the string into the main chunk). vue-tsc runs inside `npm run build`;
  web-ui node suite 152/152.

### Fixed — deadlock retries decide on wire codes, not English text (review hub__srphp, HUB-m56, 2026-11-05)

- `ServerReaper`'s three sweeps each carried a verbatim copy of the same
  retry ladder, and every copy gated retry-vs-abort on
  `strpos($e->getMessage(), 'Deadlock')`. MySQL renders error 1213 in the
  CONNECTION's language (`lc_messages`), so a hub talking to a non-English
  server silently lost every deadlock retry and threw at the caller. One
  shared `runWithDeadlockRetry(callable, label)` now drives all three,
  deciding on `isDeadlockError()`: driver errno 1213 in
  `PDOException::errorInfo`, or SQLSTATE 40001 as the exception code.
  Message text is consulted nowhere; ladder semantics are unchanged
  (3 attempts, 50 ms x attempt backoff, the `attempt`/`max_retries`
  debug context keys — the latter now pinned).
- Tests: the two hand-rolled-PDOException heartbeat fixtures (empty
  `errorInfo`, code 0) reddened exactly under the typed discriminator —
  the rethrow one had been passing vacuously at the old fixture and now
  counts its 3 ladder attempts — and were rotated to the realistic
  pdo_mysql shape. Gained: an SQLSTATE-only arm pin, a prose-only-must-
  NOT-retry teeth pin (the mutation that re-adds the substring check
  reddens exactly those two), an audit-sweep shared-ladder pin, and the
  debug-line context pin. The federation-sweep leg re-ran GREEN against
  a REAL MySQL deadlock on a scratch schema (integration gate).

### Fixed — the putSettings docblock's consumer claims are now the truth (review xrepo__hub-ui Major 2, 2026-11-04)

- `HubSettingsController::putSettings()` documented itself as consumed by
  "the shared @phlix/ui admin Settings page" with a coordinate cite
  `phlix-ui/src/pages/admin/SettingsPage.vue:288-291`. Half was always false
  and the half that was true had rotted: at the ui pin the cited lines are
  `restartPendingKeys` code, and the shipped page speaks
  `/api/v1/admin/settings` — the mirror `registerAdminSettingsRoutes()` runs
  (same handler, same auth + admin gate). The page DOES read the `errors`
  map (verified at ui tip `2b0a8ea9`): `e.body.errors` lands in `fieldErrors`
  (400 arm) and `envelope.errors` in `describeSaveRejection()` (422 arm) —
  now cited by symbol, never by line again (the `d1be13f8` re-anchor law).
  The "SSR consumer reads only `success`" sentence is gone; the grep census at
  tip finds no such consumer anywhere (and the sentence was born in `e2b384b8`
  — the mirror commit whose own comment tells the opposite story). The
  `/me/hub-settings` alias itself is stated for what it
  is: admin-gated API surface with no shipped page, kept deliberately.
- The same drifted `SettingsPage.vue:288-291` coordinate inside
  `AdminSettingsRoutesTest`'s errors-map test docblock carries the same
  symbol-cite treatment. Comments only — zero behavior lines, zero wire
  change; the 400/`errors` envelope the mirror serves stays byte-identical.

### Docs — the Psalm red window 969ccaff..9da6bd1f named in the permanent record (review hub__asphp chain round-2, I-R2-1, 2026-11-04)

- Disclosure the chain left unnamed: `969ccaff` landed the two
  `$connection->websocketType = BINARY_TYPE_ARRAYBUFFER` pins (leaf dial in
  `FederationPeerManager::establishConnection()`, master arm in
  `FederationRelayController::onConnect()`) and left the Psalm job RED — the
  vendored Workerman exposes `$websocketType` as a magic property Psalm does
  not resolve on the pinned version. Sole red across exactly one window:
  run 41783731735 at `969ccaff` and run 41784551218 at `9da6bd1f`, each 2 ×
  `UndefinedPropertyAssignment` (psalm.dev/038) at
  `src/Federation/FederationPeerManager.php:1315` and
  `src/Http/Controllers/FederationRelayController.php:89`.
- `8feedd50` closes it annotation-only — the full diff is three
  `@psalm-suppress UndefinedPropertyAssignment` lines plus two explanatory
  comments, zero behavior lines. The assignments are load-bearing wire law
  (the BINARY opcode pins) and the property genuinely exists on the vendor
  class; the analyzer just cannot see it. CI 41785197172 at that tip is
  12/12 green, Psalm among them.
- `8feedd50` itself carried an empty commit body and no CHANGELOG entry;
  this entry is the retroactive record the `256f8ab4` bless-forward-fix
  disclosure standard asks for. Attestation:
  `.reviews/2026-11-03/REVIEW-HUB-M89-R2.md` C4 (psalm state) + C5 (origin
  CI job-list reads).

### Fixed — federation leaf-link callbacks carry the S312 exception barrier (review hub__asphp, R1 Major, 2026-11-04)

- The fourth arm of the dispatch-barrier finding: the LEAF legs installed by
  `FederationPeerManager::establishConnection()` were bare at tip — a throwing
  DB read under `hub_hello_ack` fan-out, a failing hello send, a heartbeat
  tick or an ack-timeout trip ran `Worker::stopAll(250)` through the count=1
  :8805 process. 69560af7 armed the master-side surfaces; this cures the leaf
  side and says so out loud (review Minor: no silent deferrals).
- Cure mirrors the worker idiom: inbound frames route through the new guarded
  seam `handleInboundLeafFrame()` (budget first — the drop-before-parse law
  moves into the seam, frame-budget source pin rotated accordingly), every
  loop-adjacent callback (hello send, close, error, ack tick, heartbeat tick)
  carries a Throwable catch, and containment is LINK-scoped: one attributed
  error line (message AND exception class) + `containLeafCallback()` driving
  the identity-safe `closeLinkAndReschedule()` teardown into the capped
  ladder. The close/error catches are a disclosed backstop — their callee is
  self-contained under current wiring, so their teeth are the source-shape pin.
- Review Info items landed together: containment lines now log the exception
  CLASS everywhere (worker sites included), and the barrier suite gained an
  Error-class vector pin plus a second-peer liveness pin.
- Tests: `FederationLeafLinkBarrierTest` (5, red-first at tip 3E/2F measured);
  `FederationWorkerExceptionBarrierTest` gained the Error/second-peer leg;
  duration cache blessed for the new file.

### Fixed — federation frames left the wire on the TEXT opcode; BINARY pinned at both link seams (review hub__asphp, Major M-B, 2026-11-04)
- `FederationWorker` (:8805) sends every relay envelope through the vendored
  Websocket protocol, which defaults `$connection->websocketType` to
  `BINARY_TYPE_BLOB` (0x81, TEXT). DATA payloads routinely embed frame-length
  bytes >= 0x80 that are not valid UTF-8, so a strict RFC 6455 peer fails text
  frames carrying them — the estate tolerated it only because both endpoints
  parse by content, not opcode. The H-5 envelope law already declares BINARY.
- Cure: pin `BINARY_TYPE_ARRAYBUFFER` (0x82) once per connection at the two
  construction/registration seams — `FederationRelayController::onConnect()`
  (master side; every later send reuses that object) and
  `FederationPeerManager::establishConnection()` (leaf side; set immediately
  after the sole `new AsyncTcpConnection` site, before any callback or
  connect). Raw handshake sends bypass the encoder, and the vendor only
  `??=`-defaults the type post-handshake, so a pre-set pin survives every
  subsequent framed send (JSON handshakes ride 0x82 as RFC-valid binary).
- The master pin sits behind an `instanceof TcpConnection` guard that throws
  loudly otherwise — the worker's connect-arm barrier turns that fail-loud
  into a clean refused connection, never a silent TEXT link.
- `tests/Unit/Federation/FederationBinaryOpcodeTest.php` (new, blessed into
  `scripts/parallel/test-durations.json`): full-upgrade master flow asserted
  through real `Websocket::encode` bytes (first byte 0x82, invalid-UTF-8
  payload), a repeat-encode vendor-semantics proof, the leaf dial asserted on
  the REAL `establishConnection` construction (Select loop, 127.0.0.1:1,
  destroy teardown), and a source scan pinning exactly two opcode
  assignments, both `BINARY_TYPE_ARRAYBUFFER`, one per named seam.
  Measured red at tip: 3 conviction legs fail, the semantics leg is green by
  design; a `& 0x0F` masking mistake was caught during red-first verification
  (0x82 & 0x0F == 2) before shipping.

### Fixed — SPA shell bootstrap injection fails loud when the <head> anchor is missing (review hub__fedev, Minor, 2026-11-04)
- `shell()` stamped the nonce'd `window.__PHLIX__` block with
  `preg_replace('/<head>/i', ..., 1) ?? $html` — a preg error (null) and a
  zero-count (an index.html whose `<head>` carries attributes, or has none
  at all) both fell through SILENTLY: the SPA booted on guessed defaults,
  the validated wsUrl/wsPath seam vanished, and no operator signal fired —
  against the fail-loud posture of every other broken-build branch in the
  same method.
- The replacement count is now an asserted out-param: anything other than
  exactly one injection routes through the shared `unavailable()` 503 path
  with the cause logged. Four tests added: the two fail-loud arms measured
  RED at the parent (200 + no bootstrap), plus shape pins — a bare
  `<HEAD>` still injects (the literal replacement normalizes the tag to
  lowercase; pinned as intentional), and a doubly-`<head>` shell injects
  exactly once.

### Fixed — HubSettingsRepository consumer cites re-anchored to drift-proof symbols (review hub__ipd + hub__docmaint, Minor, 2026-11-04)
- The admission-rules block mandated `file:line` cites for each allow-listed
  key while its own cites had rotted: `src/Metrics/MetricsFlushService.php`
  named a path that does not exist (the file lives at
  `src/Stats/Metrics/MetricsFlushService.php`), and the JWT/signup consumer
  coordinates (`JwtHandler.php:264`, `AuthManager.php:236`/`:269`,
  `AuthServicesProvider.php:113`/`:231`) each sat off their targets at tip —
  `:231` landed on an unrelated DI parameter line entirely.
- Rule 1 now mandates name-anchored `File::method()` cites; the drifted
  comments were rewritten to the resolver factories by name
  (`AuthServicesProvider::makeTtlResolver()` /
  `makeSignupsDisabledResolver()`), the wrong path was corrected, and the
  stale `EnrollmentJwtService.php:98` line-number tail was dropped.
  Comments-only change: zero behavior moved, and no test pinned the old
  literals (grep at tip).

### Fixed — exception barrier on the :8805 federation dispatch path keeps the count=1 worker alive (review hub__asphp, Major M-A, 2026-11-04)
- The federation worker runs `count=1` and its doctrine (S312/M-HUB-03,
  MaintenanceWorker class header) is that ANY Throwable escaping a Workerman
  callback takes `Worker::stopAll(250)` through the process. Three dispatch
  sites still called DB-touching code unwrapped: the WS-message dispatch (a
  throwing `federation_peers` read inside `handleHubHello` escaped the
  controller straight into the event loop), the WS-close dispatch (same via
  `handleConnectionClosed`, which additionally leaked the controller's static
  connection/decoder maps because its `unset` sat after the throwing call),
  and the Channel-bridge subscription (leaf verbs run
  `connectToMaster`/`pushLibraryShare` live work with nothing between them
  and the broker callback). Each was a silent crash-loop that dropped every
  live leaf link.
- Cure: `FederationWorker::onMessage`/`onClose` wrap the controller dispatch
  in a `Throwable` barrier — one RELAY error line (hub id, direction, error),
  the poisoned socket refused with `handler_error` on the message path, the
  process kept alive. The controller's `onClose` cleanup moved into a
  `finally` so the map invariants hold even through the rethrown-to-the-barrier
  path. The broker now subscribes a named barrier,
  `FederationWorker::onPushCommand()`, which contains the command, logs, and
  publishes NO reply — the malformed-command doctrine: the bridge degrades to
  a measured false on its own timeout rather than being handed a verdict
  nobody executed.
- `tests/Unit/Relay/FederationWorkerExceptionBarrierTest.php` (4 tests):
  contained throw + exactly one named error line + liveness (dispatch keeps
  reaching the controller after the storm), statics cleared through the
  throwing close, zero published replies on the leaf-verb throw, and a
  source-shape pin so the subscription can never be re-swapped to the raw
  `$dispatcher->onCommand(...)` callable. Measured red at tip: the probe
  exceptions escaped `onMessage`/`onClose` verbatim, the barrier method did
  not exist, and the source pin had nothing to find.

### Fixed — "Major N" marker form glossed + a help-channel pointer (review hub__newcomer, Minor, 2026-11-04)
- The campaign-markers glossary listed the `S261`/`R-HUB-13`-style forms
  but skipped the bare severity-number form the docs actually use
  ("Major 38", "Major 8", "Major 15"). The glossary now names the form
  and its disposition rule — the sentence citing one states cured/
  retired right there, so a reader never wonders if it gates behavior.
- The README carried no "where do I file this" pointer anywhere for a
  self-host-only product. A `### Getting help` closer under
  *Troubleshooting* now names the issue tracker as the sole channel —
  `###` under an existing `##` heading, so the `##`-depth TOC stays
  exact.

### Fixed — HUB_PUBLIC_DOMAIN row states the placeholder-default consequence (review hub__newcomer, Minor, 2026-11-04)
- The env table advertised the `phlix.media` default with three words of
  prose while the introduction disclaims any vendor-run public instance.
  An operator who never sets the var gets `<label>.phlix.media` access
  URLs — `config/server.php` defaults `public_domain` to it and
  `ServerManageController`/`ServerDetailController` build user-visible
  addresses from that value — pointing at a domain they do not control.
  The row now carries the consequence and the required action.

### Fixed — migrator cite role labels swapped to truth (review hub__docmaint, Minor, 2026-11-04)
- The wave-1 entry below records the re-anchored install.sh cites as `:1449`
  (first install) and `:1865` (update); opening `scripts/install.sh` shows the
  two labels were backwards — `:1449` sits inside `do_update()` (the UPDATE
  path), while `:1865` is the section-5 migrator call in the main
  FIRST-INSTALL flow. The README now reads `:1449` (update) and `:1865` (first
  install). Forward correction: the mislabeled entry stands verbatim per the
  append-only history rule.

### Fixed — hub minors wave-1: three README docs-hygiene cures (review hub__docmaint, hub__newcomer, Minor, 2026-11-04)
- `server.relay.reconnect_drain_grace_seconds` was the one store key of the
  18-key `HubSettingsRepository::ALLOWED_KEYS` census invisible in the README:
  the `HUB_RELAY_RECONNECT_DRAIN_GRACE` env row gained its "Live twin:"
  sentence and the Settings toggles table gained its row (live, clamped
  0–300, read per displacement by `TunnelManager`). [337d7bfe]
- The production-install migration step cited the installer's migrator call
  at `scripts/install.sh:1836` — a line inside the generated env-file heredoc.
  Re-anchored to the two real calls at the current tip: `:1449` (first
  install) and `:1865` (update). [30353726]
- The development quick start ran `scripts/run-migrations.php` against a
  database it never created (the migrator builds tables, not the schema), so
  the first copy-pasted command on a clean machine died on
  `Unknown database 'phlix_hub'`. One `sudo mysql` line now creates the
  database and the `phlix_hub@127.0.0.1` user with the same least-privilege
  grants as the production path. [37f6a9c0]

### Fixed — psalm-clean leaf-push payload types (review hub__asphp C5 round-1, Major, 2026-11-04)
- `FederationPushDispatcher::pushLeafOffer()`/`pushLeafRevocation()` declared
  their decoded request body `array<array-key, mixed>` while passing it to
  `self::field()` — declared `array<string, mixed>` — a deterministic
  `MixedArgumentTypeCoercion` red on the CI Psalm gate (5 errors, run
  41777833912). The docblocks now carry `array<string, mixed>`, the decode
  boundary asserts it exactly where `is_array()` has narrowed it — the file's
  own idiom — and every key still re-narrows through `field()`, never
  trusted. Zero behavior change.

### Fixed — leaf federation link lifecycle owned by the :8805 worker (review hub__asphp, Critical, 2026-11-04)
- **Defect:** every leaf-role federation intent ran inside the HTTP worker
  against a `FederationPeerManager` that could not own the link: admin
  connect/disconnect dialed or closed an HTTP-process socket (a rogue second
  `AsyncTcpConnection` sharing the hub identity — the master's hubId-keyed
  registration then EVICTS the legitimate :8805 link and the two processes'
  reconnect ladders ping-pong forever), disconnect answered success while the
  worker's real link and ladder survived untouched, and leaf up-pushes
  (`createOutgoingShare`/`revokeOutgoingShare`) returned silently on the
  HTTP instance's always-null `masterConnection` — offers vanished with no
  log, no counter, and (unlike the master side) no hello-time replay.
- **Cure (one boundary, already-proven machinery):** leaf intents now cross
  from HTTP to the :8805 federation worker over the SAME Channel broker the
  master-side pushes use. Four new `FederationPushProtocol` leaf verbs
  (`leaf_connect`, `leaf_disconnect`, `leaf_share_offer`,
  `leaf_share_revocation`, addressed with `leaf_hub_id: ''` — no new event,
  table or wire codes) ride `FederationPushBridge::dispatchLeaf()`; the
  container-identical `FederationPushDispatcher` executes them against the
  worker's own claimed `FederationPeerManager` and answers a measured
  `delivered` verdict. Ownership is structural:
  `FederationPeerManager::bootstrapFromWorker()` is the sole claim of
  `leafLinkOwned`, and the lifecycle doors
  (`connectToMaster`/`disconnectFromMaster`) plus the push methods refuse
  LOUD (RELAY error naming the cure, counted via
  `getRefusedUnownedCalls()`/`getRefusedOutboundPushes()`, zero DB reads,
  zero sockets) for any non-owner. Pushes additionally refuse when no live
  link exists or the H-4 channel is unverified, and the leaf now replays its
  active outgoing shares the moment a handshake verifies — the symmetric
  convergence the master's `pushLibrarySharesToLeaf` always had (idempotent
  via the repository's ON DUPLICATE KEY upsert; fail-soft by law: a replay
  throw never takes the fresh link down). `FederationController` holds no
  `FederationPeerManager` any more (structural law pin in the wiring guard)
  and is request-only; response wire shapes are byte-identical.
- **Tests:** `FederationLeafLinkOwnershipTest` (23 cases: non-owner refusals
  touch nothing, boot is the sole claim, owner double-connect cannot spawn a
  second socket, bridge legs round-trip connect-arm/disconnect-dead/push
  verdicts, envelope law for both families, batched replay + fail-soft);
  the controller/guard/manager/round-trip/wiring families rotated to the new
  law (disclosed: send-verdict push fixtures now carry the verified stamp —
  the old ones exercised a gate the cure retired). Durations cache re-blessed
  from the serial Unit run; full Unit 5371 tests green except three
  PRE-EXISTING `RelayProxyBridgeTest` host reds (ext-swoole absent on this
  machine; master fails identically standalone — CI installs swoole).

### Fixed — docs truth: rate-limit env denial vs live seams, stale watch-party seam carve-out, two torn tables (reviews hub__docmaint, hub__newcomer, hub__enduser, hub__writer, 2026-11-04)
- **Defect:** the troubleshooting prose denied the very dials the configuration
  reference documents: the 429 section ("There are no
  `PHLIX_HUB_RATELIMIT_*` env knobs (a doc fiction retired in Major 8)") and
  the Settings-toggle row ("env overrides for these knobs do NOT exist")
  over-generalized Major 8's scoped correction — `config/server.php` reads
  fifteen boot-time `PHLIX_HUB_RATELIMIT_*` seams (fourteen of the sixteen
  limiter profiles plus the shared `cap`); only the two fabricated ones
  (`client_relay_token`, `client_request_create`) are literal-only. The
  Watch Party caveat still recited the Major 38 carve-out ("page always
  dials `hostname:8804` regardless of that seam") although the cure shipped
  at this repo's pin: `web-ui/`'s `buildRelayUrl` (source and the shipped
  `index-*.js` chunk both carry it) consults `window.__PHLIX__.wsUrl`/
  `wsPath` seam-first before the same-origin `:8804` fallback — TLS-hub
  operators were steered away from a page that works. Two load-bearing
  tables rendered broken on unescaped in-cell pipes: the `HUB_JWT_SECRET`
  row of the Auth table (`` `dev|local` `` split its 3-column row into 4)
  and the `admin_delegation` row of `docs/websockets.md`'s "Sync payloads"
  table (`"grant"|"revoke"` split its 4-column row into 5), tearing the
  grid for every row beneath.
- **Cure (docs + config comment, zero behavior change):** the 429 and
  toggle-table prose now state the M8 scope truthfully (env defaults are the
  config-file layer, the `server.rate_limit` store blob merges over them and
  still requires the restart; fourteen profiles plus `cap` are env-settable),
  mirrored in the `config/server.php` rate-limit docblock; the Watch Party
  section states the shipped seam law and closes Major 38; both table cells
  escape their pipes (`dev\|local`, `"grant"\|"revoke"`), restoring the
  column grid.

### Fixed — installer usage examples drop the fabricated v0.2.0 tag pin; branch-or-tag wording parity (review hub__newcomer major, 2026-11-04)
- **Defect:** the `--help` usage heredoc in `scripts/install.sh` still
  counseled `--update --branch v0.2.0 -y` — a tag that has never existed on
  origin. The previous cure swept the README's stale-pin advice but not the
  script's own examples, leaving the same trap where an operator following
  the README looks next. With `set -euo pipefail`, the depth-1 fetch fails
  loudly on "couldn't find remote ref v0.2.0" — bad counsel, broken command.
- **Cure (docs-only):** the example now uses `--branch master`, with a
  comment mirroring the README rule — until a valid release tag is cut,
  `master` is the only sound value, and the lone `v*` tag (`v1.0.0`) is a
  stale pre-versioning-scheme relic. The `--branch` option line now reads
  "Git branch or tag name to install", matching the install-flags table.

### Fixed — README install pin advice: stale v1.0.0 tag trap (review hub__newcomer critical, 2026-11-04)
- **Defect:** the Quick Start told operators to pin "the published release tags
  ... with `--branch <vX.Y.Z>`" and the update example was `--branch v1.0.0`.
  `git ls-remote --tags origin` carries exactly one `v*` tag — `v1.0.0`
  (c3450faa, 2026-05-19) — a pre-versioning-scheme relic 834 commits behind
  master. The repo's real line is 0.x (`VERSION` / `Version::VERSION` 0.5.0;
  CHANGELOG releases 0.1.0–0.5.0, none ever tagged). Following the advice
  installed — or `--update` hard-reset an existing install back to — a state
  five and a half months stale, silently.
- **Cure (docs-only, no tag cut):** the README now states plainly that no
  usable release tag exists and `v1.0.0` must never be pinned; the audited-
  state path until real tags are cut is pinning the bootstrap script by
  full commit SHA (raw.githubusercontent.com serves any revision) and naming
  `master` for `--branch`; the update example uses `--branch master`. The
  Install-flags row documents that `--branch` resolves named refs only
  (install.sh runs `git reset --hard origin/<name>` — a raw SHA cannot work).
- **Out of scope here:** cutting the missing `v0.5.0`-or-later release tag is
  an owner decision; the README tells operators to switch to tag pins once it
  lands.

### Changed — web-ui re-pin @phlix/ui v0.99.13 -> v0.99.14 (tag-wave cascade C2-hub, 2026-11-04)
- **Pin + bundle ride one commit.** The tarball idiom (`web-ui/package.json`
  pins a GitHub archive URL) moves to `refs/tags/v0.99.14.tar.gz`; the
  `package-lock.json` delta is a surgical 7+/7− under the CI toolchain
  (node 24 + npm 11): root echo, the `@phlix/ui` node (version, resolved,
  integrity — the sha512 method was validated by reproducing the committed
  v0.99.13 integrity byte-for-byte from the live tarball, then applied to
  v0.99.14), its `@phlix/contracts` dependency echo `#v0.5.4` -> `#v0.5.5`,
  and the nested `@phlix/contracts` node (version + git resolved = the live
  tag peel `e2159816…`). `@phlix/syncplay` holds `#v0.1.6` (ui's own pin).
  `npm ci` under `NPM_CONFIG_USERCONFIG=/dev/null` is idempotent against the
  hand-edited lock (zero rewrite; the installed tree carries ui 0.99.14 +
  contracts 0.5.5 whose `dist/error-codes.json` md5 equals the vendored
  fixture).
- **Era currency (M-HUB-12, measured red).** `npm test` reddened exactly the
  two tripwire-gated coordinate sites (i18n/index.ts, HubPageHint.vue: 152
  tests, 150 pass, 2 fail); both plus the two ungated precedent coordinates
  (shareLiveness.ts, watchPartyWire.ts) rotated to v0.99.14 only after
  re-verifying each claim against the RESOLVED bytes: `safeHref` still at
  `dist/index.d.ts:218`, the hubRelay dial pair still at `:16`, the locale
  catalog exports still present, `PageHint` still runtime-barrel-only (the
  typed wrapper and its [tag-wave C2] follow-up stay). Suite then 152/152 —
  the era baseline moved 136 -> 152 tests since the v0.99.13 wave (phase-2
  additions, measured not assumed).
- **Served bundle regenerated deterministically.** `npm run build` (vue-tsc
  floor first) twice: aggregate md5 `8e8b4f5c294267def79c3038e7f5f35a`
  identical across builds (sorted-file md5 method); the committed tree moves
  101 renames + 34/34 add/delete pairs + 2 content-modifies (index.html,
  vite manifest), corpus count UNCHANGED at 198 tracked files / 96 JS chunks /
  99 manifest entries — no era count rotated because nothing measured moved.
  The regenerated bundle carries the v0.99.14 cohort end-to-end: the served
  chunks contain the new `not_found` locale row this release's PHP leg emits.
  The S253 gate compares this against a fresh CI build of the same lock.
- **S181 posture:** hub's own pin row goes CURRENT with this commit. The skew
  job grades every estate consumer's live pins — sibling re-pins land on
  their own lanes' clocks, so the job may still enumerate sibling STALE rows
  until the cascade wave closes.

### Changed — contracts v0.5.5 cascade: the R-HUB-W2-C1 completion (2026-11-04)
- **The two prose-only 404s speak the minted word.** `common.not_found` was
  registered RESERVED in `@phlix/contracts` v0.5.5 precisely for these sites;
  this leg lands the producers per the recorded mirror ruling — one human
  sentence co-mirrored in `error` and `message`, the machine word `not_found`
  in `code`, canonical key order (error, code, message). `Router::notFound()`
  keeps its shipped sentence verbatim and loses the banned HTTP phrase
  `Not Found`; the auth dispatcher's `default =>` arm (previously
  `['error' => 'Not Found']`, no `code`) now rides `AuthController::errorFrame`
  with the same sentence. No new wire vocabulary: every emitted literal is a
  registered code. Red-first proved: both law-pins
  (`RouterTest::testUnmatchedRouteEmitsTheUnifiedNotFoundEnvelope`,
  `AuthControllerTest::testInvokeUnknownPathReturns404` body leg) were run
  against the pre-flip producers and failed with exactly the envelope diffs
  above before flipping green.
- **Vendored registry re-vendored to v0.5.5.**
  `tests/fixtures/contracts/error-codes.json` is a byte copy of the tag's
  `dist/error-codes.json` (md5 `40c1da48…` → `5d1783a71a3c4e128b2021327cad3717`,
  204 → 205 codes, domains stay 37); disk-proven ordered insertion — removing
  `not_found` at index 118 reconstructs the old fixture exactly, every other
  position untouched. `error-codes.PIN` + the `CONTRACT_TAG` lockstep rotate to
  `v0.5.5` (measured red at `ErrorCodesContractTest:407`), the era staircase and
  floor prose re-pin to the measured figures, and
  `ErrorCodesOpenApiEnumContractTest` (measured red at :101 on the ordered
  whole-list) drives the single `not_found` insertion into `openapi.yaml`'s
  `Error.code` enum after `not_server_owner`, registry position preserved.
  `mcp-scopes.json` (`8c92c070…`) and the route-manifest figure
  (`91579683…` @ S280 survival token) are byte-untouched — the wave held both.
- **Stale-era prose truth pass (RESULT-named duties).** The two "registry md5
  40c1da48 frozen" claims (`ServerClaimController.php` state-oracle docblock,
  `ServerClaimOracleUniformityTest.php` header) re-word to the v0.5.5
  re-baseline (`5d1783a7…`) — the trio-distinctness law they carry is unchanged
  and now cites a live md5; the `openapi.yaml` enum description (v0.5.3: 204)
  and the Alexa law-test + enum-test tag literals rotate to v0.5.5/205.
  Historical "minted at v0.5.3" records stay verbatim — they are true provenance.

### Fixed — review Minor 3 (008 and 046 guard each object their ALTER creates, 2026-11-03)
- **Paired replay probes.** `008_subdomain_allocation.sql` and
  `046_federation_peer_leaf_hub_id.sql` each wrapped an ALTER adding a COLUMN *and*
  an INDEX / UNIQUE KEY behind a single `information_schema.COLUMNS` probe, so a
  replay facing a schema whose other half had gone missing was skipped by a guard that
  never looked at it — the probe's coverage was narrower than the statement's effect.
  Each half now carries its own block (`…_sql_column` on `COLUMNS`, `…_sql_index` on
  `STATISTICS`, the 034 idiom), column first, so the key probe can never add a key
  over a column that is not there. Fresh applies are untouched: both probes read 0 and
  both ALTERs run verbatim.
- **Two gates, no database touched.**
  `MigrationFileTest::testGuardedDdlProbesEveryObjectKindItCreates` is the corpus-wide
  rule: a guarded statement that adds both object kinds must probe both. It reads the
  whole migrations directory — 008/046 satisfy it now, 048/050 already did through
  their nested-CASE arms, and the column-only guards (007, 036) plus the index-only
  ones (034, 049, 051) are exempt by shape.
  `MigrationRunnerTest::testPairedGuardsExecuteAsTwoIndependentProbeBlocks` drives the
  real files through the runner's splitter with a recording connection and asserts the
  emitted shape: two independent guard blocks each carrying only its own DDL, column
  before index, and PREPARE/DEALLOCATE ×2 so nothing dangles on the shared connection.
  Splitter-only bugs (a `;` inside a string literal, a forgotten DEALLOCATE) surface
  nowhere else. Measured from red: the pre-cure single-guard file yields zero paired
  blocks, and a renamed probe reddens exactly its own dataset.
- **The live-DB replay leg stays CI-attested.**
  `tests/Integration/Migrations/MigrationRunnerIntegrationTest` (fresh apply, then a
  silent replay) runs it; this lane deliberately did not spin a scratch MySQL, because
  the estate's server lane is PHP-active on the shared database venue.

### Fixed — review Minor 2 (the SharedUi 503 diagnostic rides the estate logger, 2026-11-03)
- **Sink swap, same words.** `SharedUiController::unavailable()` wrote its per-cause
  503 diagnostic through bare `error_log()`, bypassing the per-handler level routing
  and the `HUB_LOG_DIR` / `HUB_LOG_LEVEL` seams the rest of the corpus respects (M40
  era). It is now `LoggerFactory::get(LogChannels::HTTP)->warning(...)`; the message
  text carries over unchanged apart from the ad-hoc `[phlix-hub]` tag, which the
  channel name replaces. `warning` is the level the failure deserves — it clears the
  `file` handler's default `info` threshold and stays out of `error.log`: a hub that
  cannot serve its own shell is broken, not an emergency.
- **The S467 capture venue moved with it.** `RuntimeNpmGuidanceStringsTest` had read
  the old sink with `ini_set('error_log', …)`; a Monolog handler resolves its path
  from the config the factory was initialised with, so the behavioural layer now
  drives a temp single-stream logger config through the new
  `tests/Support/TempLoggerCapture` trait — explicit capture/restore of the factory's
  process-global statics (level `debug`, so the capture sees every level), scratch
  removed on teardown. `SharedUiControllerCspTest` picks up the same capture because
  one of its cases drives the 503 branch; without it the un-initialised factory would
  `include ''` straight into a ValueError.
- **Teeth measured, not assumed.** Restoring the bare `error_log()` call reddens the
  four log-line laws (10 tests: 4 failures); the swap back to the logger returns
  10/10 green — the assertions read the artefact the process really writes.

### Fixed — review Minor 1 (restart's free-form 500 arms are now contract-documented, 2026-11-03)
- **`POST /api/v1/admin/restart` documented no 500 at all.** The operation answers
  failure with six free-form arms in a flat `{success:false,error,message}` envelope
  — `pid_file_not_found`, `pid_file_read_failed`, `invalid_pid`, `signal_send_failed`,
  `pid_identity_mismatch` (5391e44e), `restart_failed` — and none of them appeared in
  `openapi.yaml`. They stay outside the `@phlix/contracts` vocabulary deliberately: the
  registry is frozen, carries no code for this operation, so the envelope has no
  `code` key. The review's asymmetry was that callers could branch on HTTP 500 with no
  published list of why. The spec now carries a `500` response — a description
  enumerating every arm, and a closed schema requiring exactly
  `success`/`error`/`message`, with `code` stated absent rather than merely omitted.
- **The documentation is pinned both ways.** `HubRestartControllerTest` grew
  `testTheSpecDocumentsExactlyTheArmsTheRestartControllerEmits` (the arms read out of
  the controller's own source against the spec's bullets: an undocumented new arm, or
  a fossil arm left behind in the spec, reddens with the offender named) and
  `testTheSpecPinsTheRestartFiveHundredEnvelopeWithoutAWireCode`.
  `OpenApiSpecMatchesRouterTest` needed no rotation — it pins paths, methods and
  middleware, not response tables (measured: it stayed green over the new node).
  Redocly `2.30.5` lint stays exit 0 and no warning names the restart operation.

### Fixed — CI attestation (psalm corpus inherited reds cured, 2026-11-03)
- **All nine errors predate this lane.** The Psalm job has been red on hub
  master since `551b0df5` was pushed unattested (its CI run 41714152750 lists
  the same nine errors; the corpus was green at `96245a6d`). Docker
  `phlix-psalm-csf:8.4` reproduction confirms every site exists at the base
  tree, and the deferred-lane tip carries the identical set — so the cure
  lands here, fix-forward, exactly as the server estate did at `8e72825d`:
  - `Application.php`: the stream-producer is captured ONCE into
    `$streamProducer` so the null-check and the invocation inside its arm
    provably speak of the same value (`PossiblyNullFunctionCall` gone; no
    behavior change — the getter is a pure property read).
  - `Auth/UserRepository.php`: the compound `is_string || str_starts_with`
    guard split into two sequential single-condition throws — same exception,
    same message bytes for both arms; psalm narrows cleanly.
  - `Federation/FederationHubRepository.php`: `HUB_ROW_ID` gains its
    `const string` type (`MissingClassConstType`).
  - `Http/Controllers/FederationController.php`: the `!is_string($parts['scheme'])`
    arm dropped — by `parse_url`'s own contract the scheme is a string when
    set, so the arm was unrepresentable to both psalm and reality
    (`TypeDoesNotContainType`); the parse-failure and missing-scheme defensive
    arms stand.
  - `Http/Response.php`: `stream()` normalizes with a single
    `Closure::fromCallable($producer)` — it passes an existing `Closure`
    through by identity, so the `instanceof` fork was dead weight and its
    `callable` docblock claim was the contradiction psalm flagged
    (`DocblockTypeContradiction`).
  - `Hub/HeartbeatHandler.php`: `array_values()` on an already-list-typed
    collection dropped (`RedundantFunctionCall`).
  - `Requests/RequestNotification.php`: `NO_CHANNEL_NOTE` gains
    `const string` (value bytes unchanged; wrapped for the 120-col corpus).
  - `Stats/Metrics/MetricsFlushService.php`: the retention-resolver property
    docblock's `Closure(): int` signature deleted — plain `\Closure` is the
    honest stored shape (what `Closure::fromCallable` yields), the int law is
    enforced at the call site's cast, which now legitimately stays
    (`MixedPropertyTypeCoercion` + `RedundantCastGivenDocblockType`).
  Measured: `psalm --no-progress --show-info=false` in the CI-faithful 8.4
  container reports ZERO errors beyond the local-only swoole-absence family
  (those vanish in CI, which installs the extension); the 621-test targeted
  neighborhood stays green (3 known host swoole errors, 1 sanctioned skip);
  phpstan CI-faithful `[OK]`; S299 corpus 0E/0W.

### Fixed — review Minor 50 (hub chrome labels speak the locale catalog, 2026-11-03)
- **The one i18n gap the ui seam could not close.** The eleven top-bar menu
  labels in `main.ts` and five page quick-link labels were hardcoded English in
  the consumer — and no `PhlixAppConfig.messages` override can reach them: the
  pinned `@phlix/ui` renders menu labels VERBATIM (`NavLink` emits
  `" " + e.label`, never through its own `t()`), and an override for an unknown
  ui group is dropped by `mergeMessages`. New `web-ui/src/i18n/hub-messages.ts`:
  a hub-local `menu`/`links` catalog for all seven hub locales, bound ONCE at
  boot from the SAME `resolveLocale()` result that selects the ui catalogs
  (typed `group.key` lookups — a renamed key is a vue-tsc BUILD error; unknown
  keys fail loud at render, ui's own law). `HUB_MESSAGES.en` is byte-identical
  to the historical strings (pinned): English boot renders exactly what it
  always rendered, so the localization is purely additive. Deliberate disclosed
  residual: sentence/paragraph hint PROSE stays English — fragment-by-fragment
  prose localization without estate translation review is the worse-text path,
  and the catalog is the seam that follow-up copy threads through. New
  `node --test` suite (locale key-space parity, EN byte pins, late-bound
  switch, wiring proofs that zero raw `label: '` literals survive in
  `main.ts`/pages); two pre-existing literal pins (watch-party, security)
  rotate to speak the catalog law. SPA rebuilt deterministic ×2 from a CLEAN
  `npm ci` (S253-era rotation, 104 files), committed with its sources.

### Fixed — review Minor 42 (token prunes become two indexed, batch-bounded arms, 2026-11-03)
- **One wide OR-DELETE per 60 s tick → two narrow keyed sweeps.** The
  client-relay and MCP token pruners each issued a single
  `DELETE … WHERE expires_at < NOW() - INTERVAL n DAY OR revoked_at IS NOT NULL`:
  the disjunction forced the expires-indexed arm to be abandoned in favor of a
  full scan (no index can serve an OR across different columns), `revoked_at`
  had NO index at all, and the bare DELETE next-key-locks every row it walks —
  fighting concurrent token INSERTs on every maintenance tick. Each prune now
  runs TWO pure arms, each through the ServerReaper's proven two-phase idiom
  promoted to `src/Common/Database/KeySweeper.php`: a non-locking
  `SELECT id … LIMIT 1000` (index range scan), then `DELETE … WHERE id IN (…)`
  locking exactly those named PK rows in primary-key order, three bounded
  retries on deadlock. Migration 051 adds `idx_client_relay_tokens_revoked_at`
  and `idx_mcp_tokens_revoked_at` (guarded re-run-safe shape). The H-D2 law —
  expired rows MUST prune whatever their revoked state — becomes STRUCTURAL:
  two arms cannot be quietly AND-joined, and the arm-purity pins kill any
  regression toward the joined shape. Unit law pins rotate to the new
  statement sequences; `tests/Integration/Hub/TokenPruneRealDbTest.php` proves
  the arms against real MySQL (inside-grace survivor kept, double-match row
  deleted once, clean zero tick, both 051 indexes present).

### Fixed — review Minor 54 (identity-free SSR pointers stop losing the destination behind the auth gate, 2026-11-03)
- **The gate enforced nothing and cost the destination.** Twelve bookmark-grade
  pointer routes (`/my-servers`, `/claim-server`, `/invite-links`,
  `/hub-settings`, `/audit-logs`, `/logs`, `/federation`, `/federation/shares`,
  `/servers/{id}`, `/requests`, `/shared-with-me`, `/manage-shares`) carried
  `[AuthMiddleware]`: a guest bounced 302 to the bare `/app/login` with the
  destination dropped, because `challenge()` only knows the route it rejected.
  But every one of these handlers READS NO IDENTITY — the response is a static
  302 to an `/app/…` SPA route — so the middleware contributed only the lossy
  bounce. All twelve are de-gated; the SPA's own auth guard then re-bounces an
  unauthenticated visitor to login with `?redirect=<fullPath>` (the pinned
  `@phlix/ui` law, consumed by LoginForm/SignupForm), so the destination now
  survives the round trip. `/admin/requests` KEEPS its gate: its outcome
  genuinely depends on who the caller is (403 for non-admins), which a static
  redirect cannot express. All JSON data APIs are untouched. `openapi.yaml`
  (12 blocks: middleware, security, descriptions), the route-registration
  `RouteManifest` gate columns and `ApplicationRouteCompositionTest` follow in
  lockstep, with a new unauthenticated dispatch pin asserting every pointer's
  exact SPA `Location`.

### Fixed — review Minor 43 (subdomain allocation reverts its DB stamp when the DNS call fails, 2026-11-03)
- **Claim-then-write ordering, closed loop.** `DnsAliasManager::allocateSubdomain()`
  stamped `servers.subdomain` first, then called the provider
  (`addRecord` + `updateSoa`) unguarded — a provider failure (network, quota,
  bad auth) left the database asserting an allocation DNS never learned about,
  and every later lookup of that server's alias pointed at a name that does not
  resolve. The DNS calls now sit inside a try: on any throw the row is reverted
  (`SET subdomain = NULL` for that server id), an error line records the
  rollback, and the original failure rethrows unmasked; if the revert itself
  fails, the compound event is logged rather than swallowed. Retry converges by
  construction: the label is a deterministic `sha256(server_id)` and
  `StaticZoneManager::addRecord()` is idempotent (existing-record skip). The
  disclosed residual window — `addRecord` succeeding before `updateSoa` throws —
  leaves an inert 0.0.0.0 A-record, documented in the method docblock. Zero
  caller or wire changes (`SubdomainController` only maps
  `InvalidArgumentException` to 404; the rethrow keeps the honest generic 500).
  Three fake-provider tests pin the exact SQL sequence incl. the revert, the
  updateSoa-throw variant, and happy-path never-reverting.

### Fixed — review Minor 48 (Response::json() seeds a non-cache directive, 2026-11-03)
- **Silence is not a cache policy.** `Response::json()` set only `Content-Type`,
  while `html()` already seeded `Cache-Control: no-cache` when the handler had
  not chosen one — so every JSON envelope shipped without any freshness
  directive and left intermediaries free to serve stale 200 bodies under
  heuristic freshness. `json()` now seeds `Cache-Control: no-store` with the
  same seed-if-absent law: a handler that sets its own header first (JWKS keeps
  its deliberate `no-cache` revalidation posture) wins, and a later explicit
  `header()` still overwrites. `error()` delegates to `json()`, so 401/404/500
  envelopes inherit the protection; no wire shape, code or key order moved.
  Five pins in `tests/Unit/Http/ResponseJsonCacheControlTest.php` (default
  seed, error() inheritance, pre-set survival, post-overwrite, html() unchanged).

### Fixed — review Minor 59 (quota-family voice standardization lands its register law, 2026-11-03)
- **One code, one rule for its sentences.** The `quota.exceeded` family had
  answered members in four grammatical persons. With the third-person
  bandwidth legs already rotated to second person (M42) and no leg carrying
  a terminal period (M58), the residual drift lived in `QuotaFrames`: the
  account server-cap refusal (claim ceremony) moved from the telegraphic
  'Server quota reached for this account' to the family's second person,
  'You have reached your maximum number of servers'. The per-server
  collaborator cap deliberately KEEPS its explicit subject — 'This server
  has reached its collaborator limit' — by the review's own ruling
  (object-caused caps take an explicit subject): the same frame answers
  invite redeem, whose reader is an invited member who never filled the
  roster, and the vendored SPA mirror (shareCreate.ts) plus the hub's
  invite-link troubleshooting docs quote it for exactly that audience. The
  register law now stands stated in the class docblock; four test copy-pins
  rotated with their emitter — codes, envelope shape and key order
  untouched.

### Fixed — review Minor 63 (mint/dial jargon leaves the member copy, 2026-11-03)
- **You join a party; the hub issues a token.** The watch-party page told members
  the hub had "minted" a token and that a party "cannot be dialed" — developer/
  crypto slang and a phone metaphor fighting the join/leave/host vocabulary the
  page itself uses everywhere else. All six member-visible sentences adopt the
  plain register: empty-token refusal → "The hub issued an empty relay token —
  the party cannot be joined."; server-list failure → "no party can be joined";
  mint-failure fallback → "refused to issue a relay token"; socket-close copy →
  "expire about an hour after being issued" (×2); display hint → "hub-issued
  ids"; page note → "this hub issues no secret ticket". Internals keep their
  law untouched, as the review itself ruled: the `dial()` function, the
  `minting` phase, `mintFailureSentence`, identifiers and comments. SPA rebuilt
  deterministic ×2 (aggregate `3075bed4…` stable across both clean builds),
  bundle re-vendored in the same commit (S253, 103 re-hashed chunks).

### Fixed — corpus-gate cure (two overlong test lines at local tip, 2026-11-03)
- **Pre-existing, never CI-attested.** cont#13's shipped tests left two
  `Generic.Files.LineLength` warnings (135 and 130 chars) in
  `FederationHubRepositoryTest` (UUID-shape regex line) and `InboundPackageCapTest`
  (worker-inventory message) — under the S299 corpus law (0 errors, 0 warnings)
  `PhpcsCorpusGateTest` reddens the local tip. Both lines wrapped; assertions and
  messages are unchanged token-for-token.

### Fixed — review Minor 62 (share permission labels unified, 2026-11-03)
- **One register for one concept.** The shared-with-me page rendered the
  incoming grant's permission as `Read / Write` / `Read only` while the grant
  side's own select options (ShareLibraryCard) say `View and manage` /
  `View only` — a member read one vocabulary when giving and another when
  receiving. The badge function now mirrors the canonical pair verbatim.
  Comments-only elsewhere; SPA rebuilt deterministic ×3 (aggregate stable at
  the second and third clean builds) with the bundle re-vendored in the same
  commit (S253).

### Fixed — review Minor 65 (bounded per-tunnel client registry, 2026-11-03)
- **`TunnelManager::MAX_TUNNEL_CLIENTS = 50`.** `acceptClient()` attached
  clients without bound — the upstream IP-keyed limiters slow mount arrivals
  but never cap the SET, so each new `ClientConnection` + channel entries grew
  the resident worker's registry under sustained authenticated demand. The
  cap (mirroring SyncPlay's MAX_ROOM_MEMBERS sizing idiom the review itself
  contrasted) refuses the overflow mount loudly and returns null — before the
  throttle-resolution DB read, and never by displacing an established member.
  Honest scope: `acceptClient()` has no production caller today (M2
  process-local finding stands; :8803 refuses against the empty registry) —
  this is the tested data-plane building block ensuring the documented
  rebuild cannot reintroduce unbounded growth. Both `@return` docblocks
  (manager + interface) state the third null cause.

### Fixed — review Minor 64 (SyncPlay fan-out congestion is loud once, 2026-11-03)
- **`send()` verdicts no longer dropped on the floor.** The five fan-out and
  reply sites (room_state-on-join, time_sync_reply, sendCanonical,
  broadcastCanonical, broadcastToRoom) discarded Workerman's
  false-on-buffer-over-cap return — a stalled member degraded with zero
  operator signal. All five now route through one `deliver()` helper: the
  frame still rides the self-heal story honestly (full-state echoes restore
  the next broadcast; a never-reopening window is reaped by M-HUB-18
  liveness), but congestion logs **exactly one warning per connection** —
  the inbound throttle's one-warning latch mirrored as
  `SyncPlayClient::$outboundCongestionLogged`. Ping paths and the
  delivered-counter site untouched (already verdict-aware). New behavioral
  test drives two congested deliveries against a readable stream log and
  asserts attempts-continue plus warning-count-one.

### Fixed — review Minor 57 (declared WS inbound package cap, 2026-11-03)
- **The four websocket surfaces stop inheriting their memory bound from
  vendor.** :8802/:8803/:8804/:8805 all ran on whatever Workerman's
  `$defaultMaxPackageSize` happened to be while the hub's queue derivations
  (Tunnel's 256-frame caps, SyncPlay budgets) silently assumed that number —
  a vendor default change would move every bound at once, unnoticed. Each
  worker's TCP-accept `onConnect` (a slot all four left unused — the
  websocket protocol speaks through `onWebSocketConnect`) now lands
  `InboundPackageCap::MAX_INBOUND_PACKAGE_BYTES` (10 MiB — exactly the value
  inherited today, so behavior-preserving by construction) onto the
  connection, mirroring the HTTP surface's M-HUB-30 pin. The cap becomes a
  declared hub number and Tunnel's frame-count queues become computable
  residency. Tests: value-equals-vendor-default (drift is a disclosed
  decision), real-connection landing, per-worker wiring source-scan, and a
  src/ inventory pin making a fifth un-pinned websocket worker impossible to
  land silently. **Also forward-fixed:** batch 15's Minor 35 deleted three DTO
  test files without rotating `scripts/parallel/test-durations.json` — the
  bless classifier was red at tip (measured); rows removed alongside this
  lane's new-file bless (DurationCacheTracksSuiteTest 9T green).

### Fixed — review Minor 52 (media-route entry-point comments truthed, 2026-11-03)
- **Comments recited a redirect that never existed.** All fifteen media-route
  comments in `web-ui/src/main.ts` claimed the routes were "reached by
  redirecting the server-rendered /music|/books|/photo|/audiobooks URL to the
  SPA" — the hub registers zero such server-rendered paths (route-table
  verified). Replaced by one honest group note: the routes are entered only
  via in-app navigation (the vendored @phlix/ui library surfaces and Search
  push these paths under a scoped server), and an un-scoped direct visit is
  answered by the Major-39 `mediaGuard` redirect to `/app/servers`.
  Comments-only source change — the shipped code chunk is byte-identical; the
  source map's embedded source text re-verified deterministic ×2 and committed
  with the change (S253 freshness law).

### Fixed — review Minor 47 (federation URL scheme allowlist at store, 2026-11-03)
- **Transport-scheme admission for stored dial-addresses.** `createPeer`
  validated URLs by shape only (`FILTER_VALIDATE_URL`), so `ftp://`,
  `gopher://`, `file:///`… values passed the store gate and reached the dial
  side (whose unknown-scheme TLS arm was a backstop, never admission). The
  controller now enforces the dialer's own mapping table — `http|https|ws|
  wss` — at the boundary, refusing foreign schemes with the registered
  `invalid_url` code plus a free-form reason (no new wire codes). The
  hub-config PUT arm is closed in the same stroke: it previously required
  only a non-empty string, so even malformed values landed in
  `federation_hubs` and went out to followers — it now shares the shape +
  scheme gate before any write. Tests: foreign-scheme refusals ×3, plaintext
  `ws://` acceptance law (completing the four-scheme table beside the
  existing https/wss pins), putHubConfig reject-before-write ×2 + acceptance.

### Fixed — review Minor 44 (federation_hubs single-row determinism, 2026-11-03)
- **ensureHubExists() TOCTOU closed.** The old form probed with an un-ordered
  `SELECT id … LIMIT 1` and answered emptiness with `INSERT IGNORE` under a
  freshly-minted random UUID: two concurrent bootstraps carrying **drifted**
  URLs both inserted (`uq_url` only collapses same-URL races), silently
  breaking the one-row invariant and making every later un-ordered read
  non-deterministic. The create arm now rides a fixed sentinel primary key
  (`HUB_ROW_ID`, well-formed v4 shape — the id crosses the wire through
  `federation_peers.leaf_hub_id`) via one idempotent
  `INSERT … ON DUPLICATE KEY UPDATE`, so races collapse on PRIMARY instead of
  into a second row; the update arm is keyed to the row actually found
  (`WHERE id = :id`) instead of rewriting the whole table; both probe reads
  gained `ORDER BY id` for a stable choice even against an already-broken
  table. A row whose id reads back malformed falls to the sentinel upsert
  rather than a silent no-op. Tests: the two law mocks re-rotated with the
  determinism assertions + new unreadable-id and wire-shape pins (25T green).

### Fixed — review Minors 58, 60, 61 (copy-law batch, 2026-11-03)
- **Terminal-period law for API copy (Minor 58, resolving Minor 61).**
  Adopted house law: API `message`/`error`/`reason` fields carry **no**
  terminal periods; SPA success toasts **do**. Rotated the four stragglers
  inside the quota/refusal family to match `QuotaFrames` (already law):
  `ServerProxyController` stream-cap text ×2 and `RelaySessionManager`
  download/upload bandwidth reasons — trailing '.' stripped. Test
  propagation fixtures rotated in step (they forward reasons verbatim, so
  no law changed — the samples now match real-world shape). Minor 61's
  'Password updated successfully' API-vs-toast split is exactly this law,
  now documented: the surfaces differ on purpose.
- **Close-reason register unification (Minor 60).**
  `FederationWorker::onConnect()` refused-unknown-peer close moved from the
  capitalized free-prose `'Unknown hub'` to the snake_case stable register
  (`unknown_hub`), joining `invalid_path`/`internal_error`; the class
  docblock, `docs/websockets.md` (law paragraph rewritten to a single
  register — clients key on the close *code*, reasons stay advisory) and
  `openapi.yaml` `x-phlix-websockets` :8805 block were synced to the new
  token. Disclosed decision on the `invalid_hello`/`malformed_hello` twin:
  kept as-is — `Tunnel` distinguishes unparseable JSON (`malformed_hello`)
  from wrong-type (`invalid_hello`) from missing-fields
  (`invalid_hello_payload`) as three separate audit causes, and
  `RelayWorker`'s two refusal sites match the `invalid_hello` spelling the
  tests pin; collapsing them would erase a distinction the telemetry relies
  on.

### Fixed — review hub Minor 53: 503 shell split (user page vs operator log) — 2026-11-03

- `SharedUiController::shell()` served the SAME "Shared UI not built" page —
  including raw `cd web-ui && … npm ci && npm run build` shell commands — for
  five different outcomes, and mislabelled a DENIED PATH TRAVERSAL as a broken
  build. Now: one user-honest `503 — UI unavailable` frame reaches the browser
  (zero shell guidance), while each cause logs its own operator diagnostic
  (`vite manifest unreadable`, `shell index.html missing`, `shell path is not a
  regular file`, read-failure) carrying the S467 CI-true rebuild frame as ONE
  constant, and the traversal refusal logs a SECURITY line with NO rebuild
  suggestion (a rebuild does not fix a denied path). `RuntimeNpmGuidanceStringsTest`
  re-rotated with the move (disclosed): source-layer site count 4→1, and every
  branch is now proven on BOTH artefacts that leave the process — body must be
  guidance-free, log must carry the frame per law. `npm` never vanishes from
  the runtime sources, so the S467 survival law holds unchanged.


### Fixed — review hub Minors 55+56: restart identity gate + fail-loud runtime dirs — 2026-11-03

- **Minor 55 — `POST /api/v1/admin/restart` now verifies the pid before
  signalling it.** A signal-0 probe proves only that *some* process holds the
  number; after a master crash with PID recycle the SIGUSR2 used to land on an
  unrelated tenant while the hub cheerfully acked a restart that never
  happened. The controller now reads `/proc/<pid>/cmdline` and requires
  `start.php` within the first two argv slots (pure
  `HubRestartController::cmdlineIdentifiesHub()`; a deep-token `tail -f
  start.php` does not certify), refusing with a new operator-facing
  `pid_identity_mismatch` 500 and scheduling nothing when the witness is
  absent or foreign. Fail-closed on unreadable `/proc` entries. Three new
  pins + the test double's identity witness.
- **Minor 56 — `start.php` prepares `.logs/` and `var/` fail-loud.** The
  silent `@mkdir` posture let EROFS/EACCES degrade the workerman-log and
  status-file channels invisibly (the pid write died later with a Workerman
  message, not this one). A shared `$ensureWritableDir` helper now checks
  `is_dir && is_writable` after each prepare and exits 1 with one clear
  sentence naming the purpose and path — the same posture as the JWT
  pre-flight beside it. Both `var/` consumers (pid, status) are guarded
  independently so config-moved paths stay covered.


### Fixed — review hub Minor 45: signup hashing moved outside the transaction — 2026-11-03

- `AuthManager::register()` computes the Argon2id digest **before**
  `beginTrans()` and hands `UserRepository::create()` a new precomputed
  `password_hash` arm; the ~50-100 ms CPU-bound hash no longer stretches the
  signup-election transaction (and its `auth_signup_guard` gap locks,
  migration 047) across pure computation — visible under signup bursts on
  resident workers. `create()` now enforces exactly-one credential arm
  (plaintext `password` XOR precomputed `password_hash`; both, neither, a
  non-string, or a foreign-shaped digest all throw `InvalidArgumentException`
  before any SQL). The two existing plaintext callers are untouched;
  `register()` ships the digest, pinned by tests on both layers.


### Fixed — review hub Minors 38+40: limiter dilution boot notice + batched library upserts — 2026-11-03

- **Minor 38 — multi-worker rate-limit dilution is now announced at boot.**
  The per-worker in-memory profiles stay documented-as-spec, but the
  README-silent arithmetic (effective budget = max x HUB_WORKERS) can no
  longer ambush an operator: Application's HTTP worker setup emits one
  STDERR notice when it arms the pool with `workers > 1` (name `login`/
  `signup` as the DB-backed exceptions, point at the scope docs), and
  nothing when the local counter genuinely IS the global one. The law is
  the pure `RateLimiter::multiWorkerNotice()`; `RateLimiterMultiWorkerNoticeTest`
  pins both arms.
- **Minor 40 — heartbeat library upserts batch into ONE statement.**
  `HeartbeatHandler::updateServerLibraries()` wrote one INSERT per reported
  library inside the change window; it now builds a single multi-row
  `INSERT ... ON DUPLICATE KEY UPDATE library_name = VALUES(library_name)`
  with index-suffixed named params (the same generator idiom as the prune
  DELETE right below it). Same-row semantics are byte-equivalent (each
  conflicting tuple updates from its own `VALUES()`), and a test now pins
  the arity law: two reported libraries ride exactly one statement. The
  count=1 hash-shortcut and the boundary caps are untouched; batching makes
  the loop's per-row cost unconditionally flat, as the review asked.


### Fixed — review hub Minors 36+37: signing-key mode audit + pool fail-fast — 2026-11-03

- **Minor 36 — `Ed25519KeyManager` audits the mode of an ADOPTED key file.**
  `loadStoredKeyPair()` now checks the on-disk permissions of a key that existed
  before this process started (freshly generated keys are 0600-from-birth via the
  locked write path): any group/other bits produce one loud `SECURITY:` log line
  naming the path and effective mode before adoption. Restore and rotation paths
  keep working — the posture is warn-never-refuse, because refusing would brick
  the disaster-recovery flow the operator just performed — but a world-readable
  restored signing key can no longer pass silently (anyone holding the PEM bytes
  could forge every credential the hub signs).
- **Minor 37 — `ConnectionPool::getConnection()` fails fast before `init()`.**
  Opening a NEW connection while the static `$configPath` is still empty now
  throws one descriptive `RuntimeException` instead of `include ''` degrading
  into a warning-level mess with a half-initialized pool. The guard sits inside
  the memo-MISS branch by design: the documented test seam
  (`tests/Support/ConnectionPoolTestControl.php`) primes the memo without booting
  config and keeps resolving; `HubSettingsResolvers`' unbooted check stays the
  first responder for its own callers, with the new exception phrasing documented
  at both seams. `tests/Unit/Common/Database/ConnectionPoolGuardTest.php` pins
  both laws (throw on an uninitialised miss; memo short-circuit without a path)
  and is blessed into the S458 durations file.


### Removed — review hub Minor 35: three dead Federation DTOs (and their shadow tests) deleted — 2026-11-03

- `src/Federation/FederationPeerDto.php`, `FederationIncomingOfferDto.php` and
  `FederationLibraryShareDto.php` had zero references anywhere in `src/` or
  `bin/` — the repositories speak arrays/PDO rows directly. Their green test
  files made dead code look load-bearing; test-covered dead code masks exactly
  the drift it claims to protect. All three classes and their three per-file
  tests deleted. S299 corpus floors hold (603 files inspected, 0E/0W); PHPStan
  still `[OK]`; Federation filter 432T green.

### Fixed — review hub Minors 32, 33: plaintext-credential caveats for ALL --no-proxy ufw openings (8800/8802 included), and pin-before-you-pipe guidance for the one-line installer — 2026-11-03

- `scripts/install.sh` `--no-proxy` firewall notice said "plaintext" only of
  `8804`/`8805` while opening four ports — the two it stayed silent about are
  the credential-bearing ones: `8800` (bearer REST + portal in the clear) and
  `8802` (every server's `HELLO` carries its durable enrollment JWT). The
  warning now names what each opened port leaks and how to close what a
  self-fronted proxy already covers. The README ports table carries the twin
  notes per surface.
- README's `curl … master | sudo bash` day-one path now states the pinning
  law for production hosts: `master` floats, published tags are the audited
  states — pass `--branch <vX.Y.Z>` or download-inspect-then-run before
  handing root to a moving ref.

### Fixed — review hub Minors 22-31: browser-floor demoted from the CI-jobs enumeration, jargon register pass, campaign-marker legend + M-HUB-22 disambiguation, heading hierarchy, dead/inverted pointers, comma splice, SPEC-vocabulary clarity, unit spacing + n/a direction cells — 2026-11-03

- README's "twelve jobs, honestly enumerated" list carried a thirteenth bullet
  that is a build-target declaration, not a CI job — the browser-floor note now
  follows the list as an explicitly non-job posture.
- Register pass: "no-swoole noop case" → "no-op", "the sixth neighbor there" →
  "the sixth log path in that family", "CI venue" → "CI environment", the
  master's "heartbeat arm" → its timer.
- The README glossary now explains the estate's internal provenance tags
  (S###/R-HUB-##/M-HUB-##/HB-#.#/bare SHAs), and the two meanings of
  `M-HUB-22` (relay-token limiter / federation-listener TLS) are qualified at
  each site so the label collision reads resolved.
- websockets.md: "Keepalive at a glance" promoted to an H2 (was an H3 under
  the bare H1); the stale "see the auth note above" pointer on `password_hash`
  states the rule inline (bearer subprotocol only; the field is a pre-SPEC
  shape artifact, never consulted); the `playback_*` echo-law pointer now
  says *below* (where the law actually sits); the comma-spliced SECURITY
  advisory chain breaks at "So"; the canonical-names note names SPEC §1
  explicitly and spells the law as "`syncplay_` prefix, verb-then-object"
  (was the ambiguous "underscore-prefixed"); limiter cadence unified to
  "per 60 s"; the seven RETIRED frame rows carry `n/a` direction cells
  instead of bare em-dashes (screen-reader clarity).

### Fixed — review hub Minors 15, 17-21, 25: relay-dial block restructured with the landed portal seam, naming-layers glossary entry, prose grammar passes, example hosts normalized — 2026-11-03

- README `:8804`/`:8805` firewall prose (one 33-line sentence carrying four
  behaviors) is now a who-dials-what table; the prose that still described the
  hub portal bundle as seam-blind is retired — since the `buildRelayUrl` seam
  adoption the bundle consults `window.__PHLIX__.wsUrl/wsPath` exactly like the
  pinned `@phlix/ui`, so a seeded install needs no `8804` opening for any
  browser path and the "waits on the disclosed bundle-wiring rider" future
  tense (README + websockets.md twins) is present tense with location.
- Glossary gains the naming-layers entry (wire *group* / internals *room* /
  copy *watch party*), carrying the map phlix-server publishes.
- Prose: missing article ("the hub source"), the backup "safe to lose" list
  sentence split (the committed-build fact was bolted on with "and"),
  "create the schema (idempotent)" → "create the tables" (one word, two
  meanings vs the tests' usage).
- Example hosts normalized to the RFC-reserved `example.com` family in
  websockets.md + openapi.yaml (`hub.phlix.tv` → `hub.example.com`,
  `master-hub.example` → `master-hub.example.com`); the two openapi DNS-alias
  strings that claimed allocations land on `.phlix.tv` now state the truth:
  `<name>.<HUB_PUBLIC_DOMAIN>` (config default base `phlix.media`).

### Fixed — review hub Minor 41: audit-log admin query projected `al.*` — the one wildcard M31's sweep left behind (alias form) — 2026-11-03

- `AuditLogRepository::find()` now names all 13 `audit_logs` columns (029) in
  stored order plus the two joined actor fields; a future schema column can no
  longer leak into every admin audit response by accident. No matcher pinned
  the old string (tests assert INSERT-side); law comment marks the alias-form
  gap for future sweeps.

### Fixed — review hub Minors 7-14: pool terminology, migration-gap + sql-mode posture, config-only keys named, entrypoint ledger name, tail path, config/ inventory, quick-start /app/* paths — 2026-11-03

- README: "async connection pool" → the repo's own coroutine-pool language with
  the `DB_POOL_ENABLED` pointer; one sentence on the historical 013–026
  numbering gap (filename-keyed ledger → harmless); new SQL-mode posture
  paragraph (default not pinned; `MetricsRepository::history()` alias-grouping
  law; share-offer boundary parsers make non-strict silent truncation
  mode-agnostic); the "configured entirely through environment variables"
  claim now names the five config-file-only keys (`hub_signing_key_path`,
  `dns_zone_dir`, `tls_certs_dir`, `acme_email`, `dns_provider`); project tree
  config/ list completed (11 files); quick start steers to `/app/signup`,
  `/app/servers` and the in-page claim flow (legacy shims still 302, now
  honestly footnoted).
- `docker/docker-entrypoint.sh` failure banner: `schema_migrations` → the hub's
  real `migrations` ledger name (docker-boot-smoke.sh's own comment law).
- `docs/ui-asset-rebuild.md`: `tail … error-$(date).log` tailed Monolog's
  rotated copy — now the active `.logs/error.log`.

### Fixed — review hub Major 39: hub routes for un-scoped media surfaces redirect to the server directory (were guaranteed 404 blobs) — 2026-11-03

- New pure law module `web-ui/src/utils/mediaGuard.ts`: five guarded feature
  roots (`/app/search`, `/app/music`, `/app/books`, `/app/audiobooks`,
  `/app/photo`, boundary-exact child matching) + `SERVER_DIRECTORY_PATH`.
- `web-ui/src/main.ts` registers ONE `router.beforeEach` answering any guarded
  navigation without `useServerStore().hasCurrent` with a redirect to
  `/app/servers` — the vendored pages fall back to the hub's own base for
  media APIs, which serves zero media endpoints, so landing there cold (or
  after the selected server was unlinked) rendered raw `{error:'Not found'}`
  JSON. The redirect is the prompt; nav entries stay clickable by design.
  Missing `$router` (shell contract break) fails loud instead of silently
  restoring the dead-ends.
- `tests/media-guard.test.ts`: path truth table (roots, deep children, glued
  siblings never guarded) + main.ts wiring-truth pass. SPA rebuilt
  deterministic x2 and committed under `public/assets/app`.

### Fixed — review hub Major 38: portal Watch Party dial honors the operator `__PHLIX__.wsUrl`/`wsPath` seam — 2026-11-03

- `web-ui/src/utils/watchPartyWire.ts::buildRelayUrl()` now applies the same
  rule as the pinned @phlix/ui SyncPlay lane: a pinned `wsUrl` wins verbatim
  with `wsPath ?? '/syncplay'`; with no seam, the legacy same-origin
  `hostname:8804` derivation is untouched (parity twin test still green).
  Previously the hub-local page dead-dialed :8804 on TLS/443-only reverse
  proxy deployments — half-honoring a knob it was supposed to follow.
- Truth test added in `tests/watch-party.test.ts` (seam present/absent);
  SPA rebuilt deterministic x2 and committed under `public/assets/app`.

### Fixed — review hub Major 35: peer public-key lookup rides a generated-column UNIQUE hash index (was a TEXT full scan on the handshake gate) — 2026-11-03

- Migration `050_federation_peer_public_key_hash.sql`: `public_key_hash
  CHAR(64) GENERATED ALWAYS AS (LOWER(SHA2(public_key, 256))) STORED` +
  `UNIQUE KEY uq_federation_peers_public_key_hash` — the claim-code norm
  pattern (048), guard included: a legacy table already holding duplicate
  (or collation-variant) keys aborts at the PREPARE guard carrying its own
  remedy instead of an opaque 1062, with nothing altered.
- `FederationHubRepository::getPeerByPublicKey()` now matches
  `WHERE public_key_hash = :public_key_hash` with the digest computed by PHP
  (`hash('sha256', …)`, byte-ident to the column — MySQL-proven); EXPLAIN
  flipped from full scan to `type: const`, one unique-index hit per inbound
  handshake (FederationFrameHandler hub_hello + registration probe).
  Semantics tighten honestly: the old compare ran through the table's
  case-insensitive PAD-SPACE collation, so case-variant keys could pair with
  the wrong row (signature check refused them anyway); exact-byte hash
  matching refuses earlier. No wire change: same method, same rows, same 409.
- Docker MySQL 8.4 lifecycle proven: fresh chain (36 applied) → re-run no-op
  → dirty-duplicate guard red with remedy text → post-remediation apply green.

### Fixed — review hub Minors 1-6 + 34: bearer/cookie prose truth pass, live-tag example, TOC anchor, stale schema-cost notes, dead `.env.example` → documented Xdebug envs — 2026-11-03

- Minor 1: every remaining cookie-auth prose site now matches the shipped
  bearer-only reality (`AuthMiddleware.php:24-45` deleted the cookie read; no
  controller sets a session cookie): README API-surface intro, the OAuth
  consent-gate docblock in `Application.php`, the no-middleware docblock in
  `McpController.php`, and the `HUB_COOKIE_INSECURE` table row (it gates
  `Response::cookie()` — reserved seam, nothing on the hub uses it today).
- Minor 3: update example pins `--branch v1.0.0` (the only published tag;
  `v0.2.0` never existed and fails `git fetch --depth 1 origin v0.2.0`).
- Minor 4: TOC gained the missing "Backing up and restoring" entry (heading
  exists at README:355).
- Minor 5: migration 040 header no longer claims "nothing reads this table
  yet" — `DbRateLimiter` reads/writes/prunes it (its :126/:160/:188/:221) and
  three profiles are wired via `CommonServicesProvider`.
- Minor 6: `RealDatabaseTestCase` cost table marks the 29-table figure as
  era-bound (the chain is longer now).
- Minor 2 + 34: `.env.example` deleted — it was a dead convention (no dotenv
  in the lock, nothing loads `.env`; copying it did nothing). Its only
  content, the Xdebug dials, is now documented where operators actually
  read: two Security & posture rows in the README Configuration reference,
  including the never-in-production caution for `debug`/`trace` under
  `start_with_request = trigger` (traces land in `/tmp/xdebug`).

### Fixed — review hub Major 31: every `SELECT *` read in src/ now projects an explicit column list — 2026-11-03

- All 35 `SELECT *` query sites (UserRepository, the four Federation repositories
  + session manager, LibrarySharingHandler, InviteLinkHandler, ClaimRequestHandler,
  RequestManager) now name each table's complete current column set — the same
  rows consumers saw before (verified from migrations 001/007/030/046/048/049,
  incl. the generated `claim_code_norm` and `leaf_hub_id`), so behavior is
  byte-identical — but a column a future migration adds can no longer silently
  ride into every row map (the `password_hash`-toward-`/oauth/userinfo` spread
  the review called out is now bounded by an explicit edit, not a deny-list).
- Three docblocks that described the old `SELECT *` shape were corrected to
  match (OAuthUserInfoController, AuthMiddleware ×2); the `UserListCommand`
  prose comparing to phlix-server's list command is untouched (server repo).
- 33 test-mock SQL matchers rotated to the new shapes (string-contains only;
  three ladders reordered/re-anchored where the naive rotation shadowed
  findAll/COUNT/DELETE branches — all laws preserved, none deleted).
  894-test direct neighborhood OK; PHPStan + PSR-12 + repo ruleset clean.

### Fixed — review hub Major 34 (tail): the remaining five clock/resolver/pending-completion seams get native `\Closure` property types — 2026-11-03

- `CoreUpdateCheckService::$pendingCompletion`, `AuthManager::$signupsDisabledResolver`,
  `JwtHandler::$ttlResolver`, `MetricsFlushService::$retentionResolver`,
  `PendingCommandDispatcher::$publisher` were untyped `@var`-docblock'd callable
  properties; all five are now natively typed `\Closure` (nullable where the seam
  is optional) with `Closure::fromCallable()` coercion at the callable-typed
  entry boundary, matching the Major 34 partial sweep. Constructors and call
  sites keep accepting any callable; behavior is byte-identical. PHPStan clean
  on all five files; 128-test direct neighborhood green.

### Fixed — review hub Major 34 (partial): the untyped-`@var` properties where a native type exists get one — 2026-11-03

- `private $publisher` cohort (FederationPushDispatcher, FederationPushBridge,
  RelayProxyBridge, RelayProxyManager, ChannelPendingCommandPusher): now
  `private \Closure`, the duplicate `@var` dropped; constructor params stay
  `?callable` (widest accepted input, call-shape documented there) and the
  assignment coerces via `Closure::fromCallable`.
- `$*Factory`/`$clock`/`$sleeper` cohort (UserCreate/Delete/List/Promote,
  MigrateCommand, PooledMySQLConnection::$rawFactory,
  ConnectionResponseSink::$sleeper/$clock, MetricsCollector::$clock): same
  native-`\Closure` + fromCallable treatment. PHPStan level 9 and PSR-12
  clean across the corpus.
- REMAINING (queue-stays-open): the five clock/resolver/runner fields at
  CoreUpdateCheckService:133, AuthManager:129, JwtHandler:85,
  MetricsFlushService:52, PendingCommandDispatcher:51.

### Fixed — review hub Major 32: the dashboard's bare SQL moves behind a repository — 2026-11-03

- `AdminDashboardController` was the one controller issuing SQL itself
  (three scalar `COUNT`s + a CASE-aggregate straight through an injected
  `Connection`). New `Hub\StatsRepository::dashboardCounts()` owns the
  queries and the mixed→int coercion; the controller projects its DTO into
  the unchanged `{success, data}` envelope (zero wire change), PHP-DI gains
  a `StatsRepository` factory beside `AuditLogRepository`'s, and the
  route-mirror test builds the real pair. 19 dashboard tests green.

### Fixed — review hub Major 41: the entrypoint waits for MySQL before spending its one migration attempt — 2026-11-03

- `docker/docker-entrypoint.sh` ran `scripts/run-migrations.php` exactly
  once with no readiness probe; with the documented default "start anyway"
  posture, a container beating its database to the wire burned the attempt
  and shipped an UN-MIGRATED schema while `/health` (DB-free by design)
  reported `healthy`. Added a bounded TCP-probe wait — `HUB_DB_WAIT_SECONDS`
  (default 60, `0` = old behavior) against `HUB_DB_HOST:HUB_DB_PORT` — that
  bails instantly for a non-resolving host (a typo is not a slow boot; the
  strict-mode control container still fails fast inside its 120 s gate) and
  hands over to the existing banner machinery when the timeout expires.
  Probe legs exec-verified (refused→1, listening→0).

### Fixed — review hub Major 45: relay teardown survives a MySQL blip — 2026-11-03

- `Tunnel::close()`, `Tunnel::onServerClose()` and
  `RelayServerHandler::onClose()` called `RelaySessionManager::closeSession()`
  — a synchronous UPDATE — UNGUARDED, directly inside Workerman callbacks
  (onClose, backpressure overflow, decode failure, safety timer,
  displacement drain). Under a DB outage every tunnel close raised, fataling
  the count=1 relay worker and flapping all server tunnels network-wide —
  exactly when the relay matters most. All three vectors now log-and-continue
  (the repo's own S312/C07 IdleReaper precedent worded the doctrine); the
  close is best-effort byte bookkeeping and `reapStaleSessions()` closes the
  orphan row durably. `TunnelTeardownDbGuardTest` pins it — measured red:
  strip the guards and exactly the 3 throwing legs error; happy-path leg
  still closes once.

### Fixed — review hub Major 33: the streaming producer is no longer a public untyped slot — 2026-11-03

- `Http\Response::$streamProducer` — the live socket-facing producer the
  HTTP worker invokes per connection — was `public $streamProducer = null`
  with only a `@var` docblock: any code could overwrite it mid-flight on the
  object that doubles as the response envelope. It is now `private
  ?\Closure`, written only by the fluent `stream()` setter (which coerces
  arbitrary callables through `Closure::fromCallable`), and read through the
  new `getStreamProducer()` accessor — the 24 former direct reads in
  `Application`, the MCP/Alexa admission gates and the law-pinning tests all
  go through it now; no test lost an assertion, every pin just speaks the
  accessor.

### Fixed — review hub Major 40: the logging surface gets its operator seam — 2026-11-03

- `config/logger.php` now reads `HUB_LOG_LEVEL` (default **info**; invalid
  names throw at boot) for the primary `file` channel and `HUB_LOG_DIR`
  (default `<install>/.logs`, the path the shipped unit grants
  `ReadWritePaths` to) for all five rotating channels. Previously the whole
  surface was welded: hardcoded `debug` on the busiest channel with
  Monolog's day-count (never byte-size) rotation — a busy hub could fill the
  install disk with 30 enormous daily files. README env table documents both
  dials; `LoggerConfigTest` pins default/dial/invalid legs (blessed into
  the parallel runner durations).

### Fixed — review hub Majors 42 + 43 + 44: member-facing copy speaks to the member; log lines stop pretending to be deliveries — 2026-11-03

- **M42**: the bandwidth-quota 429 refused members in the third person
  ("User has reached their monthly…"), while the sibling refusal in the same
  wire family is second person. Both quota sentences (src + tests' copy pins
  + the openapi example block) are now "You have reached your monthly …
  bandwidth quota." — text only; the wire codes, payload shape and
  reason-KEY pins are untouched.
- **M43**: `RequestNotification` promised users actions through a channel
  that does not exist — its only sink is the hub log, yet entries were named
  "…notification", which the class' own docblock let an operator read as
  delivery. Event names now say "logged, not delivered", every record
  carries a `delivery` field stating no user was told, and the docblock
  spells out the future-channel law with a pin.
- **M44**: a rejection reason written as normal prose ("Not available in
  your region.") composed "…rejected: …region.." — the trailing period is
  now trimmed before the sentence terminator is appended, and titles are
  wrapped in typographic quotes so names containing apostrophes no longer
  break the quoting.

### Fixed — review hub Majors 36 + 37: the hub identity key can no longer leak into git or image layers; DB credentials fail loud — 2026-11-03

- **M36**: the Ed25519 hub signing key auto-generates into `config/` when
  `hub_signing_key_path` is unset, and nothing excluded it — one `git add -A`
  after a local boot could commit the identity every registered server and
  federation peer trusts, and `COPY .` in the Dockerfile baked any local key
  into image layers. `.gitignore` + `.dockerignore` now carry `config/*.pem`
  (with the `tests/fixtures/**/*.pem` Alexa-cert fixtures exempt in the
  docker context), and a CI step asserts no private-key material is tracked.
  The path default itself stays at `config/` deliberately: relocating it to
  `var/keys/` would silently orphan keys already generated in place on live
  installs (identity replacement = mass re-pairing), a worse hazard than the
  now-closed leak; the backup/mount remedy for that surface is the README's
  existing state table.
- **M37**: `config/database.php` applied the publicly-published
  `phlix_hub`/`phlix_hub` credential pair SILENTLY whenever `HUB_DB_*` envs
  were unset — on a shared host that can attach to the wrong database and
  happily read/write it. The file now mirrors the estate's own JWT-secret
  doctrine: the literal fallback is admitted only in declared dev contexts
  (`APP_ENV`/`HUB_ENV` dev|development|local), with an explicit
  `PHLIX_HUB_ALLOW_DEFAULT_DB_PASSWORD=1` opt-in, or under the PHPUnit
  harness; everywhere else an unset `HUB_DB_PASSWORD` throws at boot. Managed
  installs are unaffected (install.sh generates a random password into
  `/etc/phlix-hub.env`; the docker boot-smoke already passes every `HUB_DB_*`).
  Six subprocess-evidence legs added to `DatabaseConfigTest` (clean-child
  `env -i` loads — the in-process require can never exercise the refusal).

### Fixed — review hub Majors 26 + 27: stop telling operators to open ports that can never help them — 2026-11-02

- **M26**: Major 9 had already made the 8804 guidance *conditional*, but both
  passages still left the TLS-hub conclusion unstated. The README seam now
  says the quiet law out loud: on a TLS-served hub `ufw allow 8804/tcp` buys
  the portal nothing while publishing a pre-auth token-carrying socket — leave
  it closed. The websockets.md twin got the same do-NOT-open clause.
- **M27**: the Docker quick run publishes all five surfaces in the clear with
  zero exposure guidance. Added a caveat block with the two honest postures —
  loopback-bound publishing behind the host proxy (with the never-publish-8804
  note for TLS hubs) or listener-side TLS (`HUB_RELAY_TLS*`,
  `HUB_RELAY_REQUIRE_TLS`, `HUB_FEDERATION_TLS*`/`REQUIRE_TLS`, all names
  re-verified against the env table) — and the enrollment-JWT-in-`HELLO`
  hazard named, per websockets.md's own credential-bearing framing.

### Fixed — review hub Majors 21–25: the wire reference's five paper cuts — 2026-11-02

- **M21**: close-code RFC citation corrected to **6455** (1013 Try Again Later
  is §7.4.1 of the WebSocket protocol spec; RFC 1011 is an unrelated 1987
  obsolete hostname RFC — a number-echo typo with a normative citation in a
  wire-contract document).
- **M22**: the `../../phlix-syncplay/SPEC.md` markdown link resolved only in
  this estate's sibling checkout — 404 on GitHub. Now a plain-text sibling-repo
  pointer, matching the document's own convention elsewhere.
- **M23**: federation `HEARTBEAT (0x06)` envelope row said "both → both" —
  code truth re-verified: the leaf timer sends (`FederationPeerManager`
  heartbeat timer), the master only consumes (`FederationFrameHandler::
  handleHeartbeat`), and grep finds zero master-side emitters. Row now reads
  `leaf → master` and contradicts the old claim explicitly, aligned with the
  document's own glance table.
- **M24**: ":8097 … Behind HAProxy over loopback" was wrong topology for a
  direct-dial listener and actively dangerous — it taught operators to trust a
  forgeable `X-Forwarded-For` on a socket no proxy ever fronts. Replaced with
  the direct-listener truth (installer *publishes* the port; identity from the
  socket peer; XFF is client-supplied noise) plus the accurate contrast with
  `:8803`, which genuinely IS HAProxy-fronted with `option forwardfor`.
- **M25**: ":8802 is *the one client-facing lane* with a complete liveness
  loop" was doubly false — the lane is server-facing, and since M-HUB-18 the
  client-facing :8804 runs the same 30 s/90 s math (its glance-table row and
  `CLOSE_LIVENESS_TIMEOUT` prove it in this same document). Rewritten to name
  both lanes honestly.

### Fixed — review hub Majors 17 + 19 + 20: the hub decision, framed; entity + dangling-ref fixes — 2026-11-02

- **M17**: new *Do I actually need a hub?* subsection — the honest skip-list
  (LAN-only viewers; port-forwarders dialing the server's own :8097 listener
  directly) vs the buy-in list (no-inbound-port remote access, directory,
  sharing/invites, requests, federation). The phlix-docs hub journey is now
  linked where the decision is made, *Related repositories* grew the four
  estates actually referenced by this README (docs/ui/contracts/syncplay),
  and the HTTP API section stopped shipping readers into `src/Application.php`
  as the surface of record — `openapi.yaml` is (with the router-lockstep test
  named as why it can be trusted).
- **M19**: `&lt;subdomain&gt;` HTML entities inside a code span rendered
  literally — code spans don't decode; plain angle brackets now.
- **M20**: "see *Database migrations* above" pointed at a section that has
  never existed; the restore-table row now links the real *6. Run migrations*
  install step, with direction fixed (it is below, not above).

### Fixed — review hub Majors 14 + 15: the jargon wall gets a door; the naming trap gets renamed — 2026-11-02

- **M14**: new *Terms used in this document* section after the intro — every
  flagged term defined in plain words where the README first needs it: the
  four distinct credential classes that all got called "token" (session /
  enrollment / relay-bearer / invite), federation/peer/master/leaf/dial,
  SPA/JWKS (path pinned to the real `/.well-known/jwks.json`)/NAT/SNI/HLS/
  PKCE/backpressure/reaped/seam. "claim code" named as the glossing model.
- **M15**: `hub_deploy.md` promised a deploy guide and delivered the
  `@phlix/ui` asset-rebuild runbook. Moved (git mv) to
  `docs/ui-asset-rebuild.md` — its honest name — the self-apologizing preamble
  rewritten, a redirect stub left at the old path for stale bookmarks, and the
  README's *Updating an existing install* section (which never referenced the
  runbook at all) now links it. The "give the repo a real deploy guide" half
  of the finding is covered by the README's install/Docker/firewall/trouble-
  shooting chapters that the runbook used to be mistaken for.

### Fixed — review hub Major 13: the README finally gets a Troubleshooting section — 2026-11-02

- **M13**: the only "Troubleshooting" in the repo was four deploy-engineer
  items in `hub_deploy.md`. Added five symptom-first answers to the README —
  offline server (outbound-tunnel reality: check :8802 reachability, the
  `PHLIX_RELAY_*` side, TLS dial posture, audit-logged key refusals), the
  claim-code refusal table (404/410/409 + the `quota.exceeded` neighbor,
  600 s window, per-worker guess bucket — all lifted from the live
  `mapError()` arms), Watch Party unreachability (the plaintext-:8804
  mixed-content law with the honest note that the hub-local page ignores the
  `HUB_WS_URL` seam — Major 38, still open), 429/1013 semantics with the
  restart-required `server.rate_limit` dial, and the no-self-service-reset
  password story (admin console `reset-password`; last-admin recovery via
  `bin/phlix user:promote`).

### Fixed — review hub Majors 12 + 18: portal admin basics + the shipped-pages list, walked against the live nav — 2026-11-02

- **M12**: a portal admin who never touches env vars had no guide — everything
  they saw was one 10-line bullet. New *Portal admin basics* section: per-page
  table for member surfaces (routes read from `web-ui/src/main.ts`) and the
  admin console (backed by the actual `/api/v1/admin/*` registrations:
  dashboard/users/logs/settings/audit-logs/requests), plus a toggles table
  with the enforcement truth and the honest live/restart split — maintenance
  exemptions lifted from `MaintenanceGate::EXEMPT_PREFIXES`, the federation
  park-probe ≤60 s admission law, caps firing at redeem, the metrics +
  rate-limit restart pair, and the live-TTL mint-time resolver wiring.
- **M18**: the bullet claimed every signed-in user gets Federation +
  Federation Shares — both are `requiresAdmin` in the nav; and it omitted
  Watch Party, Security, and MCP tokens, which ship for everyone. List
  rewritten against `main.ts`; the Features list now names the watch party
  surface the SyncPlay bullet never mentioned.

### Fixed — review hub Major 11: the media-server pairing journey, written for humans — 2026-11-02

- **M11**: "Connecting a media server" read as an API-client script — step 1
  offered `POST /api/v1/server-claims/new` to a reader who cannot curl, step 2
  said "enter the code on the server" without naming any screen, and the code
  lifetime, failure paths, and success signal were absent. Rewritten as the
  two-sided handoff it is: the server-side pairing screen requests the code
  (format truth from `ClaimRequestHandler::generateClaimCode()` — 4+4
  uppercase, no 0/O/1/I ambiguity), the human types it into the hub's signed-in
  claim flow (legacy path `/claim-server`), redeemer-owns-pairing + the
  per-user cap refusal at redeem (`quota.exceeded`, reset `on_release`), the
  server's polling leg receiving the one-time enrollment material on
  `GET /server-claims/{claimId}`, the 600 s expiry with a fresh-code remedy,
  and the three distinct refusals the hub answers. The `PHLIX_RELAY_*`
  tunnel-config seam is named and pointed at the phlix-server README — the
  pm finding that hub-side docs never said *which side* configures the dial.

### Fixed — review hub Majors 9–10: exposure reality + the lockout-recovery CLI — 2026-11-02

- **M9**: the manual install had no firewall/exposure step while all four relay
  listeners hard-bind `0.0.0.0` (`RelayWorker.php:253`,
  `ClientRelayWorker.php:195`, `SyncPlayRelayWorker.php:444`,
  `FederationWorker.php:308`) regardless of `HUB_HOST`, and `ufw` rules only get
  opened when ufw is active (inactive ⇒ zero host filtering even on managed
  installs). New manual-install step 5 (*Firewall the exposure you just
  accepted*) states the per-port reality, the `HUB_HOST` blind spot, the
  8804/8805 conditional guidance, and an example policy; steps renumbered
  6–8 with TOC and cross-refs (§7→§8, step 6→7) carried forward.
- **M10**: `bin/phlix user:create|user:list|user:promote|user:delete` — the only
  recovery path when the last admin locks itself out behind
  `auth.signups_disabled` — were undocumented (CLI block listed only
  migrate/smoke/oauth). Added with option truth read from the command sources
  (`--email` required; `--password` prompt-or-stdin; `--revoke` demotes;
  `--force` does NOT bypass the last-admin guard; `--json` everywhere).

### Fixed — review hub Majors 5–8: README venue truths — 2026-11-02

- **M5**: "Expect roughly 15 s per test: each one re-applies all 35 migrations"
  contradicted `RealDatabaseTestCase` (S185): the chain is applied ONCE per
  PHPUnit process; each `setUp()` re-validates an `information_schema`
  fingerprint (~2 ms, drift forces rebuild) and pays only a 0.02 s replay plus a
  data reset. The paragraph and its "every test drops and re-creates" lead-in now
  describe the real cost model.
- **M6**: the Docker section never warned that the Ed25519 signing key — state
  #2 of the README's own three-pieces-of-state doctrine — auto-generates INTO
  image-internal `/var/www/html/config/` and dies with every container
  re-creation (all paired servers fail verification; federation peers refuse).
  Added the warning + single-file bind-mount remedy (`:ro`, readable by the
  `nobody` daemon). The state-table "path override" claim was also half-true:
  `config/server.php` ships no `hub_signing_key_path` key — the README now says
  plainly it is an operator edit read at `HubServicesProvider.php:179`.
- **M7**: none of the seven `HUB_UPDATES_*` envs was documented anywhere —
  including `HUB_UPDATES_CHECK_ENABLED` defaulting to **true** (unannounced
  per-poll egress to `raw.githubusercontent.com`). Full rows added to the
  Configuration reference with defaults and the measured deadline-vs-timeout
  rationale.
- **M8**: the rate-limit table advertised
  `PHLIX_HUB_RATELIMIT_CLIENT_RELAY_TOKEN_{MAX,WINDOW}` and
  `PHLIX_HUB_RATELIMIT_CLIENT_REQUEST_CREATE_{MAX,WINDOW}` — env vars read by
  NOTHING (grep-proven; every other row's env exists in `config/server.php`).
  The two rows now state the honest surface: `RateLimitProfiles::defaults()`
  literals, overridable only via a `rate_limit.<profile>` subsection in
  `config/server.php` (consumed generically by `CommonServicesProvider`).

### Fixed — review hub Major 4: checksum-divergence re-apply can no longer wedge the chain — 2026-11-02

- `migrations/041` records a comment-normalised md5 per applied file, and the
  runner RE-APPLIES any file whose on-disk checksum diverged (the documented
  self-heal path). Eleven legacy migrations contained bare `ADD COLUMN` /
  `ADD KEY` DDL that, once the schema already carried those objects, re-ran as
  error 1060/1061 — `MigrationRunner::applyFile()` rethrows, so a single edited
  legacy file would have bricked every subsequent boot migrate.
- Each unsafe statement in migrations 006, 007, 008, 012, 034, 036, 038, 039,
  041, 042, 046 is now wrapped in the 048-style `information_schema`
  PREPARE/EXECUTE guard (column probe via `COLUMNS`, index probe via
  `STATISTICS`; no-op arm is `SELECT 1`). One guard per original atomic ALTER:
  DDL is all-or-nothing, so the first named column's presence proves the whole
  statement already landed.
- Migration 034's header claim "the runner never re-runs them" was corrected to
  the 041-era divergence truth (it was the file most likely to hit it).
- 030's `MODIFY` statements were measured re-run-safe on MySQL (MODIFY is
  idempotent when the definition already matches) and deliberately untouched.
- Proven dynamically on a scratch MySQL 8: fresh full-chain apply via
  `scripts/run-migrations.php` = 35 applied, exit 0; each guarded file re-piped
  into the applied schema = rc 0 (guards no-op);
  `MigrationRunnerIntegrationTest` (incl. `testRerunningIsIdempotent` and the
  checksum-divergence tests) = 10 tests / 240 assertions OK; ledger-pin tests
  (`MigrationRunnerTest`, `MigrateCommandTest`, `RelayUserSettingsMigrationTest`)
  = 27 tests OK.

### Fixed — review hub Major 3: the extension-gate claim now says where the gate actually bites — 2026-11-02

- README *Requirements* promised "hard boot gates — the hub refuses to start
  without them". Measured truth: `scripts/assert-required-extensions.php` is wired
  into every CI PHP job (ci.yml:128/171/199/288/541) — never into `start.php`,
  `docker-entrypoint.sh`, the Dockerfile, or the installer; the boot path proceeds
  without the extensions and fails at first symbol use.
- The prose now states the enforcement points honestly (CI step; installer apt
  package list; container base image) and names the hand-host hazard explicitly,
  including the Alexa fail-into-400 symptom the script header describes.
- **Considered and rejected** (recorded so the next lane does not re-litigate):
  wiring the script into `start.php`/entrypoint. The script parses `$argv` for
  `--also=` additions (requiring it from boot would feed it `start.php start`), and
  the shipped container's completeness cannot be verified from this repo (its base
  is external `ghcr.io/detain/phlix-base`) — a fatal boot gate validated against
  neither is a bricked-container risk beyond a review-fix lane's remit. The composer
  `ext-*` declaration is likewise untouched: platform requirements change what
  downstream `composer install` resolves, which is not this entry's remit.

### Fixed — review hub Major 2: the two-hub federation pairing walkthrough is now written down — 2026-11-02

- **README.** New H2 **"Federation: pairing two hubs (operator walkthrough)"**
  (TOC entry included): the five ordered steps an operator actually performs —
  prerequisites (the `federation.enabled` gate and the `:8805` listener), reading
  one's own identity (`/.well-known/jwks.json` + `GET hub-config`, including the
  discovered truth that `public_key` in the config row is operator-maintained and
  is what `hub_hello` carries verbatim — the portal page does not fill it), the
  out-of-band URL+key exchange stated as the load-bearing first-trust law it is
  (registered-key substitution is the one collapse point; accepted encodings
  documented from `FederationHandshake::normalizePublicKey`: base64url/base64/hex
  → raw 32 bytes), master-registers-leaf-FIRST (the path lookup refuses unknown
  `hub_id`s — no self-service enrollment on :8805), the leaf's role flip
  (`role: "leaf"` + `is_active` is precisely what the dial loop gates on,
  `FederationPeerManager.php:412`), and the per-peer relay/admin-delegation
  toggles + the outgoing/incoming share-offer flow, plus how to read link state
  (`connected` only post-`hub_hello_ack`).
- **docs/websockets.md.** The :8805 ceremony section now points operators at the
  walkthrough and labels itself the wire reference (the pairing procedure was
  previously scattered across ceremony mechanics no admin would read top-down).
- Facts re-verified from source this lane (createPeer validation order and
  UUID-law `leaf_hub_id`, the path-segment refusal, hello's config-row key
  source, dial-role gating); nothing in this entry changes code or wire shapes.

### Fixed — review hub Major 1: openapi.yaml now documents the request bodies the hub actually consumes — 2026-11-02

- **The gap.** 130 operations, 9 `requestBody` blocks: every write endpoint's
  payload shape lived only in controller code, while the response side was
  pin-verified against the router (`OpenApiSpecMatchesRouterTest`) — the spec
  README/AGENTS.md sell as the "HTTP surface description" was one-sided.
- **The cure.** 30 `requestBody` blocks added, each derived from the handler
  read FRESH this lane (controllers, route closures, and the shared
  `HeartbeatDto`): auth login/refresh, admin users/quota/throttle/settings/
  updates, requests create/deny,
  shares create/patch (both trailing-slash aliases), invite-links (both
  aliases), server-claims/claim, heartbeat (camelCase shared-DTO shape
  incl. optional `hostnameCandidates`/`libraries`), and the full federation
  write surface (peers, hub-config, leaf-hub-id, relay/admin-delegation
  toggles, outgoing shares, admin delegations). The four server-proxy verbs
  carry the honest pass-through body (schema defined by the target server,
  not the hub).
- **Truthful absences.** The 22 remaining body-less write operations
  (path-only DELETEs, restart, redeem, approve/accept/reject, renew,
  relay-token, subdomain, claims/new) genuinely read no body — verified
  against their handlers — and stay that way in the spec.
- **Gates.** `yaml.safe_load` parses; redocly lint VALID with the identical
  38 pre-existing warning classes (`operation-4xx-response` census unchanged
  vs the committed file — zero new warnings); `OpenApiSpecMatchesRouterTest`
  + all three openapi-enum contract tests green (10 tests / 2511 assertions)
  — the router-bijection extractor reads the extended file with its fixed
  layout intact.

### Fixed — review hub C8/C9: watch-party refusal copy tells the truth and names the actor — 2026-11-02

- **C8** `web-ui/src/utils/watchPartyWire.ts` — the
  `syncplay.group_not_found` sentence claimed the user's party name was
  EMPTY, a diagnosis that cannot be reached: both empty-name cases
  (join and create) are intercepted client-side before any frame goes on
  the wire, so the relay only ever answers `group_not_found` for a NON-empty
  name whose party does not exist. New copy states the actual fact and the
  still-actionable instruction: "No party is open with that name — type the
  exact party name to join."
- **C9** `web-ui/src/pages/HubWatchPartyPage.vue` — the WS-error refusal
  pointed members at `docs/websockets.md`, a source-repo file they cannot
  open, and told them to "open" a listener only the operator can touch.
  The sentence now splits the audience: hub operators get the actionable
  check (listener running / port open), everyone else gets the only
  available move — ask the hub admin.
- **Bundle.** Served `public/assets/app/` regenerated with the change
  (`npm run build` from the committed lock — S253 equality holds; web-ui
  suite 136/0 and `vue-tsc` green beforehand; no test pinned the old
  sentences — the wire-code KEY pins in `tests/watch-party.test.ts`
  still pass untouched).

### Fixed — review hub C7: the installer and certbot hook no longer make TLS private keys world-readable — 2026-11-02

- **The hole.** `scripts/install.sh` chmod 644-ed the relay TLS **key** (and
  its resolved `archive/` symlink target) so the unprivileged relay worker
  could read it, and the certbot deploy-hook template re-applied
  `chmod 644 live/privkey.pem` + `chmod 644 archive/<domain>/*.pem` on EVERY
  renewal — any later operator hardening was silently reverted at the next
  renew. Any local account (a co-installed phlix-server web user, a cron
  foothold) could then copy the hub TLS private key: decryption and endpoint
  impersonation of relay/federation traffic. The same file already proved
  the better shape is easy: the HAProxy combined PEM sits at 600.
  (Probe bonus: the hook's `$ARCHIVE_DIR` lines were expanded to empty by
  the installer's own unquoted heredoc, so the archive leg never even ran.)
- **The cure (report-prescribed).** New dedicated system group `phlix-tls`
  owns key material at mode 640; the service user joins it.
  `phlix_ensure_tls_group()` (idempotent) runs from the cert-perm fixer, and
  the rewritten deploy hook converges on the same shape at every renewal:
  key files chgrp+640, public cert/chain/fullchain stay 644 (they are
  public), dirs keep +x traversal, and the combined HAProxy PEM law is
  untouched at 600. Runtime paths are written literally into the hook so
  the empty-variable trap class is gone; the generated hook's bytes were
  reproduced in a probe and pass `bash -n`.
- **Operational note.** Existing hub daemons pick the supplementary group up
  at their next restart (systemd resolves groups at spawn); fresh installs
  and `--update` wire it in directly.

### Fixed — review hub C6: worker `count` is not a knob — process-local topology now fails loud — 2026-11-02

- **The law.** All four WS workers (`RelayWorker` :8802, `ClientRelayWorker`
  :8803, `SyncPlayRelayWorker` :8804, `FederationWorker` :8805) keep their
  authoritative connection topology in PHP statics — `$connTunnels`,
  `$connServerIds`/`$liveConnections`, `$clients`/`$rooms`/`$roomHosts`/
  `$roomPlayback`, `$connHubIds` plus the `FederationRelayController` and
  `ClientMountController` registries. Workerman forks `count` children that
  each inherit a COPY: at `count > 1` the processes irreconcilably disagree
  about which tunnels/mounts/watch groups exist and every "global" rate
  limiter silently becomes a per-N-th share (the `RateLimitProfiles` law:
  one worker process == the global budget). The knob was unsound while
  silently accepted; every real call site passes 1.
- **The cure.** New `src/Common/Support/ProcessLocalTopology.php` —
  `assertSingleProcess(int $count, string $workerName)` throws
  `RuntimeException` naming the worker and the offending count unless it is
  exactly 1. Wired into all four constructors (earliest possible boot
  failure, before any socket or fork). No config surface changed; no wire
  shape touched.
- **Pins.** `tests/Unit/Relay/ProcessLocalTopologyTest.php` (9 tests):
  the pure guard law (accepts 1; rejects 0/2/-1 naming worker + count), the
  per-worker wiring for all four constructors (count 2 refuses to build —
  wiring, not theater), and that count 1 still builds each worker. Blessed
  into `scripts/parallel/test-durations.json` at its measured serial time.

### Changed — @phlix/ui v0.99.12 → v0.99.13 re-pin + served /app regen (tag-wave C2-hub) — 2026-11-02

- **The pin.** `web-ui/package.json` moves the tag-form tarball pin
  `v0.99.12 → v0.99.13` (tag object `ff9c1f91`, peel `e30bae9f` — the ui
  repo master tip at cut time). The lock regenerates MINIMAL: `npm install
  @phlix/ui` under the CI-pinned toolchain (node 24.20.0 + bundled npm
  11.19.0, `NPM_CONFIG_USERCONFIG=/dev/null`) moves exactly 4 lines
  (root echo URL, ui version, resolved URL, integrity) and the result is
  idempotent under `npm ci`. The integrity byte-matches the server lane's
  lock line for the same tag; the nested git-pins HOLD — contracts
  `v0.5.4` → `c491985317ac9844bcf24caea2f3af6dea556fe1`, syncplay `v0.1.6`
  → `081687742cdf03e8e362548de231bd0e45413d6b`, each re-verified against
  the live tag peel the same hour. The installed `dist/` is byte-identical
  to the freshly-fetched tag tarball (`diff -r` empty).
- **What v0.99.13 carries.** The Select.vue internal template-ref rename
  (`open → isOpen`, the ui-side `vue/no-dupe-keys` cure — an internal
  identifier the minifier never preserves, so no runtime string
  discriminator exists) plus the toolchain-era dist rebuild from the owner's
  dependency refresh. No API, no wire, no exports moved.
- **S181 acceptance.** `php scripts/report-ui-pin-skew.php` measured RED at
  parent `fb84a368` (exit 1, 3 blocking rows: hub + windows + tizen all
  STALE once the tag went live); after this re-pin the hub row is OK.
  DISCLOSED EXTERNAL: `phlix-windows-client` and `phlix-tizen-client` still
  pin v0.99.12 on their origin masters, so the hub CI `UI Pin Skew` job
  keeps its two STALE rows (2 blocking) until those lanes land — the same
  errors reproduce running the reporter at this commit's parent, where the
  hub's own last push predates the tag and stayed green. This change
  deliberately touches no sibling repo.
- **Era currency (M-HUB-12).** `web-ui/tests/ui-pin-currency.test.ts`
  reddened the two version-coordinate docblocks it gates —
  `src/i18n/index.ts` ("SHIPS the locale bundles") and
  `src/components/HubPageHint.vue` (PageHint runtime-barrel posture) — both
  rotated to v0.99.13 and re-verified against the resolved bytes (locale
  catalogs present at the main entry; `PageHint` still on
  `dist/phlix-ui.js`, still unnamed in `dist/index.d.ts`). Three further
  current-pin statements rotated per the c4c5fb82 precedent with their
  coordinates re-verified unmooved: `src/utils/shareLiveness.ts`
  (`safeHref` at `dist/index.d.ts:218`), `src/utils/watchPartyWire.ts` and
  `src/pages/HubWatchPartyPage.vue` (`buildHubRelayUrl` /
  `HUB_SYNC_PLAY_PORT` at `dist/index.d.ts:16`). web-ui `node --test`:
  136/136, baseline-exact.
- **The served bundle.** `public/assets/app` rebuilt from the new lock
  under the CI toolchain: 198 files (count stable), aggregate md5
  `c74bff5e41fbafa762cfcbf495f9cecc → cae2407a4408606149477d2fc43feeb5`
  (sorted-path md5-list pipeline; the BEFORE figure recomputed from the
  committed blobs reproduces the recorded bb7a35c9-era number, proving the
  method matches history). Determinism proven: two consecutive clean builds
  byte-identical (list diff 0). Churn: 167 content-hash chunk rotations + 2
  name-stable in-place files (`.vite/manifest.json`, `index.html`) + 29
  byte-ident. The `index.html` reference table carries the era swap (entry
  `index-CnrKvAPv.js → index-CHV02oiR.js` plus the full ui component-chunk
  fleet). No version strings exist inside JS chunks; the era docblock text
  rides only the entry chunk's sourcemap `sourcesContent` — which is also
  why the pre-rotation first build differed from the final pair.
- **Local gates.** Targeted PHP (`--filter
  'UiPinSkew|SpaBrowser|StaticAssetCache|SpaBundle|RuntimeNpmGuidance|IntegrationDbCiWiring'`):
  OK 74 tests / 329 assertions. Full parallel `Unit,Integration` against a
  throwaway host-network MySQL 8.0 (the NAT port-map is broken on this
  docker host — `--network=host` venue only): merged 5373 tests / 46231
  assertions / 30 skipped, WALL 111.3s. One bucket reddened on
  `RelayProxyBridgeTest` with `Class "Swoole\Coroutine" not found` — host
  venue (the extension exists at `/usr/lib/php/20230831/swoole.so` but is
  unloaded in the host CLI; CI's setup-php loads it): the same file is
  OK 17 tests / 56 assertions under `php -d extension=swoole`, and this
  lane's diff contains zero PHP files.

### Fixed — INCIDENT playjump hub twin: the relay echo now ADVANCES the group anchor (cures the :8804 watch-party rubber-band) — 2026-11-02

- **The symptom and the cause.** A playing group's stored anchor moves only
  on host play/pause/seek writes. `handleCanonicalPlaybackSync` echoed that
  RAW frozen value every ~5s, so drift-correcting clients watching for
  "play" kept re-seeking backward to the stale position — the rubber-band
  incident (the `:8804` relay echo is the new-server-cause path in the era
  report). This mirrors the landed server cure `86427c6d` (phlix-server)
  verbatim in semantics: one reference tick, exact milliseconds;
  quantization and the raw drift/predicate split stay REJECTED on record
  there, inherited here.
- **The cure.** `advancedPlaybackPosition(?array $anchor, bool $isPlaying,
  int $nowMs)` — playing: raw anchor + max(0, nowMs − anchor stamp), exact
  ms; not playing: the raw anchor unchanged. The stamp ALREADY rides the
  hub's `playbackAnchor()` shape, so there is NO new persisted field and no
  serialize bridge (the server's `playback_position_at_ms` mirror leg has
  no hub analogue: hub room state is process-local and swept with the
  room). `handleCanonicalPlaybackSync` reads ONE tick and both the echoed
  `position` and `server_time` ride it — a frame can never carry a position
  and a clock that disagree. No duration clamp: the relay never inspects
  media and its honest `current_media_duration` is 0 (a 0-clamp IS the
  rubber-band). The snapshot surfaces (join `group_state`/`room_state`,
  `group_list`) keep answering the RAW anchor by design — scope is the echo
  chain only.
- **Wire law.** Zero payload keys added/removed/renamed, zero new error
  codes; the documented `:8097`-vs-relay `server_time` scale deviation is
  untouched.
- **Tests.** New `tests/Unit/SyncPlay/SyncPlayRelayEchoAdvanceTest` (8
  cases: five convictions — red at parent `de19413e` with the frozen echo,
  green at cure — plus paused/never-played/future-stamp guards and the
  float-anchor truncation law), driven through the real worker `onMessage`
  with genuine timing; the anchor-stripped mutant reddens EXACTLY the five
  convictions. Disclosed golden moves (exact-echo pins that survived only
  on sub-ms play→sync accidents): three `assertSame`s in
  `SyncPlayRelayCanonicalDialectTest` (90000 room-truth, 4242 refusal law —
  it measured a real 1 ms drift at cure —, 60000 ms-scale) become bounded
  pairs that keep each law mutation-toothed (the 555 spoof and the refused
  99999 bare-write mutants still convict). Doc currency: the echo rows in
  `docs/websockets.md` and `openapi.yaml` now name the advanced position.

### Fixed — M-HUB-16 review-carried minors (r1): the "precedes with 429" docblock typo cured at both shipped sites, and the pin-count phrasing forward-recorded — 2026-10-31

- **The ask.** Review `fixlog/M-HUB-16__r1.md` (verdict SHIP) banked four
  non-blocking P3 findings. Fix-now class: **P3-3** — a docblock typo,
  "StreamLimitMiddleware *precedes* with 429", at the two shipped sites
  (`src/Http/Controllers/ServerProxyController.php:1142` and `:1363` at
  today's tip; the review's `:1130`/`:1351` are the `133b0d84`-era
  coordinates) where "proceeds" was intended. The r1's own correction to r2
  stands: exactly 2 sites, both code comments — the CHANGELOG carries zero
  (grep-measured; the r1 disambiguation is re-verified at this tip).
- **The cure.** Both comments now read "proceeds with 429". Provable
  comment-only diff; the server-side `StreamLimitMiddleware.php:139`
  precedent the sibling note cites stays coordinate-rot-safe (the shipped
  docblocks name the file, not a line). **P3-1 forward-record (no rewrite
  of history):** the 2026-10-29 entry's "the four nested-shape pins flipped
  to the new law (plus the two S247 byte-stream twins)" reads additively but
  the measured truth is 4 flipped in total, of which 2 ARE the S247
  byte-stream twins (the parenthetical names a subset, not an addition —
  r2 and r1 agree). Per the estate's verbatim-history law the historical
  entry is NOT rewritten; this record is the amendment. **P3-2 listed, not
  touched:** the `tests/VersionTest.php` trailing-comma carry in
  `test-durations.json` is inside a blessed generated ledger — the standing
  law rotates such figures only from a measured re-bless, and the entry's
  own note says the cache regenerates on the next blessed run; a hand-edit
  would violate both. **P3-4 listed, no repo surface:** the `:142` vs `:139`
  plan-cite drift lives only in the lane's `__fix.md` and is already
  disclosed there; shipped code is coordinate-free.
- **Gates.** `php -l` clean on the changed file; diff is provably
  comment-only (both changed lines are `//`/`*` prose). Targeted
  `--filter 'AdmissionEnvelope|ServerProxyController'` serial (S439 — hub
  suites only, no server venue fired, no MySQL needed): green, counts in the
  report below. phpcs `--standard=PSR12` and `--standard=phpcs.xml.dist` on
  the changed file both rc 0. phpstan prod on the changed file [OK]
  (comment-only). No wire, contract, openapi or SPA surface touched — md5
  trio cannot move. Historical CHANGELOG verbatim, forward entry prepended
  [review M-HUB-16__r1 carried minors].

### Fixed — rider W16 R-HUB-16: the claim body cap's docblock states its true scope — the byte floor guards the public `newClaim` POST only; the sibling `claim()` is deliberately uncapped (r1's "claim POSTs" plural was phrasing overscope, adjudicated in M-HUB-13__r2 minor-1) — 2026-10-30

- **The ask.** Rider R-HUB-16 (from fixlog/M-HUB-13__r2.md non-blocking
  minor-1): the r1 ask said "claim POSTs" (plural) but only `newClaim`
  carries `MAX_CLAIM_BODY_BYTES`; mirroring the cap onto `claim()` was
  offered "for uniformity", not as security debt. The reviewer's own
  conviction was phrasing — `claim()` is AuthMiddleware-guarded, extracts the
  scalar `claim_code` and pays the 60/60s bucket before any DB work, leaving
  no list-walk/INSERT-amplification surface for a cap to bind; M2's actual
  charge (public `/new`) is fully closed.
- **The cure (prose-truth leg, minimal per the ask's "optionally").** The
  constant's docblock now names the endpoint it guards and records the
  decline of the optional mirror with its reasoning; `claim()`'s docblock
  carries the matching cross-reference so a future reader cannot re-misread
  the scope at the sibling path. Zero bytes of behavior: the 400 `invalid_payload`
  envelope, the `Request body exceeds 16384 bytes.` message and every wire
  contract are untouched; the openapi and the frozen contract trio were not
  edited (md5s cannot move — docblocks are not wire).
- **Gates.** `php -l` clean; diff is provably comment-only (every changed
  line matches the docblock pattern). Targeted `--filter
  'ServerClaim|ClaimRequest|ClaimAudit'`: 75 tests / 1778 assertions,
  Skipped 2 (pre-existing venue skips), exit 0. phpcs bare PSR12 and
  `phpcs.xml.dist` on the changed file both rc 0; S299 corpus gate 603 files
  0E/0W. Contracts `verify:cites` remains the parked re-anchor debt (76-red
  era, owner-disclosed by the W15 landing same law); this change adds +10
  net lines to `ServerClaimController.php` above the cited arms, handing the
  next currency sweep a slightly larger but strictly mechanical shift. S439
  respected (no phlix-server unit run in flight); own-port docker MySQL was
  never needed — no integration DB site matched the filter. TZ: runs landed
  22:5x–23:0x UTC, outside the 00:00–04:00Z skew window.

### Fixed — rider W15 R-HUB-15: the `syncplay_playback_sync` echo's `member_id` stamp typed `?? null` into a NON-NULLABLE wire field — the fallback now stamps `''`, the value the shared client already degrades to — 2026-10-30

- **The ask.** Rider R-HUB-15 (from fixlog M-SYNCPLAY-08__r1 O3): "hub
  stamps `member_id` as `$roomHosts[$room] ?? null` — can wire-null while
  PlaybackSyncPayload.member_id is `string`". The contract is explicit:
  phlix-syncplay `src/messages.ts:329` declares `member_id: string` with no
  null arm (contrast `group_state`'s `host_id: string | null` at :158 —
  that emitter is legally nullable and stays exactly as it is). The stale
  :1674 coordinate had moved; the live stamp site is
  `handleCanonicalPlaybackSync`.
- **The reachability, honestly stated.** The join/leave/elect invariant
  keeps a host on every room with members — the first joiner is stamped
  host, a host's leave re-elects while members remain, and an emptied room
  loses the whole entry — so the null arm was a DEAD branch that typed a
  contract-violating shape into the builder, not a live wire defect.
  The client-side degradation law (`senderId ?? ''`, phlix-syncplay
  `src/client.ts:1435`) already absorbed it; this cure moves the truth
  onto the wire instead of into the consumer.
- **The cure.** `?? null → ?? ''` at the one stamp site, with the law
  recorded in the method docblock. Meaning-preserving for every consumer
  (`''` is exactly what a degraded non-string stamp already became),
  contract-conforming on the wire. One new pin reaches into the static
  map via reflection to force the defensive state and asserts the echo —
  decoded AND raw-JSON (`"member_id":""`, never `null`) — reaches every
  member; red at parent ("Failed asserting that null is identical to
  ''"). The rider's server-side twin (phlix-server `SyncPlayManager`
  echoes `getHostId(): ?string` and CAN wire-null) is out of this repo's
  custody — reported to the orchestrator, not touched here.
- **Gates.** Contract trio frozen and byte-verified (error-codes 40c1da48,
  route-manifest 91579683, mcp-scopes 8c92c070; S280 parity + claim-oracle
  tests re-run green 9/41). S439 serial targeted only: canonical dialect
  file 32→33 tests / 417 assertions exit 0; SyncPlay unit family
  139/894 exit 0. S299 phpcs corpus 603 files 0E/0W; bare PSR12 on both
  changed files exit 0; phpstan full corpus [OK]; psalm (docker
  php:8.4-cli venue, `--network=host`) shows the SAME 8 test-file baseline
  errors at the expected +1/+53 line shifts — zero introduced, zero in the
  touched src file. contracts `verify:cites` drift count unmoved by this
  change (76 at parent tree = 76 at tip tree; no cite names
  SyncPlayRelayWorker.php — the set is the standing hub/server re-anchor
  debt, disclosed for the contracts lane). No DB was needed: the
  `phlix_rh15*` scratch venue never fired. Docs/openapi prose untouched —
  "`member_id` = the host" stays true for every ordinarily-reachable
  state. TZ-window note: runs at 22:1x–22:4x UTC, outside the 00:00–04:00
  host-vs-MySQL date-skew window; the targeted suites are clock-neutral
  unit tests anyway.

### Fixed — rider W14 R-HUB-14: the legacy `Invalid server_name`/`Invalid version` markers rode mapError's 500 default arm — one added `invalid_payload` arm makes payload-shape refusals answer 400 as the endpoint's registered family — 2026-10-30

- **The ask.** Rider R-HUB-14 (queue): "one-arm mapError addition owed to
  minors sweep" — fixlog M-HUB-13__r2 #5 had named exactly this residual:
  `ClaimRequestHandler::validateClaimRequest` throws the two legacy field
  markers (`serverName` empty or > 255 bytes; `version` empty or > 32
  bytes) and `ServerClaimController::mapError`'s match carried no arm for
  them, so a caller payload-shape refusal answered `HUB_INTERNAL_ERROR`.
- **The cure.** One mapError arm beside its M-HUB-13
  `HOSTNAME_CANDIDATES_INVALID` neighbour: both markers now answer
  `400 invalid_payload` / `Bad Request` naming the bounds — the family the
  endpoint's `fromPayload` catch already speaks; zero new wire codes, frame
  shape unchanged. `testNewClaimMapsLegacyFieldMarkersToInvalidPayloadFrame`
  pins both markers through the real route (red per marker if the arm is
  stripped); the handler's neighbour comment sheds its now-false "NOT the
  legacy … strings that ride the 500 default arm" contrast; the
  `/server-claims/new` openapi prose lists the two field bounds among the
  `400 invalid_payload` set (prose-only — schema/type/path/enum untouched,
  per the 4578711f/9589773e precedent).

### Fixed — riders W13 R-HUB-13: the managed installer now SEEDS the SyncPlay seam — domain-bound installs emit `HUB_WS_URL` + `HUB_WS_PATH` so seam-aware clients ride the managed route with no operator step; the portal-bundle wiring stays the disclosed rider it was scoped to be — 2026-10-31

- **The ask.** Review M-HUB-11__r2 (seam-rider): "emit the seam env in the
  installer AND route the portal dial through it — bundle rebuild, out of
  scope here." This lane lands the installer half; the bundle half stays
  disclosed (portal rebuild, v0.99.12 wave) — the rider named it out of
  scope at birth and the queue title repeats the exclusion. R-HUB-12's
  manual-door paragraphs stay true as the door for the classes the
  installer does not seed; only the "writes no `HUB_WS_URL`/`HUB_WS_PATH`"
  framing flips, forward-corrected here and in the two docs sections.
- **The cure.** `scripts/install.sh`: new `phlix_ensure_syncplay_seam_env_hub
  <mode tls|http> <domain or empty>` (mirrors the fragment writer's
  signature), called once inside the managed branch right after the
  certbot/fragment chain — deliberately NOT from the env heredoc, because
  the certbot-failure branch flips `TLS_ENABLED` after the heredoc wrote
  the file; at the call site the state is final, so the seeded scheme
  matches the frontend the fragments actually built: `wss://<domain>` under
  TLS, `ws://<domain>` on plain-HTTP managed (the managed frontend that
  actually routes it, not an assumed 443), with `HUB_WS_PATH=/syncplay` —
  the path the fragment genuinely serves. Emission goes through
  `phlix_ensure_env_key`, the same non-destructive idempotent primitive the
  HUB_RELAY_TLS* block uses: an operator's non-empty value is never
  overwritten, re-runs are no-ops. Never seeded, by design: blank-domain
  managed and `--no-proxy` installs — the installer cannot name an origin
  clients actually reach there, and seeding a wrong-but-valid URL would
  strand seam-aware clients worse than the legacy direct law. The internal
  `phlix_valid_hostname` re-check is defense in depth mirroring the
  fragment writer's choke guard: unreachable today (that writer dies on a
  bad `$DOMAIN` long before this call), a skipped seed is legacy behavior.
- **Docs forward-corrections.** README.md's managed-HAProxy SyncPlay
  paragraph and `docs/websockets.md`'s "Getting there" now state the three
  classes — seeded (domain-bound managed), never-seeded (no-domain managed,
  `--no-proxy`, with the hand-set door), and the portal bundle that
  consults no seam until the bundle rider lands; the env table's
  `HUB_WS_URL`/`HUB_WS_PATH` defaults name the seed. Historical entries are
  verbatim (history rule) — this entry is the forward correction.
- **Gates.** Shell + markdown only — zero PHP, zero openapi touch (the
  frozen contract artifacts cannot move on this diff, and none tried);
  `bash -n` OK; shellcheck parity vs parent: identical 67-line report,
  identical code census. NEW extracted-function probes over the shipped
  installer text (R-HUB-11 precedent): 13 legs — tls→`wss://`, http→
  `ws://`, both comments carried, blank domain writes nothing, newline
  injection refused with the file byte-identical, operator value preserved
  while only the missing path appends (no dup), second run a byte-noop,
  blank `KEY=` healed not duplicated, certbot-flip realism — all green;
  mutation teeth: neutering the scheme branch reddens the tls leg.
  `SharedUiControllerCspTest` re-run green (39 tests, 136 assertions)
  attesting the seeded values are exactly what `configuredSocketBaseUrl/Path`
  grammar accepts. phpstan/psalm N/A (no PHP changed); S439 honored
  (targeted attestation only, no suites run concurrently).

### Fixed — riders W12 R-HUB-12: the SyncPlay seam discussion now states the manual escape hatch that ships today — hand-setting `HUB_WS_URL` + `HUB_WS_PATH` in `/etc/phlix-hub.env` steers seam-aware clients onto the managed route without the rider — 2026-10-31

- **The observation.** Review M-HUB-11__r2 (m1): the rider framing —
  "nothing the managed installer emits steers a shipped browser onto it" —
  kept every printed sentence true, but the docs omitted the today-existing
  MANUAL door: an operator who hand-sets `HUB_WS_URL` + `HUB_WS_PATH` in
  `/etc/phlix-hub.env` gets ui-seam clients onto the managed `/syncplay/`
  route WITHOUT the disclosed bundle-wiring rider (only the hub portal's own
  bundle still couldn't — it never consults the seam, already documented
  law). "A future touch could state the manual-env option." This is that touch.
- **The cure (prose-only, two files).** The seam paragraph in README.md
  (managed-HAProxy SyncPlay section) and the "Getting there" paragraph in
  `docs/websockets.md` each gained the escape-hatch sentences: the two vars,
  `/etc/phlix-hub.env`, the restart requirement (the systemd unit sources the
  file via `EnvironmentFile` — install.sh), the fail-soft grammar-validation
  law with a pointer to the README env tables, and the explicit
  seam-aware-vs-portal-bundle split. No existing sentence was moved or
  reworded; the installer-emits framing stays true because the new prose
  names itself as the manual (non-installer) path.
- **Truth probes at tip before writing.** `getenv('HUB_WS_URL')` at
  `SharedUiController::configuredSocketBaseUrl()` :248 and
  `getenv('HUB_WS_PATH')` at `configuredSocketBasePath()` :284; emission as
  `window.__PHLIX__.wsUrl/wsPath` in the shell bootstrap (:131-:132, :148);
  invalid → `null` fail-soft (grammar + port-range check, docblock-stated);
  `ENV_FILE=/etc/phlix-hub.env` and `EnvironmentFile=${ENV_FILE}` at
  install.sh :29/:1832. No test pins the touched paragraphs (the seam's test
  coverage, `SharedUiControllerCspTest`, pins the CODE behavior).
- **Gates.** Docs-only diff — zero PHP, zero openapi touch (contract freeze
  held: the registry/manifest/scope md5s cannot move on a markdown diff);
  `SharedUiControllerCspTest` re-run green (39 tests, 136 assertions) to attest the prose
  matches the pinned seam behavior; markdown paragraph flow verified
  (insertions mid-paragraph, no fence/heading/table structure moved).

### Fixed — riders W11 R-HUB-11: the managed-install domain is validated before it reaches the HAProxy fragment — 2026-10-31

- **The ask.** Review M-HUB-11__r1 minor m3 logged the pre-existing gap
  verbatim: "pre-existing DOMAIN flows unvalidated into the fragment's
  `hdr(host) -i ${dom}` acl (pre-dates this commit; queue-material, not
  this lane's debt)". The `--domain` value (CLI flag or prompt answer) was
  interpolated verbatim into the generated `phlix-hub.cfg.fragment`; a
  newline or space in it writes operator-unintended config lines into the
  managed front-end, and the /syncplay/ + /relay/federation/ routes made
  that fragment worth more than it once was.
- **The cure (shell-only, zero PHP).** New `phlix_valid_hostname` helper —
  RFC 1123 grammar (letters, digits, hyphen, dots; hyphen never
  label-edge; optional trailing dot; single labels stay legal for LAN
  installs). Guarded at two layers: the input path dies right after the
  `prompt DOMAIN` step, before certbot / env-file / systemd work begins on
  a malformed name, and `phlix_haproxy_write_fragment_hub` re-checks at
  the choke — the `phlix_haproxy_migrate_if_needed_hub` path feeds it
  `HUB_PUBLIC_DOMAIN` from the operator-editable env file, which no
  prompt-time check ever covered. Blank domain stays legal (it selects the
  unguarded route variant); `${mode}` and the backend targets remain
  script-internal constants, untouched.
- **Gates.** `bash -n` pass; shellcheck at exact parity (one pre-existing
  SC2120, zero new findings from this diff). Extracted-function probes:
  13 grammar cases accept `hub.example.com` / trailing-dot / single-label
  / uppercase and reject space, newline-injection, underscore, `a..b`,
  semicolon, backtick, slash, brace, leading-hyphen; the writer choke dies
  with a named refusal BEFORE creating the fragment dir on a
  newline-injection dom (tls variant too); http/tls happy paths still write
  their 1/2 `hdr(host) -i` acl lines. No PHP in the diff → PHPUnit/phpstan/
  phpcs corpora inert (S439: hub and server suites never run concurrently —
  nothing here runs either); frozen contract artifacts untouched; no test
  pins installer bytes (the four `install.sh`-mentioning tests are
  fixture strings/comments).

### Fixed — riders W9b R-HUB-09: the deploy surfaces document the CORS allowlist knob — 2026-10-31

- **The ask.** M-HUB-09__fix's own closing line deferred it: "docs/systemd
  unit templates gain the knob, or a windows-client follow-up" — rider
  R-HUB-09 (orchestrator chose the provider-side docs option). Truth at the
  venue: `PHLIX_CORS_ALLOW_ORIGINS` lived only in code
  (`src/Http/CorsPolicy.php`) and `openapi.yaml` §"Cross-origin (CORS)"; the
  README's Security & posture envs table and BOTH systemd unit templates
  (the README inline copy and its canonical generator, `scripts/install.sh`)
  never named it — an operator following the deploy docs could not discover
  that desktop hub-mode CORS is a documented, opt-in knob.
- **The cure (docs+template prose only; zero PHP).** Posture-table row:
  default-deny semantics, comma-separated exact-lowercase grammar, LOUD-at-
  boot malformed-entry rule, boot-scoped restart requirement, echo-never-
  wildcard + never-credentials posture, the deny≡unknown-path 404
  no-oracle law, the `app://-` desktop hint, and the honest scope limit —
  the position law means the knob opens cross-origin preflight for the
  PUBLIC control endpoints, not authed REST (authed routes answer the auth
  challenge first; desktop authed traffic rides the CORS-exempt relay
  WebSockets; the same-origin `/app` portal never preflights and needs
  nothing). Both `[Service]` blocks gained a commented
  `#Environment="PHLIX_CORS_ALLOW_ORIGINS=app://-"` exemplar with the same
  posture note — commented, so the shipped default stays deny-all.
- **Gates.** `bash -n scripts/install.sh` green; targeted phpunit
  `--filter 'HubRestart|Cors'` green (the restart test's ExecReload/unit
  assertions re-executed against the final heredoc bytes); diff surgical
  (README +10, install.sh +9, CHANGELOG only) — no code paths, no wire,
  no openapi, contracts law untouched by scope.

### Fixed — riders W8 R-HUB-08: the relay-token mint `@return` names the whole 201 payload — 2026-10-30

- **The truth.** M-HUB-08__r2 (Notes) disclosed it: `ClientRelayTokenController::mint()`'s
  `@return` claimed `{token, expires_at}` while the shipped 201 body carries
  `{token, expires_at, server_id}` (status(201)->json at the method's tail —
  r1 MINOR-3 had already re-confirmed the three-key wire shape). Docblock-only
  cure; no behavior, no wire change, no new codes.
- **Gates.** Targeted `--filter ClientRelayTokenControllerTest` green
  unmodified (docblock is prose; no test pinned the stale pair); phpcs BOTH
  surfaces exit 0 on the changed file (repo config + bare PSR12 — the ScopeIndent
  law). S439 respected: targeted suites only.

### Fixed — minors W-min48 (M-HUB-12): the i18n docblock's own pin coordinate, made self-enforcing — 2026-10-30

Review queue `MINORS_QUEUE.md` batch W-min48, closing the hub minors vein
(W-min40..48).

- **M-HUB-12** — `web-ui/src/i18n/index.ts` described its own `@phlix/ui` pin
  as "the `v0.99.5` release tag" while `web-ui/package.json` pins `v0.99.10`;
  the wiring it documents was verified good, only the coordinate prose had
  drifted through two re-pin cascades — and this is precisely the file a
  platform integrator reads to decide which locales ship where. The same
  sweep found one sibling drift (`HubPageHint.vue` claiming "the vendored
  v0.99.9 pin"; its package-boundary claim re-verified true at v0.99.10 —
  `PageHint` is still a hashed-chunk-only export there, absent from
  `dist/index.d.ts`). Both coordinates are now current, and the rot class is
  pinned by a new tripwire, `web-ui/tests/ui-pin-currency.test.ts`: every
  version-coordinate line in each named docblock must equal the tag parsed
  from `package.json`, so the next cascade that bumps the pin without
  refreshing the prose reddens `npm test`. Red-then-green measured: against
  the stale tree the two new tests failed naming both drifted lines
  (v0.99.5 / v0.99.9 vs pin v0.99.10); after the cure, web-ui suite 134 →
  **136 pass / 0 fail** (+2 exact). Because the src comments live verbatim in
  the bundle's sourcemap `sourcesContent`, the served SPA was rebuilt from the
  committed lockfile (npm11 venue) and re-vendored: 59 chunk renames (import-
  hash cascade, content-hash prefixes unchanged — the min47 precedent shape),
  210 files on disk == 210 tracked, determinism ×2 aggregate md5
  `e9896f47613ddb065c4b128d91d74bfa`; zero PHP diff, so the contract-freeze
  fixtures (route-manifest `91579683…`, error-codes `40c1da48…`) are
  byte-ident and openapi/route/error-code wire law is untouched.

### Fixed — minors W-min47 (M-HUB-05, M-HUB-10, M-HUB-30): a create door for shares, a declared browser floor, and a hub-wide body cap — 2026-10-30

Review queue `MINORS_QUEUE.md` batch W-min47, three items, all cured in-hub.

- **M-HUB-05** — the Shares page could only list and revoke: `POST /api/v1/me/shares`
  existed API-only, and creating a grant meant detouring to Invite Links and hoping
  the recipient signed up. A hub-local `ShareLibraryCard.vue` (mounted in the
  `HubManageSharesPage` wrapper above the vendored list) rides only endpoints the hub
  already serves — `GET /api/v1/me/servers`, `GET /api/v1/me/libraries?server_id=`,
  `POST /api/v1/me/shares` — with the server's own permission vocabulary
  (`read`/`readwrite`) and curated sentences for the four refusals `createShare`
  answers with; the unregistered-email refusal routes to the invite-link door
  instead of dead-ending. Wire law lives in pure `utils/shareCreate.ts`
  (parse boundary, exact payload keys); `web-ui/tests/share-create.test.ts`
  cross-pins curated codes ⊆ controller `memberError` set, the collaborator-limit
  sentence ≡ `QuotaFrames::COLLABORATORS_TEXT`, option values ≡ the `LibraryShare`
  constants, and the called endpoints against the registered router paths.
- **M-HUB-10** — the portal had no declared browser floor: an empty mount div plus
  Vite's *default* target meant a below-floor browser rendered a silent white page.
  `web-ui/vite.config.ts` now declares `build.target: 'baseline-widely-available'`
  explicitly (≈Chrome/Edge 107+, Safari 16+, Firefox 104+ — the Vite 8.1.5 default
  pinned as a decision, so a future major moving the floor is a reviewable edit),
  and both index shells (template + committed served bundle) carry a boot
  placeholder + `<noscript>` line naming the floor; the Vue mount replaces the
  placeholder, a browser that cannot run it reads WHY. SPA rebuilt ×2 (aggregate
  md5 equal — S253 gate posture). Pinned by `tests/Unit/Http/SpaBrowserFloorTest.php`
  (red on the pre-cure tree, green on the cure — honest before/after recorded in
  the W-min47 report) and the README's spa-bundle gate section.
- **M-HUB-30** — nothing bounded inbound HTTP bodies: every `/api/v1` payload (the
  claim trio is PUBLIC) was materialized per the vendored Workerman
  `$defaultMaxPackageSize` — 10 MB per request, a paid-by-the-hub heap window.
  `Application::MAX_REQUEST_BODY_BYTES` (1 MiB — every real hub payload is
  kilobytes) is now enforced twice: the HTTP worker's `onConnect` sets
  `maxPackageSize` so over-cap bytes never get parsed, and a dispatch-boundary
  guard answers the registered `invalid_payload` code with a clean 413 before the
  maintenance gate and before any handler reads the body (zero new wire codes).
  `tests/Unit/Http/HttpRequestBodyCapTest.php` pins the value, the predicate at
  boundary (at-cap passes, cap+1 refused), the wiring order, and a constructed
  `TcpConnection` showing the 10 MB vendor default the cure displaces.

### Fixed — minors W-min46 (M-HUB-02, M-HUB-23, M-HUB-27, M-HUB-28, M-HUB-36, M-HUB-38, M-HUB-39, M-HUB-41): a closed tunnel whose backpressure timers outlived it, an unthrottled request queue, an existence oracle on the proxy, and the :8804 wire that accepted everything — 2026-10-30

Review queue `MINORS_QUEUE.md` batch W-min46, eight items, all cured in-hub.

- **M-HUB-02** — `Tunnel::onServerClose()` cancelled only the global drain
  timer; the per-episode server/client backpressure timers (30 s one-shots)
  stayed armed and retained the CLOSED tunnel through their closures, and the
  armed `onBufferDrain` hooks outlived the socket. `onServerClose()` now runs
  the full release the `close()` path already performed — both episode timers
  cancelled, the server-side drain hook cleared, the throttle counter reset —
  and `notifyClientsDisconnected()` nulls each client's `onBufferDrain`
  alongside its throttle-drain cancel. Pinned by an armed-episode
  `onServerClose` test asserting both timer ids null and zero pending
  timer tasks; mutation-proven (stripping the cancels reddens exactly it).
- **M-HUB-23** — `POST /api/v1/me/requests` let any member pump the admin
  queue without bound: no rate profile, no dedup, no standing cap. Creates
  now ride a new `client_request_create` profile (20/60s member-keyed,
  profile count rotates fifteen→sixteen in the class header, README and
  `RateLimitProfilesTest`; spent BEFORE the queue reads so over-budget traffic
  costs no DB work, boundary transition audits `request_create_rate_limited`
  once), an exact `(user, type, tmdb_id, season, episode)` pending-duplicate
  probe answers 200 with the existing row instead of inserting a second, and
  a standing `MAX_PENDING_REQUESTS_PER_USER` (50) refuses with the quota
  frame (`quota.exceeded`, kind `requests`, reset-on-release) — zero new wire
  codes (429 and 409 are already declared for the route in the openapi).
  Wiring-guard test pins the DI target; four SQL-shape tests pin the probe
  (sentinel `COALESCE` on both nullable columns, five single-use named
  placeholders) and the count degrade path.
- **M-HUB-27** — the proxy answered foreign-owned servers with 403
  `server.not_owned` and unknown ids with 404 `server.not_found` — the
  estate's byte-identical-404 law, broken into an existence oracle on every
  scoped media path. The ownership arm now answers the same 404 shape the
  ghost arm produces, in the same ordering (before the scope gate and
  liveness), and the rotated tests diff the two responses BYTE-for-BYTE.
  `McpToolContext`'s gate list, the MCP isolation suite and the Alexa
  gateway suite (production path through the same proxy) rotated with the
  law; `ServerManageController::deleteServer` keeps its 403 — different
  surface, different contract, pinned as before.
- **M-HUB-28** — :8804 rooms were unbounded: a member could grow any room's
  roster (and every fan-out it produced) without limit. Joins on BOTH
  dialects now refuse at `MAX_ROOM_MEMBERS` (50) — the canonical socket gets
  the server's exact `syncplay.group_full` / "Group is full" frame, the bare
  dialect gets silence plus a log line (its protocol has no error path), and
  attempts still charge the per-socket byte budget.
- **M-HUB-36** — over-budget frames vanished with zero feedback, so a client
  awaiting an ack could not distinguish "throttled" from "lost". The first
  trip of an episode now answers a CANONICAL socket once per connection with
  the registered `rate_limited` code, riding the log latch's edge — floods
  can never double their own wire volume; bare sockets stay silent per
  dialect law (already logged once).
- **M-HUB-38** — `display_name` and chat `message` landed on the room verbatim:
  unbounded length, control characters, ANSI included. Display names are now
  stripped of every C0/C1 control char, trimmed, fall back when nothing
  survives, and cap at 128 chars; chat text keeps tab/newline, strips the
  rest, and caps at 2000 — truncate, never refuse, sanitize before the
  blank-drop check, and the cap counts characters not bytes.
- **M-HUB-39** — the unknown-bare-type relay seam forwarded any unrecognised
  non-`syncplay_*` frame verbatim to the room, so members could forge the
  hub's OWN response vocabulary (`room_state`, `client_joined`,
  `client_left`, `time_sync_reply`) — spoofed member rosters and fake time
  offsets, with the receiver unable to tell hub copies from forged ones. The
  seam now silently refuses the four hub-owned names (extension relay for
  everything else preserved; the canonical-prefixed floor already covered
  `syncplay_*`).
- **M-HUB-41** — the client-message decode ran with PHP's default 512-frame
  nesting while every sibling path bounds depth (HELLO 2, federation 4).
  Inbound decode now caps at `MAX_INBOUND_JSON_DEPTH` (16 — two orders above
  the deepest realistic state frame, below adversarial cost); over-depth
  parses fail into the existing malformed-drop path, pinned with a rejected
  17-deep flood plus a passing 10-deep control.
- Docs: `docs/websockets.md` gained the inbound wire-policy section (budget
  feedback, room cap, value bounds, seam refusal list) and the frame-table
  rows for the join/chat vocabularies moved with the law.
- Venue: duration cache re-blessed from the serial Unit junit; the estate
  static-analysis gates (phpstan, psalm src + tests) run clean at this tip.

### Fixed — minors W-min45 (M-HUB-01, M-HUB-22, M-HUB-26, M-HUB-29, M-HUB-32, M-HUB-35): federation sends that lied about delivery, an unthrottled credential-mint endpoint, closed federation sessions nobody ever deleted, an incoming share sink that trusted its peer's strings, a 503 without Retry-After, and quota frames only machines could read — 2026-10-30

Review queue `MINORS_QUEUE.md` batch W-min45, eight items: six cured, one
routed (`M-HUB-34` — the camelCase lives in `phlix-shared`'s DTO, outside
this repo), one stale (`M-HUB-40` — the pending-handshake timeout already
shipped with the M-HUB-11 cure at `ead30f75`).

- **M-HUB-01** — every federation outbound `send()` discarded Workerman's
  verdict, and `FederationConnectionManager::sendTo()` returned `true`
  unconditionally after the call while two callers treated that bool as
  delivery proof: frames dropped at the 1 MB `sendBufferLimit` (or on a
  closing socket) were invisible on BOTH sides of the link. Both managers
  now interpret the vendor contract honestly — `false` = refused now (counted
  in a process-local `getDroppedOutboundFrames()` counter and warning-logged
  with hub/context attribution), `null` = buffered (not this call's loss, not
  counted), `true` = flushed — across all six leaf push sites (`hub_hello`,
  `hub_hello_auth`, share offer, share revoked, both heartbeat paths) and the
  master's `broadcastToAll`/`sendTo`. `sendTo()`'s docblock now states what
  the bool actually means. Three manager-level tests plus three leaf tests,
  mutation-proven (a no-count mutation reddens exactly the drop expectations).
- **M-HUB-22** — `POST /api/v1/me/servers/{id}/relay-token` minted 256-bit
  bearer credentials with NO rate bound and no bound on how many could stand
  at once. It now rides the new `CLIENT_RELAY_TOKEN` profile (10/60s keyed
  `client_relay_token:<userId>`, the invite-redeem member-keyed precedent;
  profile count rotates fourteen→fifteen in the class header, README, and
  `RateLimitProfilesTest`), spent BEFORE the ownership lookup so over-budget
  traffic costs no DB read; the boundary transition audits
  `relay_token_mint_rate_limited` once. `ClientRelayTokenService::mint()`
  additionally caps the STANDING population at `MAX_ACTIVE_TOKENS_PER_SCOPE`
  (20) per (user, server): the newest wins, overflow is REVOKED (never
  deleted — audit legibility), batch-bounded, and the just-minted row is
  excluded explicitly against same-second `created_at` ties. Overflow mints
  audit `relay_token.prune_overflow`. `ClientRelayTokenMintWiringTest` guards
  the PHP-DI optional-parameter trap (S62 law) so the limiter can never ship
  unwired again.
- **M-HUB-26** — `FederationSessionManager::reapDeadSessions()` only flips
  `alive = 0`; closed session rows were never deleted, so `federation_sessions`
  grew monotonically on a long-lived hub. `ServerReaper` gained a fourth tick
  sweep, `sweepDeadFederationSessions()`: two-phase (SELECT expired closed
  ids by retention, DELETE by primary-key IN-list) with the same 7-day
  retention shape as the heartbeat sweep and deadlock retry, batch-bounded at
  1000 rows. Deliberately NOT a dial: the reaper has no retention knobs and a
  zero-retention env footgun buys nothing. Unit shape pins + a real-MySQL
  sweep test (mutation-proven: dropping the `alive = 0` predicate reddens it).
- **M-HUB-29** — `handleIncomingOffer()` persisted ANY string a peer offered
  as `id`/`peer_id`/`library_id`, any `permission`, and any-length library
  name — a verified channel was trusted as a schema validator. The sink now
  parses at the boundary: UUID-shaped ids, permission within
  `{read, readwrite}`, library name trimmed and ≤ 255 bytes, refusing with a
  warning log + counter-free drop (throwing would tear down the verified
  channel over one malformed frame) BEFORE any query. `accept`/`reject`
  UPDATEs gained `AND status = 'pending'` so a double-response can no longer
  flip a decided offer. The M-5 law (upsert never resets a local decision)
  is untouched and re-pinned.
- **M-HUB-32** — the maintenance-mode 503 carried no `Retry-After`; HTTP
  clients (and the hub's own 429 law) deserve a retry hint. The gate's
  response moved into a single `Application::maintenanceResponse()` emitter
  with `Retry-After: 60` (the admin flag is a bool — no ETA exists; 60s
  matches the hub's own timer cadence), body byte-identical to before.
  Pinned at both the Response and the converted Workerman-response level.
- **M-HUB-35** — quota refusals were machine-readable only: the claim arm
  repeated `SERVER_CAP_REACHED` in the human `message` slot, and the three
  distinct quota kinds (server-count / collaborators / bandwidth) were
  indistinguishable on the wire without knowing which endpoint answered. New
  `QuotaFrames` SSOT adds the `quota_kind` + `quota_reset` discriminators to
  every `quota.exceeded` frame (claim: `server_count`/`on_release`; share and
  invite caps: `collaborators`/`on_release`; bandwidth proxy: `bandwidth`/
  `period`) and humanizes the claim arm's `error` field to the same text the
  `message` carries. The claim-code trio (`CLAIM_CODE_*`) keeps its
  documented SCREAMING shape — this cure is scoped to the quota family.
  Envelope pin tests rotated WITH attribution; `memberError()` grew an
  additive `$extra` parameter (key order pinned: `error, code, message,`
  discriminators). No new wire codes: `quota.exceeded` already exists in the
  frozen registry.

### Fixed — minors W-min44 (M-HUB-13, M-HUB-16, M-HUB-19, M-HUB-20, M-HUB-24): the env vars the config reference never listed, the systemd unit that shipped unhardened in the README, the three-piece backup story nobody wrote, the CI inventory that counted a workflow family which no longer exists — and the server-cap COUNT that raced under concurrency — 2026-10-30

Review queue `MINORS_QUEUE.md` batch W-min44, five live items, all cured:

- **M-HUB-24** — `ClaimRequestHandler::assertWithinServerCap()` now takes a
  `FOR UPDATE` lock on the claiming user's `users` row AFTER the claim-row
  lock and BEFORE the cap `COUNT`, inside the claim ceremony's existing
  transaction. Two concurrent claims by the same user previously both counted
  the pre-image of the other's uncommitted `servers` INSERT and both landed —
  the cap could be exceeded on the `enrolled_at`-vs-NOW window the docblock
  had only *documented*. Lock order is claim-row → users-PK → count everywhere
  (no other writer FOR-UPDATEs `users`, so no cycle); the read view the COUNT
  consumes is established after lock acquisition, correct under both RR and
  RC. Refusals roll back and stay byte-identical; unlimited paths (no cap
  resolver, cap ≤ 0) issue zero lock statements. Pinned by two
  `ClaimServerCapTest` order-law unit tests (statement-index scan, mutation
  proven: swapping lock/count order reddens exactly one) and a real-MySQL
  `ServerClaimCapLockRealDbTest` pair: a holder transaction on the users row
  makes the second claim block to 1205 and persist nothing, the post-commit
  retry is refused by the cap itself (`SERVER_CAP_REACHED`), and a cap refusal
  never strands an open transaction.
- **M-HUB-13** — the Configuration reference now lists every env var the hub
  actually reads: the six `PHLIX_HUB_METRICS_*` dials (`config/metrics.php`),
  `HUB_PID_FILE`, `HUB_STATUS_FILE` (recorded honestly: a config-only surface
  with no consumer in `src/` today), `HUB_MAINTENANCE_HEARTBEAT_FILE` +
  `HUB_MAINTENANCE_STALE_SECONDS`, `PHLIX_HUB_CONTAINER_COMPILE`, and
  `PHLIX_FEDERATION_CA_BUNDLE` (the anchor-select dial the TLS lanes shipped;
  previously only in `docs/websockets.md`).
- **M-HUB-16** — README §6's hand-written unit was a pre-hardening fossil
  (`www-data`, no start gate, no fd/memlock limits, crash-loop-prone reload).
  It now mirrors the canonical `scripts/install.sh` template: the
  `wait-for-free-ports.sh` ExecStartPre restart-race gate (2026-07-10
  incident), SIGUSR2 graceful reload identity with the in-app restart
  endpoint, `LimitNOFILE`/`LimitMEMLOCK` rationale (count=1 relay workers,
  Swoole io_uring), `StartLimitBurst=10`, `Environment=HOME`, and the full
  sandbox set with honest notes on what is deliberately NOT set. The §5
  target line now says Ubuntu 24.04, with the 8.3-floor reason for dropping
  22.04.
- **M-HUB-19** — new "Backing up and restoring" README section: the hub's
  state is exactly three pieces (the `phlix_hub` database, `HUB_JWT_SECRET` in
  `/etc/phlix-hub.env`, `config/hub-signing-key.pem` 0600), what losing each
  one costs (all sessions invalid / servers re-pair + federation re-trust),
  a cron-ready backup script, and the restore order that keeps every boot gate
  happy.
- **M-HUB-20** — the README CI inventory enumerated a workflow family that no
  longer exists. It now truthfully lists the 12 push jobs + the two-job
  Docker pair + the nightly S181 run, and corrects the openapi job's role
  (structural validity only — the route-match law lives in
  `OpenApiSpecMatchesRouterTest`, which CI runs inside phpunit).

### Fixed — minors W-min43 (M-HUB-09, M-HUB-25, M-HUB-31, M-HUB-33, M-HUB-37): the pretty-printed REST wire, the share-cap bypass through reactivation, the :8804 docblock that described a door that does not exist, the two liveness truths the spec conflated, and the un-throttled pre-auth connect flood — 2026-10-30

Review queue `MINORS_QUEUE.md` batch W-min43, five live items, all cured:

- **M-HUB-09** — `Response::json()` stopped pretty-printing. The hub's single
  shared JSON encode carried `JSON_PRETTY_PRINT`, so every REST payload shipped
  its indentation to @phlix/ui, the mobile/console/roku clients and the MCP
  chain (roughly doubling list responses on constrained WAN links, with no
  consumer that parses whitespace and no gzip anywhere to recover it). The
  encode is now `JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR` only; `error()`
  delegates, so error frames follow the same law, and the relay-frame helper
  `errorBody()` was already compact. Debug indentation is `curl ... | jq` now.
  Raw-body pins in `McpControllerTest`, `ServerListControllerTest`,
  `ErrorPromotionFramesTest` and `AlexaRejectionCodeMapLawTest` rotated to the
  compact spacing WITH their discriminators intact (the `{}`-vs-`[]` and
  `[`-vs-`{` teeth are spacing-independent — the pins move with the encoder,
  never the encoder with the pin), and the S173 note in
  `MyServersFlowTest` records why decoding beats substring-matching either way.
  MCP's own SSE text channel keeps its pretty encode (it is a human-facing
  content stream, not the REST envelope) — deliberately untouched.
- **M-HUB-37** — `:8804` gained a pre-auth connect limiter,
  `rate_limiter.syncplay_mount` (30/60 s, keyed
  `syncplay_mount:<real client ip>`, `PHLIX_HUB_RATELIMIT_SYNCPLAY_MOUNT_{MAX,WINDOW}`).
  Before this leg every anonymous `GET /syncplay/{server_id}` upgrade went
  straight into the auth path, which costs TWO SQL queries per attempt
  (relay-token `SELECT` + the ownership probe): a cheap close had been made
  expensive on purpose, i.e. a pure DB-pressure amplifier in front of an
  unauthenticated socket. The gate runs in `onWebSocketConnect` before token
  extraction, mirrors the HB-4.6f `:8803` posture exactly (the worker is
  `count=1` so the per-worker budget is a true global one; the managed
  install's loopback HAProxy is resolved through `TrustedProxyResolver` so a
  household never collapses into one bucket and a forged leftmost hop is never
  trusted), and refuses with a real WS close frame `1013`
  (`SyncPlayRelayWorker::CLOSE_TRY_AGAIN_LATER` — same RFC 1011 meaning
  `:8802`/`:8803` use, one value one meaning across the three surfaces). It
  fails OPEN like its sibling: a limiter outage degrades to "no throttle",
  never to a closed surface. Fourteen profiles now. +4 limiter tests (trip-then-
  reset, per-IP buckets, real-IP keying behind the proxy, fail-open) and the
  false `docs/websockets.md` claim "there is still no connect-rate-limiter
  close on this surface" is now truth.
- **M-HUB-25** — the share quota is enforced on EVERY grant path. The
  `server.max_users_per_server` read (W5) ran only before a first-ever
  collaborator INSERT; the reactivate branch returned ahead of it, and because
  a revoked row is absent from the DISTINCT *active* count,
  revoke-alice → admit two others → reactivate-alice landed her back outside
  the quota with no bound on the overshoot. The reactivate path now performs
  the same `assertWithinShareCap()` projection (revoked returning collaborator
  counted as +1) before touching the row, and the refusal is the same
  `SERVER_SHARE_CAP_REACHED` / 409 the insert path throws (no new wire codes).
  The old exemption test was rewritten into the new law (cap read must be
  ISSUED on reactivation) and a second case pins the overshoot refusal with the
  reactivation `UPDATE` proven never-issued.
- **M-HUB-31** — the `:8804` connect docblock claimed "unauthenticated clients
  may connect but cannot join rooms or control playback". That described a door
  that does not exist: the auth gate runs in `onWebSocketConnect` BEFORE the
  handshake completes, so a missing, empty, expired, foreign-server or
  unknown-token dial is closed pre-`101` (`4401`, with `1011` for the
  malformed-path leg). The prose now states that law, names both close codes,
  and says what matters — an unauthenticated socket never exists, so there is
  no half-open connection to join anything.
- **M-HUB-33** — the spec now states the two-liveness law instead of conflating
  it. `GET /api/v1/me/servers` described only the heartbeat derivation, while
  the payload carries two signals with different shelf lives: `relayActive` is
  the LIVE one (join of open `relay_sessions` rows — flips within seconds of the
  tunnel closing, re-converges at the relay worker's Step B7 reconcile after a
  crash) and `status` is the ENROLLMENT LIFECYCLE (`offline` is written only by
  the batched reaper — 180 s threshold on a 60 s tick, so a server that died
  just after a beat honestly reads `online` for up to ~240 s). A picker that
  means "reachable right now" reads `relayActive`; rendering `status` as a
  presence dot lies for minutes. Law stated in `openapi.yaml` (description
  prose only — zero schema/type/path/enum change, the S66 route bijection and
  the redocly lint both stay green) and expanded in `docs/websockets.md`.

### Fixed — minors W-min42 (M-HUB-11, M-HUB-14, M-HUB-15, M-HUB-21, M-HUB-45, M-HUB-46, M-HUB-52): the untimed half-open federation ceremony and its un-negotiated wire version, the burn-without-refund invite redeem and its missing limiter, and four README truth gaps — 2026-10-30

Review queue `MINORS_QUEUE.md` batch W-min42, seven live items cured
(M-HUB-50 verified stale — the :8804/:8805 reachability prose was already
cured at 82bd762d et al., ancestry-proven from the review base 6076559e):

- **M-HUB-11** — the federation handshake gained the two missing protocol
  guarantees. (a) *Version negotiation*: `FederationHandshake::PROTOCOL_VERSION`
  (1) now rides both the leaf `hub_hello` and the master `hub_hello_ack`
  payloads; a receiving side refuses a mismatched version with snake_case
  reason `protocol_version_mismatch` (master side BEFORE any peer-table read —
  a pre-auth mismatch logs a warning and writes no audit row; leaf side
  before the proof-fields gate). An absent field means a legacy v1 peer and
  is accepted, so the wire stays backward compatible. (b) *Ceremony
  timeout*: `FederationSessionManager::beginHandshake()` now stamps
  `begun_at`; `consumeHandshake()` treats a ceremony older than
  `PENDING_HANDSHAKE_TIMEOUT_SECONDS` (30s — the leaf's own 10s
  `HELLO_ACK_TIMEOUT` ×3 WAN headroom) as burned, and the master's HEARTBEAT
  handler closes a half-open ceremony (leaf heartbeating without ever sending
  its proof) with `DISCONNECTED {reason:"hello_auth_timeout"}` instead of
  refreshing a session whose channel can never verify. Both zombie closes
  share one `closeZombieLink()` helper. +10 tests, mutation-proven: gate
  strips M1/M2 and payload-drop M5 each redden exactly their pins.
  `openapi.yaml`/`docs/websockets.md` carry the shapes and the law.
- **M-HUB-21** — invite redemption no longer burns on a failed grant.
  `InviteLinkHandler::redeemInviteLink()` wraps the post-burn steps (server/
  library/user lookups, `shareLibrary`) and refunds the use
  (`use_count - 1`, bounded `use_count > 0`) whenever any of them throws,
  logging the refund; if even the refund fails the original error still
  propagates (loud `error` log, no masking). The endpoint also gains its own
  budget: `rate_limiter.invite_redeem` (20/60s per member,
  `PHLIX_HUB_RATELIMIT_INVITE_REDEEM_{MAX,WINDOW}`), keyed
  `invite_redeem:<userId>`, enforced in `InviteLinkController::redeem()` via
  the central `RateLimitException` → 429 path (no new wire codes) with a
  once-transition `invite_redeem_rate_limited` audit. Thirteen profiles now.
  +6 tests; refund-strip and gate-strip mutations redden exactly their pins.
- **M-HUB-14 / M-HUB-45 / M-HUB-46 / M-HUB-15** — README truth pass. The
  rate-limiting section counted five surfaces where the config ships
  thirteen, claimed `login` alone was DB-backed (truth: `login`, `mcp` and
  `signup` share the `login_rate_limit` store) and omitted the
  `MCP`/`ALEXA`/`SERVER_CLAIMS`/`SIGNUP`/`FEDERATION_{CONNECT,FRAME}` env
  rows entirely; all rows, the three-custody-posture doctrine and the
  soft-global caveat now match `config/server.php`. The Security & posture
  intro's "admin-console override, no restart" blanket names the two
  schema `restart: true` twins (`server.metrics.enabled`,
  `server.rate_limit`) and discloses that `server.rate_limit` merges OVER
  the env table. The Requirements section lists the nine boot-gated
  extensions from `scripts/assert-required-extensions.php`, gives `pcntl`
  its honest Workerman-level status, and states the Swoole/php-uv OPTIONAL
  degraded-fallback law (the boot warning, the installer's source build,
  and the phlix-base image) that previously lived only in a quote block.
- **M-HUB-52** — the federation feature bullet now discloses that admin
  delegation is local bookkeeping until the master-side push exists:
  `createAdminDelegation` writes the DB row + audit only, and the reserved
  `admin_delegation` envelope never appears on the wire today (mirrors the
  ratified openapi `:8805` text).
- **Forward-fix of inherited static-analysis reds at 02f053b8** (the W-min41
  tip's CI run 41026414147 was RED: 9 PHPStan + 4 Psalm):
  `FederationFrameHandler::handleTextFrame()` returned a void handler's call
  from a `string|null` match (master-side `hub_hello_ack` is now folded into
  the ignore-default arm — behavior-identical); `AlexaSignatureRateLimitAndAuditTest`,
  `RelaySessionManagerTest` and `RelayProxyManagerTest` gained the
  distinct-expression/typed-recorder rewrites PHPStan's pure-call folding and
  mixed-offset rules demanded; `CoroutineHooks` swapped `getmypid() ?: -1`
  for a strict `=== false` check and `HookDelivery` dropped two casts Psalm
  proved redundant.

### Fixed — minors W-min41 (M-HUB-03, M-HUB-18, M-HUB-42, M-HUB-44, M-HUB-47, M-HUB-51): the unguarded heartbeat-tick body, the installer's hardcoded gate ports and their false "no env override exists" comments, the `x-phlix-websockets` miscount, the stale `portSource` authorities, and upstream/downstream off the ratified vocabulary — 2026-10-30

Review queue `MINORS_QUEUE.md` batch W-min41, six live items cured in-repo
(M-HUB-08 verified stale — cured at ea2fdb54, ancestry-proven; M-HUB-07
verified `@phlix/ui`-owned — routed):

- **M-HUB-03** — `HubServicesProvider::startInMemoryReapers()` wrapped only
  the timer-ARM calls in try/catch; the tunnel-heartbeat `Timer::add` closure
  body (`foreach allTunnels() → sendHeartbeat()`) ran unguarded on the worker
  event loop while its own docblock claimed every timer was "guarded" — one
  throwing tunnel would take the tick (and per Workerman the worker) down.
  The body moves into `tickTunnelHeartbeats(iterable, StructuredLogger): int`
  with a per-tunnel catch-and-`error`-log (the same
  catches-reports-returns law `IdleReaper`'s tick already ships); the closure
  just calls it. +3 unit tests (all-ping, one-failing-siblings-continue,
  empty no-op); guard-stripped mutation reddens exactly the siblings test.
- **M-HUB-18 / M-HUB-47** — `scripts/install.sh`'s systemd port gate burned
  literal `2206` in both templates while its comments (legacy patcher and
  fresh template alike) claimed the relay/channel ports were "fixed defaults
  … no env override exists" — false since R14-15: `config/server.php` reads
  `HUB_RELAY_PORT` / `HUB_CLIENT_RELAY_PORT` / `HUB_SYNCPLAY_PORT` /
  `HUB_FEDERATION_PORT` / `HUB_CHANNEL_PORT`. The installer gains a
  `CHANNEL_PORT="2206"` constant (matching its siblings), every gate now
  interpolates the installer's five port vars instead of baking literals,
  both comment blocks state the config-defaults/env-override truth with the
  duty to keep the gate in sync, and the generated env file carries the five
  knobs commented-out for discovery with the same warning. `hub_deploy.md`'s
  two gate mentions gain the matching honesty.
- **M-HUB-42** — `openapi.yaml`'s info text said the root `x-phlix-websockets`
  extension "describes the four WebSocket surfaces" — the extension carries
  FIVE entries (four hub surfaces plus the cross-referenced `phlix-server`
  `:8097` entry). The sentence now counts itself honestly.
- **M-HUB-44** — three `portSource` fields cited only `*::DEFAULT_PORT` class
  constants, but the runtime authority is `config/server.php`
  (`client_relay_port` / `syncplay_port` / `federation_port`, env-overridable)
  with the constants as fallback — the `:8802` entry already said so. All
  three now use the config-authority idiom, and `docs/websockets.md`'s pin
  description stops claiming the router test pins "the PHP that defines" each
  port: it pins the DEFAULTS (constants + the `relay_port` literal scrape),
  and env-moved ports are outside the pin by design.
- **M-HUB-51** — the federation revocation envelope's emitting roles were
  documented as "downstream" / "upstream" in both `openapi.yaml` and
  `docs/websockets.md`, vocabulary the ratified federation law reserves for
  infra English; the ratified pair is master/leaf (as the `Direction` column
  and every sibling line already say). Both cells now read "on the master
  side" / "on the leaf side".

### Fixed — minors W-min40 (M-HUB-17, M-HUB-43, M-HUB-48, M-HUB-49, M-HUB-53, M-HUB-54): the Docker log discovery gap, the undefined bare-host dial, the broken in-product doc cite, the fixed-scheme `X-WS-Endpoint` steer, uncharacterized close-reason registers, and the limiter-key comment lie — 2026-10-30

Review queue `MINORS_QUEUE.md` batch W-min40, six live items cured in-repo:

- **M-HUB-17** — the README Docker section documented config volumes and
  migrations but never said where the logs are: five rotating channels
  (`app/error/hub/relay/audit.log`) live under `/var/www/html/.logs` **inside
  the container**, `docker logs` shows only the entrypoint banners and
  Workerman's console output (`HUB_WORKERMAN_LOG`'s default is the sixth
  neighbor `.logs/workerman.log`), and `.logs/` is re-created on every
  container re-creation. The section gained a **Logs.** block with the tail
  example and the `-v phlix-hub-logs:/var/www/html/.logs` persistence note.
- **M-HUB-43** — `docs/websockets.md` listed "or a bare host" among the dial
  schemes without defining it. `FederationPeerManager::buildMasterDialPlan()`
  treats any scheme outside the plaintext `http`/`ws` pair — including none —
  as TLS, and always rebuilds the URI as
  `ws://<host>[:<port>]/relay/federation/<leaf_hub_id>` from the parsed
  parts; a bare host without a port therefore dials the transport default
  (443 for TLS), not 8805. The paragraph now states exactly that.
- **M-HUB-48** — `FederationPeerManager::sendHeartbeatToMaster()`'s docblock
  cited a `docs/websockets.md` heading ("Federation wire types 0x09-0x0F —
  RETIRED") and a "line 64 of the frame-type table" that do not exist. The
  cite now names the two real anchors: the "Federation envelope law"
  paragraph and the "Frame type catalog" table.
- **M-HUB-49** — the `:8802` signpost prose said the `X-WS-Endpoint` header
  "names this socket", implying deployment-awareness. `RelayController`
  builds it from `HUB_WS_HOST` (fallback `HUB_PUBLIC_DOMAIN`, then the
  placeholder) with a fixed `ws://` scheme and the fixed default port —
  neither tracks a TLS-terminating proxy nor an env-moved `HUB_RELAY_PORT`.
  Both the doc paragraph and the README `HUB_WS_HOST` row now disclose the
  host-only semantics and point clients at an explicit `hub_wss_url`.
- **M-HUB-53** — the federation lifecycle quoted machine tokens
  (`invalid_path`, `internal_error`) and capitalized prose (`Unknown hub`)
  side by side without characterizing the difference. A **Close-reason
  conventions** paragraph now states the law: the close *code* is the machine
  contract; snake_case reasons are stable log-matchable identifiers;
  capitalized free prose is a human diagnostic that may be reworded without
  notice, and nothing may branch on reason text.
- **M-HUB-54** — `config/server.php`'s `client_mount` limiter comment claimed
  the key was "IP (+ serverId)"; `ClientRelayWorker::onWebSocketConnect()`
  hits `client_mount:<ip>` — IP only. The comment now matches the shipped
  key, naming the producer.

Also in this batch's review scope: M-HUB-04 and M-HUB-06 verified as
`@phlix/ui`-owned renderer behaviors (the hub wire already carries the
library name in `LibraryShare::toPayload()`; the pages and the refresh-failure
handling live in the ui package) — recorded for routing, not cured here.
Docs/comment-only diff: no behavior, no wire, no `openapi.yaml` change.

### Fixed — M-HUB-26: README endpoint-table subdomain row carried the bare path the router never registered — cured to `/api/v1/servers/{id}/subdomain`, whole-table row-by-row audit closed — 2026-10-29

The Servers table row documented `POST`/`DELETE /servers/{id}/subdomain`; the shipped
registration spells the prefix on both verbs (`src/Application.php:1273` / `:1282`,
`openapi.yaml` `/api/v1/servers/{id}/subdomain`; phlix-server's `SubdomainClient`
addresses the same literal, pinned cross-repo by `HubServerPathContractTest`) — copy-pasting
the row 404s, and it was the only row in the section omitting the prefix every sibling
spells. The row's Notes gained `(enrollment JWT)`: the routes register ungated and
`SubdomainController` authenticates the enrollment JWT in-controller
(`Authorization` header → `EnrollmentJwtService::validateEnrollmentJwt`), the same
annotation the adjacent heartbeat/info rows carry. Because a single wrong row can hide
siblings, the whole HTTP API section (every table, both notes, the Relay (WebSocket)
port/mount rows) was re-audited row-by-row — 48 rows, 47 already truthful against the
composed router (`:375`–`:1929` registrations incl. the group prefixes, and the
documented `''`-plus-`'/'` trailing-slash dual registrations), the one defect above,
zero missing relative links. Docs-only: no `src/`, no wire codes, no `openapi.yaml`,
no SPA bundle touched.

### Fixed — M-HUB-23: the README §7 nginx example now serves the client mount it promises — the `/client/` leg lands, with the declared-unavailable posture disclosed in-block — 2026-10-29

Review `hub__writer` M1: §7's prose lists the client mount (`8803`,
`GET /client/{server_id}`) among the surfaces that "need to be reachable"
through the reverse proxy, yet the example server block delivered only the
`8800`/`8804`/`8805` legs — an nginx operator following §7 could not serve the
mount at all, and the block contradicted the estate's own sanctioned shapes:
the managed HAProxy fragment routes `/client/` to `:8803`
(`scripts/install.sh` `be_hub_client_relay`), the firewall table tells the
`--no-proxy` operator "point your proxy at it", and the custom-proxy paragraph
says to "replicate the same path prefixes … (`/client/`, `/syncplay/`,
`/relay/federation/`) and see §7". The block gained the
`location /client/ { proxy_pass http://127.0.0.1:8803; … }` leg, carrying
`X-Forwarded-For`/`X-Real-IP` because the mount's per-IP rate limiter resolves
the real client from exactly those upgrade-request headers
(`ClientRelayWorker::onWebSocketConnect`). The leg comment states the honest
posture from the shipped code: the mount is DECLARED UNAVAILABLE in the
deployed topology — after the auth ladder `:8803` refuses every upgrade with WS
close 1011 and logs `client_mount_bridge_unavailable`
(`ClientMountController::onWebSocketConnect`) — routed anyway so clients get
that loud structured refusal instead of a proxy-level error, while live
client-to-server traffic rides the `:8800` HTTP relay proxy
(`/api/v1/servers/{id}/proxy/*`), already covered by `location /`. Two adjacent
in-block truths were stale on the same claims: the `location /` comment called
the upgrade settings "relay + client mount" when `:8800` serves no WebSocket
surface at all (settings kept belt-and-braces, comment corrected), and the
Relay (WebSocket) endpoint table still promised "Client connects and is routed
to its server" on `:8803` — now marked declared-unavailable with the 1011
reason, mirroring the worker table above it. m9's §7 half (the reachability
list omitting `8804`) was already cured by the prose rewrite that added the
`/syncplay/` and `/relay/federation/` legs; this lane completes it. Docs-only:
no `src/`, no wire codes, no `openapi.yaml`, no SPA bundle touched.

### Fixed — M-HUB-22: the `:8805` federation listener gets the M21 posture law — native `wss://` opt-in, one loud plaintext advisory, a fail-closed mandate, and a docblock that no longer claims WSS — 2026-10-29

Review `hub__secnet` M-3: unlike `:8802`, `:8805` had NO native TLS path at all
— nothing to opt into — and no posture announcement whatsoever, while its own
class docblock claimed "Leaf hubs connect via WSS" and `start()` could only
ever bind plaintext `websocket://0.0.0.0`; `docs/websockets.md` delegated the
link's confidentiality to "TLS terminates upstream", a topology nothing in the
repo verifies from the listen side. The leaf DIAL is strict (519c0c0); if a
firewall exposes raw `:8805` — a `--no-proxy` install is exactly that — the
hub↔hub link is cleartext. The H-4 ceremony is signature-based, so passive
capture reveals no key material, but nothing in its canonical strings binds
the TLS channel: an ACTIVE on-path adversary gets a transparent relay, both
ceremony legs flow untouched, both hubs mark VERIFIED, and every federation
payload after that (share offers' library metadata included) is readable and
mutable. The cure ships LISTEN-SIDE PARITY with the `:8802` sibling shipped at
c32bb524 (M21), same names for greppable parity: `FederationWorker::tlsBootPosture()`
— the pure `secure|advisory|refused` truth table — consulted in `start()`
before any socket exists. The plaintext default now logs ONE loud `SECURITY`
advisory on the relay channel (naming the transparent-relay risk, the
HAProxy-fronted topology where a cleartext bind IS the intended shape, and
both cure knobs); `federation_tls` (with `HUB_FEDERATION_TLS_CERT` /
`HUB_FEDERATION_TLS_KEY`, byte-shape of the relay block) serves the listener
as native `wss://` with the same ECDHE+AEAD server context as the relay trio —
and TLS on without cert/key fails loud, named; new config knob
`federation_require_tls` (`HUB_FEDERATION_REQUIRE_TLS`, default false — estate
warn-only law: a default-on mandate would punish the documented
proxy-terminated topology, and mandate flips move BOTH ends of a link in one
wave, never one alone) turns the plaintext bind into a `RuntimeException`
thrown before construction. Under `HubServicesProvider::boot()`'s named skip
trace the mandate holds fail-closed — no cleartext federation socket is ever
bound, the refusal text itself names the consequence and both exits, and the
hub keeps serving its other surfaces (boot() law: federation may never take
the hub down). The class docblock, `docs/websockets.md` `:8805` section, the
`config/server.php` port-map comment, and the README env table carry the
truth. `FederationWorkerTlsPostureTest` (14 tests) pins the truth table, both
message-wording laws, the fail-closed throw, the logged-verbatim advisory, the
silent secure path, the cert/key fail-loud, the config defaults, and the
construction-site wiring — 13 of the 14 are red on the parent where behavior
differs (the one green control pins the deliberately UNCHANGED default bind).
Mutation matrix, all named-red, all restored: strip the advisory log → exactly
1 red; strip the mandate from the posture → 2; flip the config default → 2;
strip the provider's TLS-arg tail → 1; drop `transport='ssl'` → 1. Battery
(docker venue): Unit+Integration 5271 tests / 45823 assertions, 0 failures /
0 errors / 1 pre-existing named skip; `scripts/parallel/test-durations.json`
re-blessed from one serial profile run per the S458 cache law. Zero new wire
codes, zero migrations, vendored workerman untouched. OWNER REEL (disclosed,
not silently shipped): flipping `federation_require_tls` — and its dial-side
counterparts — to a secure default in one coordinated estate wave remains an
owner call; this lane makes plaintext loud and refuse-able, exactly mirroring
the ratified M21 posture.

### Fixed — M-HUB-24: README §Database schema is now the true, complete schema — `media_requests` was a filename, not a table, and 17 tables were unnamed — 2026-10-29

Review `hub__writer` M-2: the section opened "The schema:" yet listed 19
tables where disk has 35, and among the 19 it named `media_requests` — a
table that has never existed (`migrations/011_media_requests.sql` creates
`requests`; the string `media_requests` lives nowhere in `src/` but as that
filename), so admin queries driven off the README failed with
`Table 'phlix_hub.media_requests' doesn't exist`. It also described
`federation_hubs` as "Peer hubs" when that table is the hub's own
single-row identity (per `FederationHubRepository`); the real peer table
`federation_peers` was unnamed even though `docs/websockets.md` and
`openapi.yaml` both direct operators at it during the `:8805` handshake.
The list is now grouped by subsystem and complete: all 35 migration-created
tables — the auth-hardening pair, the MCP/OAuth credential stores, the
federation six, the metrics trio, and the server-library and client-token
tables — plus the runner-created `migrations` tracking table; the
`requests` row carries the filename-vs-table inoculation note. Docs-only — no schema, code, wire
or test change; the inventory was machine-checked
(`grep CREATE TABLE migrations/*.sql` ↔ README section).
### Fixed — M-HUB-25: federation src prose stopped speaking the RETIRED binary names — every docblock/comment that labeled a live frame now uses the shipped wire labels (`hub_hello`/`hub_hello_ack`/`hub_hello_auth`, `HEARTBEAT (0x06)`, `DISCONNECTED (0x07)`, `DATA (0x05)` envelopes) — 2026-10-29

Review `hub__writer` M3: the H-5-era envelope law is emphatic in the docs
(`docs/websockets.md` frame table: `0x09`–`0x0F` "**RETIRED** — never emitted";
`openapi.yaml` x-phlix-websockets notes repeat it) — but the `src/Federation/`
prose still named the live frames with the dead SCREAMING types. The worst site
contradicted itself two screens apart: `FederationPeerManager::startHeartbeatTimer()`
said "sends HUB_HEARTBEAT every 15 seconds" while its own `sendHeartbeat()`
docblock declared "not the retired HUB_HEARTBEAT (0x0B) type" — a maintainer
reading the header could legitimately have re-implemented `0x0B`.

Comment/docblock-only cure across the nine federation-surface files: renamed
live-frame labels to the shipped forms the code actually emits — the handshake
JSON text discriminators (`'type' => 'hub_hello'`, `'hub_hello_ack'`,
`'hub_hello_auth'` at the send sites; the master's `match ($type)` arms confirm
the inbound set, so the stale `(HELLO / HELLO_ACK / ERROR)` signature docblock
became the true three-label list), the generic binary `HEARTBEAT (0x06)` /
`DISCONNECTED (0x07)` (dispatch truth: `RelayFrameType::HEARTBEAT` /
`RelayFrameType::DISCONNECTED`), and `ADMIN_DELEGATION payloads` →
admin-delegation payloads riding `DATA (0x05)` envelopes.

Deliberately NOT touched: the `src/Relay/` HELLO/HELLO_ACK family (a DIFFERENT
live handshake, JSON text labeled `HELLO_ACK` per the docs' own frame table —
renaming it would itself lie); runtime log/refusal strings (behavior-bearing —
`FederationFrameHandlerTest` pins `'HELLO_AUTH verification failed'` byte-exact);
code identifiers (`HELLO_ACK_TIMEOUT_SECONDS`, `sendHelloAck()`, …); and the
honest retired-cites (`not the retired HUB_HEARTBEAT (0x0B)`,
`RelayFrameType::HUB_HEARTBEAT in phlix-shared`) which document the retirement
rather than perpetuate it. Zero code-path change: `phpunit --filter Federation`
413 tests / 1528 assertions unchanged.

### Fixed — M-HUB-20: the master-side `:8805` frame classifier carried the leaf-side JSON-object bug — every `hub_hello` was misrouted to the binary decoder and the H-4 ceremony died on real sockets — 2026-10-29

Review `hub__secnet` M-1: `FederationRelayController::isTextFrame()` decoded with
`json_decode($data, false, 2)` and accepted `is_array($decoded) || is_scalar($decoded)` —
assoc=false hands back a `stdClass` for every JSON OBJECT, so each `hub_hello` (and every
deeper-nested handshake envelope) failed acceptance, fell to `FrameDecoder`, tripped
`InvalidFrameTypeException` on the JSON bytes, and closed the link as `invalid_frame`.
The master end of the exact class 519c0c0 cured on the leaf side (`FederationPeerManager`);
CI never caught it because the WS handshake tests drive the classification in-process with
payloads shaped for the broken law — on any real socket the master refused its own protocol.
Secondary defects in the same three lines: `is_scalar` invited bare scalars (`123`, `"x"`)
into the handshake path (surviving as the misleading `Invalid frame payload` refusal), and
depth=2 SILENTLY nulled deeper JSON objects — no throw, straight to the binary close.
Cure ports the leaf-side idiom verbatim: assoc=true, depth 512, `JSON_THROW_ON_ERROR`,
acceptance `is_array($decoded)` (covers objects AND arrays), the 0x00-prefix 7-byte
binary-guard kept identical, docblock names the load-bearing flag and the 519c0c0 lineage;
bare scalars now honestly fall to the binary decoder's refusal. New
`FederationRelayControllerClassifierTest` (6 tests) drives the REAL controller over the REAL
final `FederationFrameHandler`: flagship `{"type":"hub_hello"}` reaches the handler's
`Invalid peer key` guard (parent: `invalid_frame`), a 3-level-nested object survives the
classifier (parent: binary-closed), `12345678` binary-closes (parent: misrouted as text);
three law-guards (`[1,2]` text, encoded HEARTBEAT binary-inert, empty-frame incomplete)
hold green in both eras. Red-on-parent measured exactly 3/6. Truth pass on the
`FederationWorkerRateLimitTest` comment block that had enshrined the broken classifier as
"pre-existing controller quirk" (assertions unchanged — its `[1,2]` payload stays text in
both eras). `FederationFrameHandler`'s own depth caps (2/4 per site, assoc=true, throwing)
are its separate accepted law — out of scope, census-recorded. Socket-level master-accept
E2E needs the DB-backed `FederationWorker` listener and stays a disclosed follow-up;
`FederationMasterTlsDialTest` already proves WS text-frame delivery on real sockets for the
same codec. No new wire codes, no migrations. Duration cache: this file's entry rides in as a
one-line surgical add (0.01, measured from the serial Unit+Integration junit) — c32bb524's bless
had transiently carried it while the file was untracked foreign-WIP, 6f6445df removed it as a
stale key, and this commit restores it now that the file is tracked (precedent for the one-line
shape: 6f6445df itself).

### Fixed — M-HUB-21: the `:8802` relay listener announces its plaintext bind and can refuse one — the credential-bearing cleartext default is now loud, enforceable, and documented honestly — 2026-10-29

Review `hub__secnet` M-2: `:8802` bound `ws://0.0.0.0` by default
(`relay_tls ?? false`), docs confirmed the listener is NOT HAProxy-fronted,
and the boot was SILENT about it — while the HELLO carries each media
server's Ed25519 enrollment JWT, a durable bearer credential for its tunnel
whose capture lets an on-path replay displace the incumbent through the
validated-reconnect path. The TLS ctx itself (ECDHE+AESGCM/CHACHA20,
secp384r1, security_level 2) was never the defect; the missing posture was.
The estate already answers this class: the server side shipped R17-01 —
`PHLIX_RELAY_REQUIRE_TLS` default-off with a dial-time advisory, fail-closed
only on mandate (phlix-server `config/relay.php:57`,
`RelayConsumer::refusePlaintextUnderRequireTls`). A single-hub default flip
would split the two ends of one tunnel, so the cure ships LISTEN-SIDE PARITY,
not a unilateral flip. Shipped: `RelayWorker::tlsBootPosture()` — the pure
`secure|advisory|refused` truth table — consulted in `start()` before any
socket exists: the plaintext default now logs ONE loud relay-channel warning
naming the JWT risk, the no-proxy admission, and every escape hatch
(`HUB_RELAY_TLS` / `HUB_RELAY_REQUIRE_TLS` / server-side
`PHLIX_RELAY_REQUIRE_TLS`); new config knob `relay_require_tls`
(`HUB_RELAY_REQUIRE_TLS`, default false — the same warn-only default as the
server) makes a mandated-secure hub THROW at boot instead of binding a
credential-bearing cleartext listener; the self-contradictory class docblock
("connect via WSS to ws://hub:8802") and the `docs/websockets.md` `:8802`
section now carry the truth. `RelayWorkerTlsPostureTest` (12 tests) pins the
truth table, both message-wording laws, the fail-closed throw, the
logged-verbatim advisory, the silent secure path, and the config default —
10 of the 12 are red on the parent where behavior differs (the two
remaining are controls pinning the deliberately UNCHANGED default-bind and
TLS-opt-in paths). `scripts/parallel/test-durations.json` re-blessed from
one serial profile run per the S458 cache law. OWNER REEL (disclosed, not
silently shipped): whether BOTH ends eventually flip to default-secure in
one coordinated estate wave remains an owner call; this lane makes plaintext
loud and refuse-able, exactly mirroring the server's ratified posture.

### Fixed — M-HUB-19: the server-detail payload ships ONE timestamp encoding — unix seconds everywhere — and `heartbeat_history[].received_at` is no longer provably always `0` — 2026-10-29

Review `hub__gameux` M4: `GET /api/v1/me/servers/{id}` — the screen a user
opens to answer "why is my server flaky on the TV?" — mixed three timestamp
encodings in one payload. `server.last_seen_at` was the canonical leg (unix
int via SQL-side `UNIX_TIMESTAMP()`); `relay_session.opened_at` passed the raw
MySQL DATETIME string through (`SELECT *` + verbatim passthrough), landing on
the wire as `"2026-10-28 14:03:22"` — no `T`, no offset, DB-session timezone
implied, wrong session age on any viewer outside that zone; and
`heartbeat_history[].received_at` was **destroyed**: the mapper's
`is_numeric($v) ? (int) $v : 0` on a DATETIME string is `is_numeric(...) ===
false`, so EVERY history row shipped `received_at: 0` — the dashboard rendered
"0 seconds ago" ×20 — and the method had zero test coverage to catch it.
Shipped: both DATETIME legs now convert SQL-side via `UNIX_TIMESTAMP(...)`,
the hub's established idiom (ServerInfoHandler's `last_seen_at`, and
RelaySessionManager's own idle probe already asked MySQL for
`UNIX_TIMESTAMP(opened_at)`); `getActiveSession` trades `SELECT *` for the
explicit column list, key-for-key identical; the wire boundary narrows numeric
→ JSON int and anything non-numeric → `null` — an honest unknown, never the
string and never the fake 0. `last_frame_at` (INT UNSIGNED unix, migration
012) rides the same narrowing. Law pinned three ways: SQL-shape law-pins in
`HeartbeatHandlerTest`/`RelaySessionManagerTest` (red on the parent shapes), a
whole-payload wire test in the NEW `ServerDetailControllerTest` (every
timestamp a JSON int; a legacy-shaped DATETIME source renders null; a
regex tripwire fails the build on any `YYYY-MM-DD HH:MM:SS` reaching the
body), and `openapi.yaml` documents the encoding on the operation. Zero wire
codes touched; hub SPA reads none of these fields (`grep opened_at
web-ui/src` = 0), the only in-repo consumer of the reshaped row.

### Fixed — M-HUB-14: the `:8805` federation link gets rate budgets on BOTH ends — a pre-DB connect gate on the master and one shared per-peer frame budget on both roles — 2026-10-29

Review `hub__exploiter` M14 (r1 verdict REWORK-1: the design was prepped
in-review but never landed; this closes it as prepped). `:8805` was the hub's
only unauthenticated DB-reading surface: `FederationWorker::
onWebSocketConnect()` parsed `?id=<hub-uuid>` and ran `getPeerById()` for EVERY
upgrade with no budget (a connect grind is a MySQL grind plus per-connection
churn), and a REGISTERED peer could stream frames at the master — or the master
at a leaf — with no bound at all. Shipped in the estate's `:8802` `RelayWorker`
shape, zero new contracts wire codes (registry md5 `40c1da48` untouched; close
1013 is the documented WS-surface retry code the relay lanes already use):

- Two `RateLimitProfiles`: `FEDERATION_CONNECT` (10 req/60 s per TRUSTED client
  IP — `TrustedProxyResolver` over raw-peer + XFF/X-Real-IP, the relay lanes'
  keying law; per-worker in-memory on purpose, NOT DB-backed: legit peers
  reconnect rarely and a write-back would just move the grind onto MySQL) and
  `FEDERATION_FRAME` (120 frames/60 s keyed `federation_frame:<remote peer hub
  id>` — one budget PER PEER, not global; profiles 10→12, env overrides
  `PHLIX_HUB_RATELIMIT_FEDERATION_{CONNECT,FRAME}_{MAX,WINDOW}`, committed
  config carries both).
- Master side (`FederationWorker`): the connect budget runs AFTER the free
  `invalid_path` guard and BEFORE the `getPeerById()` DB read — over budget
  gets one RELAY-channel warning (remote_ip, reset_at) and
  `WebSocketCloseFrame::reject()` with a REAL 1013 close frame (pre-upgrade-armed
  when the refusal lands before the handshake completes); frames on a mapped
  connection consume the peer's frame budget BEFORE controller dispatch,
  over-budget refuses with the same 1013.
- Leaf side (`FederationPeerManager`): `setReceiveFrameLimiter()` installs the
  worker's SAME frame-limiter instance at `onWorkerStart()` (shared instance =
  one budget per hub id across both roles; `FederationWorker` is count=1 so
  there is exactly one of each), and the master downlink's `onMessage` closure
  calls `guardIncomingFrame()` before parse/dispatch — over-budget logs the
  refusal (master_peer_id, frame_bytes, reset_at) and DROPS the link once:
  slot nulled, `close()` guarded, and the already-capped `scheduleReconnect()`
  ladder (5→…→60 s park) IS the backoff; a close that throws is error-logged
  and the ladder re-armed.
- Both limiters FAIL OPEN when unresolvable (caught → one error line →
  unlimited), matching the `RelayWorker` mount-limiter posture: a missing
  profile must never lock the federation out. Unknown-connection frames and
  un-limited leaf frames are byte-identical pass-throughs.
- `docs/websockets.md` §:8805: lifecycle renumbered with the connect budget as
  step 2 and a new "Rate limiting and close codes (M-HUB-14)" subsection —
  profile table, trusted-IP keying, shared-instance, sizing and fail-open laws,
  1013 close-code row.

Tests: +23 Unit cases in 4 files — `FederationWorkerRateLimitTest` (8:
1013-before-any-DB-read with the wire bytes pinned to `\x88\x02\x03\xf5` and
the peer map proven populated, trusted-XFF keying not raw-peer, fail-open
error-exactly-once, frame-budget refusal lands BEFORE controller dispatch via
dispatch-marker payloads, per-peer not global, unknown-connection passthrough,
frame fail-open, and the `onWorkerStart` install-before-bootstrap order with
instance identity); `FederationPeerManagerFrameBudgetTest` (8: a SOURCE-SHAPE
pin that the live `onMessage` closure calls `guardIncomingFrame()` before
`handleMessage()` — the r1 defect class was exactly this wiring going missing
while everything else looked shipped — per-peer key, single drop reusing the
capped ladder with `frame_bytes` logged, refusal-after-teardown side-effect
free, vacuity arms for null limiter/unset peer id, limiter retained by
identity); `FederationRateLimitWiringTest` (4: DI-constructed knobs 10/60 and
120/60, env-section overrides flow through, frame-limiter singleton law,
committed `config/server.php` carries both surfaces); `RateLimitProfilesTest`
10→12 with the staircase re-pinned and a headroom-law test. Mutation-proven:
connect-limiter strip → 3 reds, frame-limiter strip → 3 reds, closure
guard-unwrap → exactly the source-shape pin red, install-line removal → the
order test red, profile-row removal → 3 reds + 3 errors; all restored green.
Full Unit serial (5085/43989) in the documented no-swoole docker venue —
host PHP 8.3.6 segfaults the suite mid-run on CLEAN parent-adjacent trees too
(pre-existing venue defect named in the M-HUB-12 entry, re-observed here twice);
badness set exactly the disclosed venue tax (RelayProxyBridge swoole-absence ×3,
container-env McpE2EGate ×1), duration cache re-blessed from the same junit
(276→279 entries, S468 guard green), phpstan CI-faithful tip == parent's
9-error pre-existing family byte-identical, psalm both configs identical to parent
(26 and 18 errors), S299 phpcs corpus 587 files 0 errors 0 warnings.
DISCLOSED (pre-existing, NOT fixed here — scope): `FederationRelayController::
isTextFrame()` calls `json_decode($data, false, 2)` — depth 2 — so a JSON
OBJECT whose values nest (any hello carrying a `capabilities` array, per the
docs' own handshake shape) decodes to null and the frame closes `invalid_frame`
without dispatching; no existing test drives controller-level `onMessage`
classification end-to-end, so the real-socket handshake path was never proven.
Owner-lane follow-up.

### Fixed — M-HUB-13: `POST /server-claims/new` gains a body cap, a hostname-array bound, a dedupe WINDOW, and a hub-wide pairing-table floor — the anonymous pairing surface can no longer grow the table without bound — 2026-10-29

Review `hub__exploiter` M2 (batch W53, lanes 1–3 of this lineage phantom-died;
this is the fourth-session disk completion). The M12 era shipped the per-IP
SERVER_CLAIMS limiter and the per-guess audit de-amplification and explicitly
disclosed M2's size/aggregate bounds as a separate item — this entry lands
them. Four independent floors, all inside the shipped envelope law (no new
wire codes, contracts registry md5 `40c1da48` frozen):

- **Body cap** (`ServerClaimController::MAX_CLAIM_BODY_BYTES = 16384`): the
  claim surface answers oversized raw bodies with its own registered
  `invalid_payload` 400 BEFORE the decoder, the budget, or the DB. Value =
  the largest spec-legal payload (~8.5 KB with escaping) doubled at a
  power-of-two boundary; McpController's self-cap is the shape precedent.
- **Hostname-array bound** (`validateClaimRequest`): `hostnameCandidates`
  reached the json_encode-into-column path type-checked but unbounded; now
  ≤ 16 entries (2× the largest realistic multi-homed advertise set) of
  non-empty ≤ 253-octet strings (RFC-1035 text domain cap), rejected via a
  `HOSTNAME_CANDIDATES_INVALID` marker that mapError answers as 400
  `invalid_payload` — deliberately NOT through the legacy `Invalid …`
  markers' 500 default-arm oddity.
- **Retry pile-up cure** (`findExistingPendingClaim`): the dedupe scan read
  the SINGLE newest pending row over the whole table — one interleaved
  pairing and a retry missed itself and INSERTed a fresh row every attempt.
  Now a bounded newest-50 window (`CLAIM_LOOKUP_WINDOW`, interleaving math
  justified at the constant) with first-fingerprint-match reuse.
- **Aggregate table floor** (`assertRoomForNewClaim`): per-IP buckets cap a
  RATE; nothing capped the TOTAL against a key-rotating botnet. At
  `MAX_CLAIM_TABLE_ROWS = 1000` (same ceiling family as
  `server.max_servers_per_user`) the floor pressure-reaps expired rows
  (`server_claims` is transient by design — success deletes, expiry makes
  the poll answer 'expired') and refuses only a genuinely-full pairing
  table. The refusal throws `RateLimitException(resetAt: now + CLAIM_TTL)`
  past the controller's catches into the central 429 mapping — `Retry-After`
  and `{error, code:'rate_limited'}` for free, the assertPairingBudget law
  exactly; trips log to file only (never an audit row per attacker-paced
  trip, honoring the M12 events-not-attempts posture).

Tests: NEW `ServerClaimRegistrationFloorsTest` (10 — including a semantic
fake Connection that HONORS `LIMIT n`, so the parent tree genuinely
reproduces the pile-up, not just its SQL text) + six new arms in
`ServerClaimControllerTest` (cap frame, inclusive boundary, guard ordering,
legit pass-through, hostname 400 frame, floor-bubble pass-through).
Red-on-parent 9F+1W measured at 877f481f; mutation battery M1–M8 each strip
→ named reds (ledger in `.reviews/fixlog/M-HUB-13__fix.md`). openapi `/new`
description carries the bounds; claim-family 82 tests green unmodified.

### Fixed — M-HUB-18: `:8804` gets a server-originated liveness ping and a bounded silent-socket reap — a half-open ghost HOST can no longer freeze its watch party forever — 2026-10-29

Review `hub__gameux` M3: the SyncPlay relay surface had **no keepalive at all** —
liveness was pure TCP. A host whose device half-opened (crash, cable out, expired
NAT mapping) stayed recorded in the room's host book indefinitely: the 60 s room
sweep only drops EMPTY rooms, host transfer needs the dead host to send, and every
member's host-gated command died behind a sender-only `NOT_HOST` — the party frozen
until the ghost's socket happened to error. `docs/websockets.md` §:8804 documented
exactly this as a known gap mirroring the `:8802` 30 s/90 s math, "not this
document's to make" — this campaign dispatch is that owner-level call landing.
Shipped: `SyncPlayClient::$lastSeenAt` (seeded at connect; stamped by ANY inbound
frame — data, WS ping, or pong — and deliberately BEFORE the inbound-budget
throttle, because a throttled client is a loud client, not a ghost);
`SyncPlayRelayWorker::livenessTick()` armed on a second resident 30 s timer in
`onWorkerStart()` — every live socket receives a bare RFC ping (`0x89`, empty
payload, raw), silence at or past 90 s (`LIVENESS_REAP_AFTER_SILENCE_SECONDS`,
the `IdleReaper` HB-0.1 coupling law's 3× margin over the cadence, pinned on the
constants by test) is reaped through the M-HUB-17 `WebSocketCloseFrame::reject()`
discipline with the new `CLOSE_LIVENESS_TIMEOUT = 1013` — reconnect IS the cure,
the honest contrast with 1011's do-not-retry. No separate election code was
needed: the reap closes the socket, `onClose()` runs, and the existing canonical
leave elects the oldest remaining member and broadcasts `syncplay_host_elect` —
the frozen party thaws within roughly one reap window of the host dying.
Registering `onWebSocketPing` DISPLACES the vendor auto-pong
(`Websocket::input()` only synthesizes the reply when no callback is set), so the
handler re-answers with the RFC pong and stamps first; `onWebSocketPong` is
stamp-only. Consumer safety: every real `:8804` client stack (ui bundle on
Chromium/WebKit, RN SocketRocket/OkHttp, Roku `Device.webSocket`) answers WS
pings inside the socket layer, so healthy-quiet members are never falsely
reaped. Zero new contracts wire codes (close codes are this surface's documented
WS surface; `1013` already estate-documented on `:8802`). Docs flipped from
known-gap to shipped truth (glance table, close-code table, keepalive section)
and `openapi.yaml` `x-phlix-websockets` :8804 gains a `liveness` entry. Tests:
new `SyncPlayLivenessTest` (11: ping wire shape, ghost-only reap with the real
1013 frame, 89s/90s boundary, data/ping/pong refresh paths, throttled-drop-is-
life proof, displacement-corrected pong answer, coupling-law + close-code
constant pins, and the payoff — reaped ghost host elects the remaining member);
`PendingCommandChannelRoundTripTest` boot timer pin 1→2, the timer-callback
helper now selects by interval, and the ARMED liveness callback is FIRED against
a real client (ping the fresh, reap the stale — runtime-derived, not count-only).

### Fixed — M-HUB-12: the server-claim pairing endpoints get a rate budget, the per-guess audit-DB write is gone, and the guard is byte-invisible on every covered response — 2026-10-29

Review `hub__exploiter` M1: `POST /api/v1/server-claims/new`, `GET
/server-claims/{id}` and `POST /server-claims/claim` had NO limiter while the
claim path discriminated unknown/expired/used codes AND every refused guess
persisted a permanent `audit_logs` row — an authenticated caller could grind
the pairing space and make the DB pay for each miss.
Shipped: a `SERVER_CLAIMS` rate profile (60 req/60 s PER ACTION per IP —
`server_claims:{new,status,claim}:<ip>`; per-worker in-memory limiter, the
Alexa posture, since pairing is low-volume; env overrides
`PHLIX_HUB_RATELIMIT_SERVER_CLAIMS_{MAX,WINDOW}`); `ServerClaimController::
assertPairingBudget()` runs after the free guard-shaped 400s and before any DB
work, throwing `RateLimitException` OUTSIDE the handlers'
`InvalidArgumentException` catches so the central `Application::
rateLimitResponse()` 429 envelope maps it — zero new wire codes.
De-amplification: the four refusal arms of `ClaimRequestHandler` now write a
file-log `warning` (event `auth_failure`, SCREAMING reason, fingerprint — no
plaintext code) instead of an `audit_logs` row; the DB records exactly two
things — the successful claim (`AuditLogger::logServerClaim()`) and the
budget-TRIP transition (one `claim_code_rate_limited` row per window, on
`count === limit`, not per miss). The 404/410/409 `claim.*` code split REMAINS:
it is registered contract surface (`@phlix/contracts` errors.ts, registry md5
`40c1da48`; `@phlix/ui` `claimServer.ts` renders distinct pairing UX) —
disclosed in the `mapError` docblock; what IS pinned uniform is the frame
SHAPE `{error, code, message}` with no arm leaking extra fields.
Tests: five new unit files (32 cases — real-clock throttle + per-action
isolation + central envelope + audit-once; oracle key-set/byte identity
incl. poll-unknown ≡ poll-expired; PHP-DI wiring-target identity;
no-`logFailedAuth`-per-refusal arms; wired-vs-pre-M12 envelope BYTE identity
across all 15 covered arms with an anti-vacuity consumption proof) and
`RateLimitProfilesTest` 9→10; `ClaimCodeNormRealDbTest` extended with the
success-persists-one-row / refusals-persist-none proof over real MySQL
(13 integration tests over the touched path re-run green at this tree).
Mutation-proven end to end: budget-strip → 5 reds, `>=` trip-gate → 1, audit
re-add per arm → 1, ctor-param delete → 1, wrong bucket retarget → 1,
wired-path header leak → exactly the 8 denial arms, success-payload leak →
exactly 1. Full Unit serial (5050/43827) ran in the documented no-swoole
docker venue — host PHP 8.3.6 (custom build 2026-10-19) segfaults the suite
on the CLEAN PARENT too (pre-existing venue defect); badness set was exactly
the known venue tax (swoole-family skips, pre-bless S468, container-env
McpE2E leg — each individually attributed), duration cache blessed from the
same junit (275 entries).

### Fixed — M-HUB-17: the `:8804` watch-party socket now answers every refusal with a REAL WS close code — the L-4 discipline the relay lanes shipped is ported to the SyncPlay surface — 2026-10-29

Review `hub__gameux` M2: all rejection arms of `SyncPlayRelayWorker` were raw
`close('', true)` calls — no WS close frame — so an expired relay token, a
foreign `server_id`, a malformed dial path and a hub crash collapsed into the
identical transport-level `1006` on the device, exactly where (a TV, a remote)
"re-login" vs "do not retry" is the worst possible guess. `docs/websockets.md`
already promised `:8804` authentication was "Identical to `:8803`" — true for
the credential carrier, false for every failure signal.
Shipped, zero new wire codes and zero protocol additions (4401/1011 are the
codes the SAME socket family already emits and documents): the arms now go
through the vendored two-phase `WebSocketCloseFrame::reject()` (finish the
`101`, then send the encoded close frame — a close code cannot ride a socket
still mid-HTTP, the L-4 lesson verbatim).
Auth gate + both join-time guards → `CLOSE_UNAUTHORIZED` 4401 (reasons stay
bundled into one code by design — an expired-vs-foreign-vs-revoked split would
reopen the enrollment oracle the claim-code surface just paid to close);
missing-`server_id` path → `CLOSE_DO_NOT_RETRY` 1011 (NOT 1013: waiting never
cures a typo, the `ClientMountController` doctrine carried across).
`docs/websockets.md` gains the `:8804` "Rejection close codes" section, with
the honest caveats: 1013 has no emitter on this surface (no connect limiter —
the inbound byte budget drops frames rather than closing), and subprotocol-
carrier clients refused pre-echo still observe `1006` per the S355 no-echo law
(true of `:8803`'s table identically — stated, not glossed).
Tests: `SyncPlayRelayWorkerTest` +3 methods (+13 assertions, dir 110/671 →
113/684 measured): malformed-path 1011 delivered, auth-refusal 4401 delivered,
and a token-stripped structural pin — no EXECUTABLE silent close survives in
the worker file (guards the future fifth arm; comment prose quoting the old
shape is stripped, not exempted). The three pre-existing `close('', true)`
pins were bug-encoding and are converted to real-frame assertions via the
shared `assertRejectedWithCloseFrame` helper (byte-copied discipline from
`ClientRelayWorkerTest`). Mutation-proven: each converted arm restored to a
raw close → exactly the arms' pins redden (path: 2, auth: 6).

### Fixed — M-HUB-16: relay-proxy quota/stream refusals now emit the hub's own canonical flat envelope at an honest 429, and the bandwidth denial names its recovery instant as both `Retry-After` and body `retry_at` — 2026-10-29

Review `hub__gameux` M1: the two most common "can't play" answers a living-room
screen receives — monthly bandwidth spent, concurrent-stream cap reached — were
the least machine-readable responses the hub emits: hand-rolled
`status(503)->json({'error': {'code': …, 'message': …}})` bodies that nest the
discriminator the openapi Conventions paragraph declares flat ("Errors are a
flat JSON envelope: `{\"error\": \"<human text>\", \"code\": \"<machine code>\"}`"),
ride a status whose retry-until-available semantics guarantees an infinite spin
on a condition that cannot recover before the next calendar-month roll, and
carry no recovery time at all. Shipped, zero new wire codes (contracts
registry md5 `40c1da48` untouched — `quota.exceeded`, `stream.limit` are
long-registered): `RelaySessionManager::checkUserQuota()` verdicts gained a
`retryAt: int|null` arm — a set-cap denial carries the epoch of the first second
of the next monthly period, derived from the same `DATE` period key the usage
row is stored under (fail-loud `RuntimeException` if that derivation ever
breaks); an allowed verdict carries null, never a fabricated wait. At the HTTP
boundary both sites now ride `Response::error()` — the canonical emitter every
sibling controller already uses: quota denial → **429** `quota.exceeded` with
`Retry-After` (seconds, never negative, the shipped `Application::rateLimitResponse`
header shape) plus absolute `retry_at` in the body so a screen can render
"resumes Nov 1" instead of polling; stream cap → **429** `stream.limit` with
NEITHER header nor field — the next free slot is not derivable and an honest
absence is pinned as loudly as the positive (recovery time ships only where
known). 503 stays where it is honest: the census siblings `server.relay_unavailable`
and `server.offline` are genuine availability refusals and were already
canonical-flat — untouched, now pinned beside the changed shapes. The
`quota.exceeded` 409s on the claim/share/invite REST family were already
compliant (`QuotaExceededWireTest`) and untouched. openapi.yaml: the six
`/api/v1/servers/{id}/proxy/{path}` operations documented only 200/401/404/429
(rate-limit)/502 — the 429 now refs a new `ProxyAdmissionDenied` response (all
three discriminators, examples, and the conditional `Retry-After` header law),
503 gains `ProxyServerUnavailable` (both availability codes), 403
`proxy.scope_denied` gets documented on the five operations the `head` op
already carried it on, `Error` schema documents the optional legacy `message`
mirror and `retry_at`, and the Conventions law paragraph names the extras.
Tests: the four nested-shape pins flipped to the new law (plus the two S247
byte-stream twins), each proven red against the pre-fix tree;
`ServerProxyAdmissionEnvelopeTest` (4) drives the real controller to the real
status/headers/body triplet; `QuotaRefusalHttpEnvelopeIntegrationTest` (3,
real MySQL against the migration-built `relay_user_quotas` table) checks the
header and body name the same roll the stored period gives, computed
independently via `DateTimeImmutable`. Production: 2 files; unit tests: 2
modified + 1 new file; integration tests: 1 new file. The parallel duration
cache carries a provisional hand entry for the new Unit file — the host venue
cannot bless serially (two swoole/php-uv hook-probe files segfault on this
box's PHP 8.3.6 at the identical test on pristine HEAD; CI builds php-uv and
runs them green); the cache regenerates from CI-adjacent conditions on the
next blessed run.
### Fixed — M-HUB-15: heartbeat `server_libraries` is now size-capped and self-pruning — reported sets are bounded (≤500 entries, fields within the CHAR(36)/VARCHAR(255) widths, rejected 400 at the HTTP boundary) and every accepted set prunes the rows the server no longer reports, ending the permanent per-enrolled-server growth a rotating or hostile server could force — 2026-10-29

Review `hub__exploiter` M4: `libraries[]` rode the shared `HeartbeatDto` through with
type checks only (no count cap, no length caps), and `updateServerLibraries` upserted
without ever deleting, so an enrolled server emitting fresh `library_id`s each beat
accumulated `server_libraries` rows for its lifetime and oversized field values reached
the DB blindly (payload-hash skip only defeated resends of the identical set). Shipped
at the hub's own boundary, zero new wire codes: `HeartbeatHandler` now owns the single
source of truth — `MAX_LIBRARY_COUNT` (500, a generous headroom over any real server)
and `MAX_LIBRARY_ID_CHARS`/`MAX_LIBRARY_NAME_CHARS` pinned to the migration-031 column
widths (CHAR(36)/VARCHAR(255), counted as utf8mb4 characters via `mb_strlen`, since the
columns measure characters not bytes) — validated by `libraryListViolation()` which
`ServerController::heartbeat` calls right after DTO parsing and answers with the SAME
400 `{'error':'Bad Request','message':…}` envelope the strict-parse failures already
use (repo precedent for oversized payloads: reject at the boundary, before any
rate-limit bucket or DB write is spent). `updateServerLibraries` gained the missing
delete leg: in the same heartbeat transaction, after upserting the accepted set, one
`DELETE … WHERE server_id = :sid AND library_id NOT IN (<reported>)` (generated named
placeholders, the `RelaySessionManager` precedent) prunes every stale row, so the cache
mirrors the last accepted set and per-server storage is hard-bounded even under id
rotation. Honest edges, documented in-product: a hash-equal beat still performs zero
library-table writes (upserts, prune and hash-row update all skipped), and an empty
reported list never prunes — the shared DTO cannot distinguish "no libraries" from
"key omitted", so erasing on emptiness would wipe caches on every library-less beat;
full clearance remains server deletion (FK `ON DELETE CASCADE`). The JWT identity law
at `HeartbeatHandler:72` is untouched. Tests: 11 new (boundary 400s for each cap,
at-cap acceptance, char-vs-byte law, schema-pin on the constants, prune fires with the
exact keep-set, hash-equal zero-write sweep, direct `libraryListViolation` edge pins);
mutation-proven — stripping the controller guard reddens the four cap tests, stubbing
the DELETE reddens the prune test.

### Fixed — M-HUB-11 r2: the managed-install `:8804` browser sentence corrected to shipped truth — the `/syncplay/` HAProxy route is real but no shipped browser client dials it; managed installs need `ufw allow 8804/tcp` for the plain-ws form, and the same-origin TLS browser path is a disclosed seam-wiring rider — 2026-10-29

Review `hub__devops` M-HUB-11 r1 (MAJOR-1): the entry below asserts that under the
managed HAProxy "browser clients dial `wss://<domain>/syncplay/{server_id}` … no extra
port, TLS included". False on disk for every client this estate ships. The managed env
heredoc (`scripts/install.sh`) writes zero `HUB_WS_URL`/`HUB_WS_PATH`, so
`SharedUiController` injects `wsUrl: null`/`wsPath: null`; the `@phlix/ui` precedence law
then "ships the legacy behavior unchanged" — `ws(s)://<page-host>:8804` with the port
fixed by `SyncPlayRelayWorker::DEFAULT_PORT` — and the hub's own vendored portal bundle
hard-codes that direct dial (`buildRelayUrl`; `watchPartyWire.ts`: "never the origin's
port"; zero seam consumers in `web-ui/src`). The managed branch opens only 80/443/8802 in
ufw, so the original browser symptom survives while the docs claimed the cure. Corrected
forward (the entry below stays verbatim): README and `docs/websockets.md` now state the
shipped reachability precisely — the `/syncplay/` route exists and serves clients that
dial it (hand-rolled proxies can replicate it); browser watch parties on a managed
install require the operator to also `ufw allow 8804/tcp`, which completes only the plain
`ws://` form from HTTP-served pages (plaintext listener; an HTTPS-served page cannot
complete a direct dial), and the full same-origin `wss://<domain>/syncplay/…` browser
path awaits a follow-up rider (emit the seam env in the installer AND route the portal
dial through it — bundle rebuild, out of scope here). The `:8805` federation managed
claim stands independently verified TRUE (leaf dials are operator-configured and ride
443). Docs-only: `scripts/install.sh` and all PHP untouched.

### Fixed — M-HUB-11: the managed install now reaches :8804 and :8805 — HAProxy routes `/syncplay/` and `/relay/federation/` on the existing frontends, `--no-proxy` opens both in ufw, docs carry the full port-reachability law — 2026-10-29

Review `hub__devops` MAJ-1: the installer opened 80/443 + `:8802` and routed only
`/` and `/client/` through its HAProxy fragment, while `:8804` (SyncPlay watch
parties) and `:8805` (federation master ingress) were wired into nothing — on a
ufw-active VPS browser clients and leaf-hub dials were silently refused, and no
document named the cause. The installer's existing posture adjudicates the cure:
it is not open-nothing (it opens `:8802` outright and proxies `:8803` by path),
so both surfaces follow the house idiom they were missing. Shipped in
`scripts/install.sh`: named `SYNCPLAY_PORT`/`FEDERATION_PORT` vars matching the
`config/server.php` defaults (the fresh unit's wait-for-free-ports gate uses
them; the old-unit retrofit intentionally keeps its literals — it rewrites the
exact line shipped before these vars existed); all three frontend-fragment
variants (TLS, HTTP+domain, HTTP no-domain) gained `be_hub_syncplay` (path_beg
`/syncplay/`) and `be_hub_federation` (path_beg `/relay/federation/`) ordered
before the `be_hub` catch-all, with matching loopback backends; `--no-proxy`
installs now `ufw allow` both ports (best-effort `|| true` idiom, plaintext-WS
close-it-again hint printed) and the summary/SKIP_HAPROXY info blocks enumerate
every listener. Under the managed proxy no new port opens: clients dial
`wss://<domain>/syncplay/{server_id}` and leaves dial
`wss://<master-domain>/relay/federation/{hub_id}` over the existing 443 — which
finally makes `docs/websockets.md`'s long-standing "TLS terminates upstream"
promise for `:8805` satisfiable by an artifact in this repo. Docs: README gains
a per-port reachability table and `:8804`/`:8805` nginx locations (HTTP/1.1
upgrade, `proxy_read_timeout 3600s` mirroring the managed `timeout tunnel 1h`,
bearer-subprotocol-never-query auth note); `docs/websockets.md` gains
"Getting there" paragraphs in both worker sections. No PHP touched. Disclosure:
`tests/` carries no install.sh-parsing venue (grep-verified — the
artifact-parsing family here covers workflows and Dockerfiles only), so no
red-on-parent script pin was fabricated; the gate was `bash -n` plus
eyeballed-against-server-precedent fragment review, and the server installer's
`^backend be_hub\b` merged-config check is immune to the two new backend names
(`_` is a word char).

### Fixed — M-HUB-09 r3: CORS preflight answers AFTER the route middleware chain — the pre-auth allow-answer oracle of 72707074 is cured; public paths still pre-answer — 2026-10-29

Review round 2 on the CORS lane (finding relayed from the r2 reviewer;
`hub__secnet` custody lens): `Router::dispatch()` short-circuited `OPTIONS`
before any route middleware ran, so every authed endpoint answered
`204` + `Access-Control-Allow-Methods` to a credential-free probe from an
allowlisted origin — and the no-`Origin` arm answered the same truthful verb
list to any socket. That is a pre-auth route-and-verb enumeration oracle
sitting in front of the very gate the endpoints are built on, plus an
auth-free flood path. Cured by position: `dispatchPreflight()` now matches
the path, keeps the silent 404 deny for disallowed origins (deny-before-work
— the probe neither costs nor learns from the chain), and then runs the
matched routes' deduplicated middleware union before answering. Authed paths
therefore see what an unauthenticated GET sees — the byte-identical 401
`auth.required` challenge (`/api/` JSON arms) or login redirect (HTML arms) —
and since preflights carry no `Authorization` by spec, cross-origin browser
calls to authed hub REST are blocked by design; the verb list never leaks
pre-auth, and a probe that really presents accepted credentials still gets
its 204 (the law is AFTER auth, not NEVER). Public routes (empty chain) keep
pre-answering exactly as shipped. Consequence owned openly: desktop hub-mode
cross-origin authed REST is out of preflight reach again — the same posture
as an unauthenticated GET flood pays per request; no REST limiter exists on
either arm (router cost is regex-scan + challenge build, zero DB when no
token is present). `Vary: Origin` coverage restated with the arms it now
includes (allow, deny, challenge, handler); openapi CORS section rewritten
to the position law; the maintenance 503 continues to gate `OPTIONS`
pre-router without CORS headers (caveat carried). Tests: the two pre-auth
positioning pins flipped to the new law, four new behavioral pins added
(401-not-204 for allowlisted pre-auth probes, no-Origin enumeration closed
on authed paths, credential-carrying probe still clears to 204, public
truthfulness intact) — 3 red at 72707074, green here.

### Fixed — M-HUB-08 r2: the party lane's `@phlix/ui` seam premise corrected to the shipped export truth; true justification + two-producer cross-pins; copy-link hint + leaveParty send guard from r1 minors — 2026-10-29

Review `hub__casualgamer` M8-r1 MAJOR-1: the M-HUB-08 entry below (and both
shipped docblocks) claimed the vendored `@phlix/ui` "exports none of that
member-facing surface at the package entry" with `hubRelay.d.ts` cited as an
unexported subpath. Disk-false at the exact pin (v0.99.10):
`node_modules/@phlix/ui/dist/index.d.ts:15-16` declares — and the runtime
entry `dist/phlix-ui.js` exports (verified by bare-node `import('@phlix/ui')`:
`HUB_SYNC_PLAY_PORT` → `8804`, `buildHubRelayUrl('https://hub.example.com',
'srv-7')` → `wss://hub.example.com:8804/syncplay/srv-7`) —
`openHubRelayConnection`, `closeHubRelayConnection`, `getHubRelaySocket`,
`parsePendingCommandFrame`, `buildHubRelayUrl`, `HUB_SYNC_PLAY_PORT` and the
`HubRelay` types. Only the `SyncPlayPage` COMPONENT is genuinely unexported.
The historical entry stands verbatim (history rule); this corrects the record.
`watchPartyWire.ts` keeps the re-stated dial law on its TRUE justification —
the ui's `openHubRelayConnection` is a store-bound
`pending_command`/`play_media` consumer that ignores every `syncplay_group_*`
frame (wrong shape for party ops; the page owns its raw socket) — and the two
8804 law producers are now pinned against EACH OTHER (new `node --test`
cross-pins: port equality vs the entry, byte-identical URL output on four
cases, an entry-declaration text pin, and a regression pin forbidding the
false premise's return). Same-review cures: MINOR-1 — the copy-link hint said
"the host holds the link"; every member receives the same `group_id` in
`syncplay_group_state` and the readonly field shows the link to all, and the
hint now says exactly that (test-pinned, false sentence regression-pinned);
INFO-1 — the post-leave `syncplay_group_list` refresh send now rides the same
`readyState === WebSocket.OPEN` guard as the leave send (counted pin: two
sends, two guards); MINOR-3 — record-only: mint success is 201
`{token, expires_at, server_id}` (`ClientRelayTokenController::mint`:98) — the
r1 fix report's row said 200 `{token, expires_at}`; the shipped client reads
`Response.ok`, so behavior never depended on it (corrected in the r2 fix log);
MINOR-2 — headSha CI picture disclosed in the r2 fix log (the two inherited
static-analysis reds are not lane-caused: zero `src/` diff). Zero `src/` PHP
changes, zero openapi, zero new wire codes; web-ui `node --test` 114 → 120
(+6 mine); SPA re-vendored in THIS commit (`node_modules` untouched —
docblock/copy/template script changes moved the party chunk
`index-C-XtuEtB.js` → `index-BhdI-X1t.js`; `vite build` deterministic ×2,
aggregate md5 `36316c7776f4b530bbd1080317de8215` over the sorted per-file
md5sums of every file under `public/assets/app`).

### Added — M-HUB-09: hub REST answers CORS preflights — default-deny, env-configured `Access-Control-Allow-Origin` — 2026-10-29

Review `hub__crossfe` MAJOR-1: "Zero CORS coverage on hub REST while its own
vendored UI is wired to call" — true at the tip. The router keyed routes by
method with no `OPTIONS` arm (`src/Http/Router.php`), so every preflight —
mandatory for the `Authorization`-bearing / JSON-body calls the vendored
`@phlix/ui` bundle makes — died at 404. The Windows client runs that same
bundle from an `app://` origin against an absolute `https://` hub base
(`phlix-windows-client` `resolveConfig.ts` hub mode), where Chromium enforces
CORS: every hub-mode REST read failed while the CORS-exempt relay WebSockets
kept working — the half-alive platform mode. Browser portal traffic is
same-origin and needed nothing; RN/Tizen/Roku networking is not
CORS-governed (verified read-only at each client).

Cure is provider-side and documented. NEW `src/Http/CorsPolicy.php`: a
default-deny allowlist parsed at the boundary from
`PHLIX_CORS_ALLOW_ORIGINS` (comma-separated exact lowercase origins; a
malformed entry — wildcard, path, space, uppercase — throws at construction,
i.e. loud at worker boot, not silently inert at request time). `OPTIONS`
short-circuits in `Router::dispatch()` BEFORE route middleware (preflights
carry no `Authorization` by spec), answers 204 no-body with
`Access-Control-Allow-Methods` naming exactly the verbs registered for the
path, `Access-Control-Max-Age: 600`, a mirror of the requested headers, and
`Vary: Origin`; `Access-Control-Allow-Origin` echoes the requesting origin
only when allowlisted, and `Access-Control-Allow-Credentials` is NEVER
emitted — hub REST authenticates with bearer tokens, and no cross-origin read
can ride a hub cookie. Allowlisted origins also get ACAO on the ACTUAL
replies (a preflight alone is not enough — Chromium re-checks the real
response), including middleware short-circuit 401s, or the browser sees an
opaque network error instead of the hub's own answer. Deny is silent by
design: a disallowed-origin preflight gets the byte-identical 404 envelope as
an unknown path — probing from a website cannot map the route table (the
collections no-oracle law). Requests with no `Origin` header (same-origin,
CLI, health probes) see byte-identical responses to the pre-CORS hub. Desktop
hub-mode consumers need `app://-` in the list — deliberately operator opt-in,
not pre-granted. `openapi.yaml` documents the policy incl. the honest
caveats (static-file fast path, maintenance 503 and streamed relay bodies sit
outside it); no new routes, no new wire codes. Tests: NEW
`tests/Unit/Http/CorsPolicyTest.php` + `tests/Unit/Http/RouterCorsTest.php`
(37 cases) incl. a middleware-call recorder proving `OPTIONS` runs zero
route middleware, deny≡unknown-path indistinguishability, the exact preflight
header set, decoration matrix and method-key regression; mutation probes:
strip the short-circuit → 3 named reds, undecorate the 401 → 1, allow-all → 6.

### Added — M-HUB-10: every WS surface now has a written keepalive/liveness story, traced from code — 2026-10-29

Review `hub__crossfe` MAJOR-2: client-facing WS surfaces (`:8803` mount,
`:8804` SyncPlay relay) have no heartbeat/keepalive story. Traced from code
at this tip and documented, per surface, in `docs/websockets.md`: a new
intro glance table plus a keepalive subsection in each port's section.

Truth shipped (docs-only; NO new protocol invented): `:8802` carries the
estate's one complete liveness loop (hub 30 s tunnel pings via
`startInMemoryReapers()`, inbound-only `lastFrameAt` refresh, `IdleReaper`
60 s scan / 90 s stale reap, the HB-0.1 window coupling). `:8803` is moot by
construction — every mount is refused with close 1011 in the deployed
topology (M2 banner), so no long-lived socket exists to keep alive or reap.
`:8804` ships NO server-originated ping and NO per-socket idle reap — the
60-second timer only sweeps EMPTY rooms; a silent-but-live member holds its
seat indefinitely (the review's false-eviction worry does not apply:
`IdleReaper` never sees `:8804` sockets and position reports refresh only the
informational room-level `last_activity_at`, which nothing reads for
reaping), while dead-but-silent members persist as ghosts until a real close
reaches `onClose()` — opportunistic, not bounded. The client duty contract
is written out: reconnect-on-drop, `syncplay_group_join` re-entry, and
`syncplay_time_ping` as the only app-level keepalive the vocabulary offers
(browser JS cannot send WS-level control pings; Workerman's automatic pong
answers those it does receive). The known gap — a server-side ping + stale
reap on `:8804` mirroring the `:8802` window math — is disclosed as
owner-level protocol territory, not patched sideways. `:8805`'s glance row
records the traced asymmetry: the dialing role heartbeats every 15 s once
verified; the master's listener consumes them, and a heartbeat against an
already-reaped session closes the zombie link with `session_expired`.

### Added — M-HUB-08: watch parties become findable — `/app/watch-party` page + `/app/party/{server}/{code}` deep link + nav entry, riding ONLY the documented `:8804` canonical wire — 2026-10-29

Review `hub__casualgamer` M5: "Watch parties — the hub's marquee feature
for an end user — are invisible to the end user… I looked everywhere in the
portal for my friend's party: no join screen, no room-code field, no link
handler, no copy." All true at the tip: the portal never used the word
party or room, mounted no syncplay surface, and the `:8804` relay's closed
canonical catalog (docs/websockets.md) had ZERO browser consumers — the
vendored `@phlix/ui` internal `hubRelay.ts` consumes `pending_command`
frames only and none of that member-facing surface is exported at the
package entry (same pin boundary as the M3/M7 pages).

Cure is SPA-side, minimal-invention, wire-first. NEW
`web-ui/src/utils/watchPartyWire.ts` (pure, node-tested): the dial law
(`ws(s)://<hub-host>:8804/syncplay/{server_id}`, port pinned to
`SyncPlayRelayWorker::DEFAULT_PORT` origin-port-never-wins, cross-checked
against the PHP by test), the S237 bearer-subprotocol carrier (token never
rides a URL — client-side re-pin tested), the four documented client ops
(`syncplay_group_create`/`_join`/`_list`/`_leave`) and the typed inbound
parse of `{group, your_id}` / `group_list` / `syncplay_info` /
`syncplay_host_elect` / `syncplay_error` exactly as the hub frames them
(`canonicalGroupPayload` second-scale stamps, ms position). NEW
`web-ui/src/pages/HubWatchPartyPage.vue`: server picker off
`GET /api/v1/me/servers`, per-attempt token mint
(`POST /api/v1/me/servers/{id}/relay-token` — re-minted, never cached, 1h
TTL law), start/join-by-name/leave/list live rooms, copy-link, roster and
playback anchor. `main.ts` gains the `Watch Party` menu entry (personal
surfaces, not the admin gate) and BOTH routes; the deep route is
deliberately NOT `meta.public` (minting needs the session; the login
round-trip lands back on the party). Zero new endpoints, zero new wire
codes, zero `src/` changes, `openapi.yaml` untouched; every refusal renders
its real reason visibly (mint `server.not_owned`, wire
`syncplay.group_not_found`/`NOT_HOST`/…, `UNKNOWN_MESSAGE`,
`hub.protocol_unsupported` — the sentence maps are tripwired against the
controller and docs sources so drift reddens the named test, not the user).

Honest scope, shipped in the page copy: hub rooms key on
`(server_id, owner)`, so a party spans the OWNER ACCOUNT's devices — a
friend on another account cannot join it yet (guest access is a hub
capability still to come; reported to the owner reel, never faked as UI).
Party names ARE the join codes (the hub mints no ticket —
`group_id == group_name`, auto-create on join, first joiner hosts; the page
says so instead of performing secrecy theatre).

Measured: web-ui `node --test` suite 78 → 114 tests (+36, zero prior
failures touched); SPA re-vendored under `public/assets/app` in THIS commit
(`vite build` deterministic ×2, aggregate md5 `fa8c15303a9c039099fb4550f5d9d049`),
satisfying the ci.yml SPA-freshness gate by footprint. Venue disclosure
(carried from HUB-05): the web-ui suite runs in NO CI workflow — the tests
are `npm test`-local only, so the cross-language tripwires above are the
current teeth until a hub CI leg runs them.

### Fixed — M-HUB-07: the hub account becomes manageable by its own owner — POST /api/v1/me/password (self-service password change) + a hub-local security page actually mounted and reachable — 2026-10-29

Review `hub__casualgamer` M7: an owner could not change their own hub
password anywhere. `src/Application.php` registered only
`/api/v1/auth/{register,signup,login,logout,refresh}`; password reset lived
exclusively under the ADMIN group (`POST /api/v1/admin/users/{id}/reset-password`,
`[$authMiddleware, $adminMiddleware]`) — an admin action *on other users*.
The SPA's second half was worse in a different direction: the route
`/app/settings/security` existed but mounted the VENDORED `@phlix/ui`
`SecuritySettingsPage` (v0.99.10), whose only calls are webauthn
(`GET/DELETE /api/v1/me/webauthn/credentials`, `POST /api/v1/auth/webauthn/register/*`) —
the hub serves ZERO webauthn endpoints and `ServerProxyController` has no
webauthn allowlist, so every button was a 404 round-trip; and the hub menu
carried no Security entry at all.

Server: NEW `src/Auth/CurrentPasswordInvalidException.php` (typed,
`SignupsDisabledException` shape) and `AuthManager::changePassword()` —
proof-first order: rate-limit bucket → `verifyPassword` on the CURRENT
password (failure: `logFailedAuth('password_change_current_invalid')` +
typed exception, so a wrong current password can never even learn that the
new one was weak) → the password policy EXTRACTED from `register()` into
`assertPasswordPolicy()` (8..`MAX_PASSWORD_LENGTH`, both historical
messages byte-ident — `register()` behavior unchanged by construction) →
`UserRepository::update()` (the same `password_hash(PASSWORD_ARGON2ID)`
idiom) → audit `user.password_changed` (`self_service` ctx) → info log.
NEW `src/Http/Controllers/UserPasswordController.php` registered via
`registerUserPasswordRoutes()` inside the `/api/v1/me` group behind
`[$authMiddleware]` — NOT the admin group — with the `MeController`
defensive `auth.required` 401 idiom. ZERO new wire error codes: every arm
reuses registered vocabulary (`auth.invalid_credentials` / `auth.missing_credentials`
/ `validation_failed`, verified against the contracts `error-codes.json`);
the `ErrorCodesContractTest` +6 lines are `OPAQUE_CODE_FEEDS` INVENTORY
rotation with every call-site arm byte-pinned by `UserPasswordControllerTest`.
`openapi.yaml` documents the operation (`x-phlix-middleware: [AuthMiddleware]`,
200/400/401/429) including the honest scope note the review's evidence
demanded: other sessions' access tokens ride out their TTL — the hub's
`RefreshTokenRevocationService` offers only per-jti `revoke()`, no bulk
API — matching how `AdminUserController::resetPassword` behaves today.
`RouteManifest` gained the `GATE_AUTH_JSON` row (anon⇒401 proven by the
real-router `RegistrarAuthGateTest`).

SPA: hub-local `web-ui/src/pages/HubSecuritySettingsPage.vue` now backs
`/app/settings/security` (main.ts drops the vendored `SecuritySettingsPage`
import), the menu gains a Security entry, and the pure
`web-ui/src/utils/passwordForm.ts` module pre-flights the form client-side
(current-password check first) and maps server codes to human sentences; a
cross-language tripwire test fails if any mapped code drifts from the
controller's actual `errorFrame` literals. The passkeys section ships the
truth ("This hub does not offer passkey sign-in yet — …"), not a dead form.

Tests: `AuthManagerPasswordChangeTest` (8: wrong-current refuses with the
typed exception + audit + ZERO write; short/long new-password reject with
the exact registration wording; success rotates the hash for that user id
ONLY — other-account pin via id-scoped `expectOnce`) + `UserPasswordControllerTest`
(7: every envelope arm + M2 sentence-in-`error` law + anon 401) + web-ui
`node --test` 59→78 (19 new; disclosure per HUB-05: the web-ui node suite
runs in NO CI today — pins here, wire CI when the venue lands).

Gates: full `Unit,Integration` serial on this tree 5078 tests / 44839
assertions / 0 failures / 30 skipped on the documented no-swoole venue —
the sole 3 ERRORS are the known swoole-only `RelayProxyBridge` trio, green
17/17 on the default ini (same disclosure as M-HUB-06); Integration half
125 real-DB cases / 0 skipped / 0 failed (S173 floor 31, script's only red
here is the 30 venue skips); `scripts/parallel/test-durations.json`
re-blessed from the serial junit (265→267 unit entries); S299 phpcs corpus
573 files 0 E / 0 W; phpcs PSR-12 clean on every touched file; phpstan
CI-faithful error set byte-identical to the 5731fc79 worktree baseline
(zero findings in touched files, both with/without swoole); SPA rebuilt
from a FRESH `npm@11 ci` deterministically x2 (aggregate md5
9e262ec61e550f11ce857703c8eb37f5, committed here) and the bundle carries
the literals `/api/v1/me/password`, `app/settings/security` and the
passkey truth sentence; `git diff --exit-code -- public/assets/app/` clean
post-second-build (S253).

Known residual (upstream, NOT hub-side hacked): the vendored
`SettingsPage.vue` (@phlix/ui v0.99.10) mounted at createPhlixApp's DEFAULT
`/app/settings` route still embeds `<SecuritySettingsPage/>` (the webauthn
page) inline in its Security tab — hub cannot override that same-path
default (extraRoutes push AFTER defaults), so the fix belongs in a phlix-ui
tag + re-vendor cascade. Flagged as a ui rider.

### Fixed — M-HUB-06: Shared With Me surfaces hub-vantage liveness — dead buttons become honest states — 2026-10-29

Review `hub__casualgamer` M3: a member's only action on a shared library
was `window.open(access_urls…)` — hostnames copied VERBATIM from the
owner's heartbeat-advertised `hostname_candidates_json`, with the single
gate "is the array empty?". A NAT-hidden friend's server rendered as a
permanently dead button that never explained itself. Cure adds zero new
infrastructure: the hub already holds honest signals — `servers.status` +
`last_seen_at` (HeartbeatHandler, DB clock per R19-04) and open
`relay_sessions` rows (the verbatim EXISTS idiom of
`ServerInfoHandler::getOwnerAndStatus`) — and the reaper's own
`DEFAULT_OFFLINE_THRESHOLD_SECONDS` (180 s) defines estate "silent".

NEW `src/Hub/ShareServerLiveness.php` — pure mapper
status+lastSeen+relayActive → `reachable | unreachable | unknown`
(disabled→unreachable; open tunnel→reachable; online+fresh→reachable;
online past the reaper window→unreachable (pre-reaper truth);
claiming/never-seen/foreign vocabulary→unknown — never false-live).
`getSharedWithMe()` SQL gains the three signal columns (`UNIX_TIMESTAMP`
epoch-vs-epoch, TZ-safe) and every incoming share payload gains the
ADDITIVE trio `server_liveness` / `server_last_seen_at` /
`server_relay_active` (`SharedLibraryDto` defaults to neutral unknown, so
pre-existing 12-arg call sites are untouched). ZERO new wire codes —
phlix-contracts registry untouched, errors.ts cites none of the changed
files. `openapi.yaml` documents the real `{outgoing, incoming}` shape with
a new `IncomingLibraryShare` schema carrying the enum + epistemic framing.

SPA: the vendored `SharedWithMePage` lives in the pinned `@phlix/ui`
tarball (v0.99.10) and cannot show per-share state, so `/app/shared-with-me`
now mounts a hub-local `HubSharedWithMePage.vue` (HubPageHint wrapper
idiom, plain HTML + theme-inherited scoped styles). Display law is a pure
module (`web-ui/src/utils/shareLiveness.ts`, node-tested): unreachable or
addressless shares DISABLE the Open button AND render the reason visibly
(not hover-only); `unknown`/loading stays neutral — unverified is not
disproven; reachable shows "Reachable from hub"/"Connected via relay"
badges with the hub's last-seen timestamp. The label states the HUB's
vantage, never a promise about the member's network path. `safeHref` is a
byte-faithful port of the M-UI-11 blocklist (the v0.99.10 barrel predates
the export; retirement note carried in-file).

Tests: `ShareServerLivenessTest` 14 methods (truth table incl threshold
boundary ±1 s, reaper-constant drift tripwire via reflection);
`LibrarySharingHandlerTest` +4 (SQL-idiom law pin, reachable/unreachable
pass-through incl emulate-prepares numeric-string shapes, absent-columns
→ unknown); `SharedLibraryDtoTest` +1 (additive-defaults law); web-ui
`node --test` 35→58 (23 new: truth table, badge registers, safeHref
control-char obfuscation, wire-of-component source pins — removing the
`:disabled` gate or the visible-reason binding reddens a NAMED pin,
mutationally proven — and a cross-language TS↔PHP vocabulary tripwire).
SPA rebuilt deterministically x2 (aggregate md5
928fe4e15bb0f70b62b3c8fccc3bf6b8 on two consecutive builds, committed here);
full Unit suite serial 4935 tests / 43286 assertions / 0 failures / 30
skipped on the documented no-swoole venue (host swoole 6.0.2-dev core-dumps
the serial monolith; the 3 swoole-only RelayProxyBridge cases error there
and pass 17/17 on the default ini); S299 phpcs corpus 569 files 0 E / 0 W;
phpstan error set byte-identical to the f85f48ec worktree baseline (zero
errors in touched files).

Member-side relay PROXYING is deliberately not shipped: the tunnel trust
boundary is owner-gated (`ServerProxyController` `server.not_owned`), and
widening it to collaborators is an owner-level architecture decision —
the review's own prescription was honesty at the point of need, which is
what landed.

### Fixed — M-HUB-05: the member-facing error channel now speaks human — all 46 failure envelopes of the share/invite controllers route through the canonical `Response::error` with `message` mirroring `error`, so the pinned client's `error`-first precedence can never surface "Conflict" — 2026-10-29

Review `hub__casualgamer` M5: a member whose share hit the collaborator
cap was shown the bare HTTP reason phrase "Conflict". Root cause is a
channel inversion: the pinned `@phlix/ui` client `extractError`
(`src/api/client.ts`) returns `payload.error` BEFORE `payload.message`,
while the hub's hand-written `status()->json()` arms parked the HTTP
phrase in `error` and the human sentence in `message`. The client is not
hub-editable (pinned v0.99.10 remote tarball; hub tracks only web-ui's 17
own files), so the cure is the wire — the review's own alternate fix,
"put the sentence in `error`, always". Every guard and handler arm of
`LibraryShareController` and `InviteLinkController` (46 sites) now flows
through one private `memberError()` builder per controller:
`(new Response())->error($status, $registeredCode, $human, ['message' => $human])`.
`message` mirrors `error` so the sentence renders identically under
either client precedence; the pass-through arms (`invalid_request`,
`invalid_invite`, `invalid_permission`, `invite_expired_or_exhausted`)
normalize a whitespace-only handler message to a fail-safe sentence
because the pinned client's `typeof === 'string'` test renders an empty
`error` verbatim — the member channel must never ship one. ZERO new wire
codes: the code multiset is byte-identical HEAD vs tip (46 = 46,
perl-extracted and diffed), every code already registry-registered; the
machine-facing claim envelopes (`ServerClaimController`) stay untouched
under the M-HUB-04 string-matching law, and their wire tests stayed green
unmodified. Census consequence: the two `memberError()` builders are new
opaque feeds into the swept helper, enumerated in
`ErrorCodesContractTest::OPAQUE_CODE_FEEDS` with `hop:` reasons (added
from the measured red the enumerator itself raised).

New `MemberErrorProseTest` (16 methods) pins every arm: statusCode, the
exact registered code, the byte-exact human sentence, `error === message`,
key order `error,code,message`, a non-empty `error`, and an HTTP-phrase
reject list {Conflict, Bad Request, Not Found, Gone, Unauthorized,
Forbidden, Internal Server Error, Unprocessable Entity}. Teeth: planting
'Conflict' back into the share quota arm reddened exactly one test;
restored, green. The era controller suites and the quota wire-law suite
asserted status/code/message only and passed unmodified. New
`web-ui/tests/error-envelope.test.ts` pins the client side: `extractError`
still checks `error` before `message` (source-text pin — a ui precedence
change reddens it and forces a hub re-probe), the empty-string trap, and
fixture resolution to human prose for every post-cure envelope class.

Measured gates (no-swoole venue, M-HUB-04 precedent): FULL Unit serial
4900 tests/42711 assertions → tip 4916/43242/0 failures/30 skips (delta
exactly +16T/+531A — the new suite); the 3 errors are the swoole-only
`RelayProxyBridgeTest` trio, 17/17 green singly on default ini, CI's
official swoole+uv suite authoritative. S468 duration cache re-blessed
from the tip serial junit (264 entries, +1 = the new test file). phpstan
level 9: zero errors in all four changed PHP files (the 9 pre-existing
host php-uv errors sit in untouched files). phpcs PSR-12 AND the repo
ruleset: 0 errors / 0 warnings on changed files; the S299 corpus gate
went red on three planted line-length warnings mid-lane and green after
the fix — the gate counts warnings. `web-ui` `npm test`: 31 → 35 pass.
SPA untouched by proof: `git diff` over `web-ui/src/` and
`public/assets/` is 0 lines, so the conditional rebuild law does not fire.

### Fixed — M-HUB-04: the MyServers hint no longer promises a refusal string the pinned bundle never renders; the two HTTP-409 claim refusals are pinned distinguishable end to end — 2026-10-29

Review `hub__casualgamer` M1: a member claiming at their quota was told
"already claimed". Re-measured at the tip, the review's server-side premise
is FALSE: `ServerClaimController::mapError` emits the quota arm as the
registered `quota.exceeded` code with 'Server quota reached for this
account' riding `message`, and `Response::error` merges
`['error'=>…,'code'=>…] + $extra` — the left-hand registered pair structurally
wins, no default table can clobber it. The residual mislabel is CLIENT-side:
the pinned `@phlix/ui` `claimServer.ts` resolves failure kind from a code
table that lacks `quota.exceeded`, so the 409 falls to its status-keyed
'already_claimed' copy — that cure belongs to the ui repo + tag cascade
(contracts law freezes the hub's status/code; reshaping here would break
every registered consumer). The genuinely hub-owned defect was the promise
itself: `web-ui/src/pages/HubMyServersPage.vue` told members a refused claim
arrives with “Server quota reached” — copy the vendored bundle never emits
(grep-proven: the parent-served `index-BGYDJAxx.js` carries the quoted
string verbatim). The hint now describes the CAUSE (a correct code refused
anyway ⇒ the `server.max_servers_per_user` cap) — wording that stays true
before and after the ui mapping lands.

Hub half of the law pinned by the new `ServerClaimQuotaMessageTest`
(4 tests, 19 assertions): both 409 arms render byte-exact registered frames,
they stay distinguishable on `message`/`code`/`error` simultaneously, and
the `error()` merge precedence is asserted so any future default-message
clobber reddens the suite instead of mislabelling members. Teeth proven by
two mutations in a scratch parent checkout: merging extras LAST (clobber)
kills the precedence pin; copying the already-claimed sentence into the
quota arm (the exact regression class this review names) kills 2 tests. The
S468 duration cache carries the new file (`DurationCacheTracksSuiteTest`
reds on inventory drift — 3 reds demonstrated on the parent cache with only
the new file added, so the rotation is load-bearing, not churn). The SPA was
rebuilt from the committed lockfile (`npm@11 ci && vue-tsc && vite build`):
58 chunk/map pairs rotate on content hash, `index-CjtIAQuW.js` replaces
`index-BGYDJAxx.js` (+manifest +index.html refs), and the on-disk artefacts
are byte-reproducible — a second clean build leaves the 210-file tree at the
same aggregate md5 `4ede0548d9d00937c73d1caff451b365`, satisfying the S253
gate premise locally. ZERO new wire codes.

Measured gates (no-swoole venue — host swoole 6.0.2-dev segfaults
`CuratedHookDeliveryProbeTest`, reproduced exit 139): FULL Unit serial
parent 4896 tests/42691 assertions/3 env-errors/30 skips → tip
4900/42711/3/30 (delta exactly +4T/+20A: 19 from the new suite, 1 from
`CoverageMetadataPolicyTest` iterating one more tracked file); the 3 env
errors are the swoole-only `RelayProxyBridgeTest` trio, 17/17 green run
singly on default ini, and CI's official swoole+uv suite is authoritative.
phpstan level 9: tip and parent carry the SAME 9 pre-existing host-env
errors (missing php-uv), zero in touched files. phpcs PSR-12 AND the repo
ruleset: exit 0 on both changed PHP files. `web-ui` `npm test`: 31 pass.
The "2 of 3 servers used" usage readout the review also asks for needs a
vendored-`MyServersPage` render change (payload-only bytes today would ship
dead) and rides the same ui cascade.

### Fixed — M-HUB-03: the count=1 `:8804` relay worker survives a throwing frame handler — per-frame guard absorbs the fan-out throw, answers canonical sockets with the registered `HANDLER_ERROR`, keeps every room alive — 2026-10-29

Review `hub__asphp`: `SyncPlayRelayWorker::onMessage()` guards its edges
well (json_decode type check, typeless-frame drop, TokenBucket
charge-before-parse) but the `switch ($type)` fan-out to
`handleGroupJoin`/`handleCanonical*`/queue ops had NO top-level guard. The
worker runs count=1, so an escaping throw reached Workerman's own catch,
which calls `Worker::stopAll(250)` — ONE crafted frame from ONE member ended
every relayed room on the hub.

Cure: the switch is extracted VERBATIM into `dispatchType()` and the call
site in `onMessage()` wraps exactly the fan-out in
`catch (Throwable)` → `handleFrameFailure()`. The guard deliberately covers
ONLY the fan-out — auth, budget and parse edges above stay outside it, so a
connection-identity bug still escalates loudly instead of being mistaken for
a bad frame. `handleFrameFailure()` logs one RELAY-channel error line
carrying routing facts ONLY (frame type, server_id, client_id, exception
text — never payload values, the estate's log-leak class), answers a
CANONICAL socket with `{type: syncplay_error, error_code: HANDLER_ERROR,
message: "Internal relay error", protocol_version: 1}` — the exact shape and
registered code of the server's own `SyncPlayManager::handleMessage` catch
(:8097 mirrors this same switch wrap; `HANDLER_ERROR` already ships in the
contracts registry and the hub's vendored fixture, so ZERO new wire codes)
— but NOT the server's exception-text echo: handler messages can carry
internals and clients branch on `error_code`, never on debug prose. A
bare-latched socket is answered with NOTHING: the hub's bare dialect has
never had an error-frame path on this port, and inventing one now would
violate the dialect-isolation law this worker's own refusals pin. The reply
send is itself guarded — a failing error frame must not escalate back into
the fan-out path. The connection is kept in every case: a thrower frame
poisons itself, not its socket.

Tests: `SyncPlayRelayFrameGuardTest` (3 tests, 26 assertions) — RED proven
at parent: all three escape `JsonException: Inf and NaN cannot be JSON
encoded` out of the unguarded HEAD worker. The throwers are REAL production
paths, not mocks — payloads crafted to pass every parse edge and hit the
handlers' own `json_encode(JSON_THROW_ON_ERROR)` (`1e999` decodes to float
INF with no json_decode error; bare `time_sync` echoes `client_time` raw via
`handleTimeSync`, canonical `syncplay_playback_queue` passes `media_info`
through raw and the fan-out re-encode throws). Test 1: canonical offender
absorbed, exactly one `HANDLER_ERROR` reply, roommate received NOTHING from
the poison frame and still round-trips normally, both sockets alive, log
carries type+server and never the payload canary. Test 2: bare socket
log-and-drop stays SILENT on the wire, worker answers the NEXT frame.
Test 3: an error reply whose socket died mid-send is swallowed by the inner
catch — no escalation. Mutation teeth: delete the guard and all three
redden; drop the canonical reply, invent a bare error frame, or strip the
inner reply-failure catch and their tests redden.

Gates (venue note, same disclosure M-HUB-02 recorded: host swoole is a
6.0.2-dev build that CORE-DUMPS `CurlCertChainFetcherTimeoutTest` +
`CuratedHookDeliveryProbeTest` — segfault EXIT=139 reproduced at a CLEAN
parent worktree, order-dependent crash position; both pass/skip with swoole
de-scoped, while RelayProxyBridge's 3 `Swoole\Coroutine` cases error OUT with
swoole de-scoped — no single local ini set serves both; CI runs official
swoole+uv and is the authoritative full-green): phpunit serial full Unit,
host swoole IN, the two known host-crashers excluded identically both sides
— parent `4817 tests / 42567 assertions / 1 skipped / exit 0` → final
`4820 / 42594 / 1 skipped / exit 0` (+3 tests / +27 assertions exact);
CI-shape no-swoole full Unit+Integration profile at final: `5021 tests`
(= the published M-HUB-02-final 5018 + 3, DB-less skip-widening disclosed)
feeding the duration bless; targeted new file `OK (3 tests, 26 assertions)`
and `SyncPlay|Relay` set `OK (584 tests, 10181 assertions)`. RED proven at
parent (detached worktree @ae670867 + the new file): all 3 escape
`JsonException: Inf and NaN cannot be JSON encoded`; mutation-stripping the
guard at HEAD reddens exactly the 3 tests (measured twice: 10157 vs 10181
assertions across the filter set, other 581 untouched), md5-verified
restore → green. phpstan corpus = the 9 pre-existing venue errors at parent
(file list identical), ZERO new, both changed files clean;
`scripts/assert-phpcs-corpus.php` 565 files (+1 = the new test file) 0
errors 0 warnings; PSR-12 clean on both changed files. psalm not run locally
(no venue image) — the job's known pre-existing red set (CoroutineHooks/
HookDelivery, 4 errors, M-HUB-02-documented) inherits at parent.
`scripts/parallel/test-durations.json` re-blessed from the final serial
junit (+1 entry, 262 tracked, new-file duty per DurationCacheTracksSuiteTest
— its 3 gate failures + the corpus-gate warning red measured pre-fix, green
post).


### Fixed — M-HUB-02: the leaf federation FrameDecoder is generation-reset — a link that tore mid-frame can no longer splice its residue into the next connection — 2026-10-29

Review `hub__asphp`: `FederationPeerManager` is a process-lifetime singleton
(one per federation worker, count=1) and constructed its binary
`FrameDecoder` ONCE in the constructor (`:256`), reusing it at every
`handleBinaryFrame()` decode across ALL connection generations. When a
leaf→master link tore mid-frame (network flap, HELLO_ACK timeout,
`closeLinkAndReschedule()` identity refusal), the partial bytes stayed
buffered inside the decoder; the NEXT dial — a freshly authenticated,
cryptographically verified channel — then fed its first frames onto the stale
stream: the leftover header absorbed the new frames' bytes and delivered a
SPLICED GARBAGE frame, swallowing the legitimate ones in between.

Re-verified at HEAD ffb63d7d: still live — nothing on any teardown seam
(`onClose`, `onError`, `failHelloTimeout`, `disconnectFromMaster`,
`closeLinkAndReschedule`) calls `FrameDecoder::reset()`; the only buffer
clears are the decoder's own pre-throw resets on invalid-type/overflow, which
a torn-but-valid prefix never triggers. Estate-wide decoder audit:
FederationRelayController (`:8805` master role) and ClientMountController
(`:8803`) key their decoders PER CONNECTION (`spl_object_id`) and unset them
on close — healthy, untouched (and the mount bridge has been fail-loud 1011
since M-HUB-01); `Tunnel::serverDecoder` is per-Tunnel-instance — healthy.
Only the leaf role shared one decoder across generations.

Cure: `establishConnection()` calls `$this->decoder->reset()` at the head of
every dial — the convergence seam of ALL generation transitions (bytes reach
the decoder only via the `onMessage` closure this method binds, which is
bound strictly after the reset), mirroring the class's own H-4 law in
`sendHubHello()` ("a new ceremony starts untrusted — nothing carried over")
stream-side, and the estate's latch-reset-first precedent (e225443). Recorded
as law 8 in the class header.

Tests: `FederationPeerManagerDecoderGenerationTest` — RED proven at parent:
gen 1 tears with a 7-byte DATA header buffered, `disconnectFromMaster()`, the
REAL `establishConnection()` dials gen 2 (Select loop, loopback URI, socket
destroyed), a clean HEARTBEAT arrives on a recording mock: pre-fix the stale
header consumed the heartbeat's bytes as its payload — the spliced garbage
DATA frame hit the H-4 unverified-channel gate (`logFailedAuth` fired — the
RED witness) and the heartbeat never answered; post-fix exactly one pong,
zero audit noise, zero residue carried onward. Control pin: reset is
per-GENERATION, not per-message — a frame legitimately split across two
messages of the SAME live link still accumulates and answers once.

Gates (venue note: host `mysqld` on :3306 is auth_socket-only and host
swoole is a 6.0.2-dev build that CORE-DUMPS two hook suites — proven
identically at clean parent worktree; lane ran its own docker mysql:8.0.43 on
127.0.0.1:33170 and the full serial profile with swoole de-scoped):
phpunit serial full Unit+Integration parent `5016 tests / 44117 assertions /
3 errors / 30 skipped` → final `5018 / 44136 / 3 errors / 30 skipped /
0 failures` (+2 tests exact; the 3 errors are the pre-existing host
`Swoole\Coroutine`-absent RelayProxyBridge cases, identical both sides);
CI-shape parallel runner parent-vs-final crash only the same two known
host-swoole files; phpstan corpus = the 9 pre-existing venue errors at parent,
ZERO new (own file-scoped run `[OK]`); `scripts/assert-phpcs-corpus.php`
564 files 0 errors 0 warnings; PSR-12 + repo standard on changed files clean.
`scripts/parallel/test-durations.json` re-blessed from the final serial junit
(+1 entry, new-file duty per DurationCacheTracksSuiteTest).

### Fixed — M-HUB-01: the `:8803` client-mount WS now FAILS LOUD — declared unavailable in the multi-process topology — 2026-10-29

Review `hub__asphp` M2: `ClientRelayWorker` (port `:8803`) runs as its own
Workerman process, and its `onWorkerStart` docblock confessed the
consequence — "the client worker owns no tunnels and joins no channel
broker". `ClientMountController::onWebSocketConnect()` nevertheless resolved
the container's `TunnelManagerInterface` and called `acceptClient()` against
a registry that is PER-PROCESS: tunnels register only via
`TunnelManager::acceptServer()`, whose sole production caller is `RelayWorker`
(`:8802`, count=1). In the `:8803` process the registry is forever empty, so
every mount silently died in the "no active server tunnel" branch with WS
close **1013 Try Again Later** — a retry invitation for a surface that can
never serve.

Re-verified at HEAD (a5f3a0a6; these files untouched since the review) and
re-audited estate-wide: ZERO consumers connect to `:8803` (clients stream
through the live HTTP relay proxy `/api/v1/servers/{id}/proxy/*`;
`phlix-ui/src/api/hubRelay.ts` targets `:8804`).

Cure (B — fail-loud), because wiring (A) is a design-level rebuild: the
workerman/channel broker already runs in-repo (`RelayProxyProtocol`
REQUEST/CANCEL + per-request reply events) but its protocols are
request/response-shaped; a raw client mount needs a PERSISTENT BIDIRECTIONAL
byte pipe with per-mount flow control (the Tunnel data plane keys queues,
drain timers, and throttle buckets on same-process object identity). Either
folding client WS onto the `:8802` worker (port/LB/security-zone merge) or a
new per-mount bridge protocol over the broker is an owner-level architecture
call — recorded in the lane memo, not invented here.

Shipped: `onWebSocketConnect()` now refuses at the top with a real close
frame **1011** (do-not-retry) and a `client_mount_bridge_unavailable`
relay-log warning carrying server_id + authenticated user_id — the auth
ladder (IP limiter → relay token → ownership re-confirmation) still runs
FIRST, so refusals stay attributed and flood-cheap. No new wire codes: the
HTTP signpost keeps the registry-pinned `relay.client_ws_endpoint`
(`UPGRADE_REQUIRED` / `NOT_IMPLEMENTED_VIA_HTTP` literals intact) and gains a
machine-readable `available: false` field; its steer prose now names the
live proxy path instead of promising a dead mount. The bind body was deleted
(the S42 throttle-at-mount chain behind it becomes a documented rebuild seam;
`acceptClient()`/`ClientConnection` stay as tested building blocks).
Six bug-encoding tests flipped to the new law (refusal even with an ACTIVE
same-process tunnel; throttle registry never consulted; zero server-ward
frames; rate-limiter discriminator 1013-throttle vs 1011-refusal) — red
before, green after. Docs truth pass: README worker table + proxy section,
`docs/websockets.md` `:8803` banner + Messages + the `:8097` "reaches it
through the :8803 mount" claim, openapi overview/credential prose, the
`x-phlix-websockets` Client-mount block (new `availability` + `closeCodes`),
and the `/client/{server_id}` path (its 200/404 response block replaced by
the 400/426/501 it actually answers).

Completion pass (takeover lane M-HUB-01T): the controller is fully STATELESS —
the now-unread `ContainerInterface` constructor parameter was removed together
with its provider-factory wiring (`new ClientMountController()`), and the three
remaining test construction sites dropped their container mocks (the
`WorkermanHeaderBoundaryTest` `unusedContainer()` helper retired;
`ClientMountControllerTest`'s throwing-stub premise comment rewritten to the
stateless law). Docblock truths the flip makes stale were corrected in the same
commit: `Application`'s `/client/{server_id}` route comment no longer says
clients "actually mount" there, and the `TunnelManagerInterface` alias comment
in `HubServicesProvider` no longer lists `ClientMountController` among the
registry's resolvers. Mutation-proven against this tree: silent-drop refusal
→ 5 reds; 1013-instead-of-1011 → 5 reds; dropped `available` field → red.

### Fixed — HUB-CI-FIX lane: three push-proven-red gates cured before the unpushed chain lands — 2026-10-15

The endgame review of the unpushed HUB chain (…→dad6455) proved three CI gates
would redden on push. All three are cured here, none by weakening a check.

- **PHPStan level 9 (30 errors → 0).** Every finding sat in the two HUB-DB
  real-MySQL tests (`ClaimCodeNormRealDbTest`, `InviteTokenHashUniqueRealDbTest`):
  `cast.string`/`cast.int` on driver `mixed`, `method.nonObject` on
  `PDOStatement::query()|false`, offset-access on `mixed`, plus one broken
  `/**  list<…>` docblock (missing `@var`) that degraded a row to `mixed`.
  Fixed per the estate boundary-parser precedent (phlix-plugin-trakt d477b85):
  `stringField()`/`intField()` (and `parseRow()`/`parseRows()` on the PDO side)
  parse each driver value once, fail LOUD with the column name on null/array/
  object, and normalise scalars exactly as the previous casts did — zero
  assertion-semantics change; both files re-ran green against real MySQL.
  Verified `./vendor/bin/phpstan analyze` exits 0 both with local extensions
  and under the CI-faithful no-swoole ini scan (the phpstan job installs no
  swoole — S128 trap documented in `phpstan.neon.dist`).
- **S173 zero-skip gate.** `CoroutineHooksTest::testApplyIsSilentNoopWithoutTheExtension`
  skips whenever ext-swoole is loaded — which CI always is — while
  `scripts/assert-integration-tests-ran.php` `ALLOWED_SKIPS` tolerated nothing.
  Cured via the script's own sanctioned path: one named `Class::method` entry
  with a branch-reachability justification (the no-swoole arm is only
  exercisable on non-swoole venues; the swoole-loaded arms run on CI). The
  allow key was matched against the EXACT PHPUnit-10 junit node produced on
  this swoole host — old script: exit 1 naming the skip; new script: skip
  consumed, gate prints the applied-allowance line on the full run.
- **IdleReaper /tmp litter.** `Ed25519KeyManager`'s cold path mints
  `<key>.lock` (fopen 'c') and never unlinks it; the test's trailing `@unlink`
  pair missed it on every green run and leaked ALL files on any mid-test
  assertion failure — 102 historical strays had accumulated. The test now
  registers key + `.lock` + `.previous.json` the moment the random path is
  derived and `tearDown()` reclaims exactly those files on every exit path
  (zero strays after a full `IdleReaperTest` run; the historical ones — all
  matching this test's unique `phlix_hub_idlereaper_key_*` prefix — swept as
  a one-off, nothing else under /tmp touched).
- **README count currency.** "all 31 migrations" → 35 (disk truth); the
  zero-skip-gate paragraph now states the gate's real semantics — MIN floor 31
  enforced, suite runs 125 integration cases, one justified skip allowance —
  instead of implying the suite is 31 tests. `MigrationFileTest` roster == disk
  re-verified green.

### Fixed — review-fix lane: audit-retention wipe guard + hook-mask pins + socket-port range — 2026-10-15

Adversarial-review follow-ups (campaign 2026-10-14, this lane).

- **MAJOR — `HUB_AUDIT_RETENTION_DAYS=0` armed a mass-delete of
  `audit_logs`.** The config `$envInt` seam (is_numeric) and the provider's
  `is_int` gate both let `0`/negatives through, and
  `created_at < NOW() - INTERVAL 0 DAY` matches EVERY row — the reaper tick
  wiped the audit trail 1000 rows at a time. Fix mirrors phlix-server's
  `StatsCollector::retentionDays()` clamp idiom at the deepest choke point:
  `ServerReaper::normalizeRetentionDays(mixed $raw, int $default)` (non-numeric
  → default, `<1` → default, cap `RETENTION_DAYS_CAP = 36500`) is applied by
  the constructor to BOTH retention windows (heartbeat shares the unclamped
  shape), which falls back loudly and logs a `warning` with
  provided/effective days whenever a dial is rejected. The config seam stays a
  pure forwarder (config files remain autoload-free); the provider's `is_int`
  gate is unchanged because the constructor now normalizes everything that
  reaches SQL. Pins: `ServerReaperTest` +7 (0→365 audit with warning + SQL
  param proof, -5→365, `1` honored, heartbeat 0→7 while the audit window stays
  untouched, cap 40000→36500, direct coercion table), new
  `tests/Unit/Config/AuditRetentionConfigTest` walks env → real
  `config/server.php` → normalize end-to-end (0→365, -5→365, 1→1). Clamp-strip
  mutation reddens exactly 6 tests.
- **MINOR — the hook-mask HTTP arm was under-pinned.** The structural guard
  compared `CoroutineHooks::apply` only against `ChannelClient::connect`, so
  relocating the apply INSIDE the swallowing try (still ahead of connect)
  survived while silently re-opening the R16-01 idle-worker hole. Both worker
  arms now pin the boundary: the first `try {` after each `onWorkerStart`
  assign must open AFTER the apply. Plus a behavioral counterpart in
  `CoroutineHooksTest`: wrapping a worker whose enforcement throws must let
  the `HookDeliveryException` escape the composed callback and starve the
  original — never proceed with an undelivered mask. Mutation (apply moved
  inside the try) reddens exactly the new arm.
- **MINOR — `SharedUiController::configuredSocketBaseUrl()` overclaimed.**
  The docblock promised out-of-range ports are rejected; the grammar-only
  regex admitted `:99999`. Chose to make the promise true (trivial, pin-
  testable) instead of weakening the docblock: the host/port now parse into
  groups and a present port must be 1–65535, else fail-soft `null` (shell
  renders, client keeps same-origin derivation). Five new dataset arms
  (`:65535`/`:1` accepted, `:0`/`:65536`/`:99999` rejected); range-check
  neuter mutation reddens exactly the 3 rejection arms.
- **MINOR — `McpSseStream::headers()` docblock credited a deleted file.**
  `docker/nginx.conf` is gone (image boots Workerman directly); the
  `X-Accel-Buffering: no` prose now says what it is — a hint for any
  operator-fronting nginx-family proxy, no-op for the stock image.

Docs: the `HUB_AUDIT_RETENTION_DAYS` README row states the ≥1 clamp truth.

### Added — R17-07 hardening: admin-delegation validation-before-write — 2026-10-15

Review campaign (2026-10-14) INFO/hardening finding. `FederationPeerManager::
handleAdminDelegation()` stored the frame-carried `peer_id`/`user_id` strings
of the RESERVED master→leaf DATA envelope with no validation against the local
tables: a frame from a cryptographically verified master could still persist
rows that dangle (the `user_id` column has no FK at all; `peer_id`'s FK to
`federation_peers(id)` only turns the same defect into an unhandled MySQL 1452
inside the frame handler).

- **Law.** Every write is now stamped with the LOCAL dialed-peer row id
  (`masterPeerId`) — the frame's identity strings never reach the database.
  Validation-before-write, all refusals logging + auditing a snake_case reason
  via `AuditLogger::logFailedAuth` with zero persistence: non-empty-string
  shape (`admin_delegation_missing_fields`), action ∈ {grant, revoke}
  (`admin_delegation_unknown_action`), a dialed peer row carrying its
  ceremony-bound hub identity (`admin_delegation_no_bound_peer` — stricter
  than the M-5 offer rebase: a privilege write refuses an unbound channel
  outright), wire `peer_id` equal to that bound hub uuid
  (`admin_delegation_peer_id_mismatch`), and `user_id` resolving in THIS hub's
  `users` table (`admin_delegation_unknown_user`).
- **Seam + wiring.** Constructor gains a 9th optional `localUserProbe`
  (callable(string): bool) alongside the existing resolver seams; `HubServicesProvider`
  wires it to `UserRepository::userExists`. The consumer FAILS CLOSED when the
  seam is unwired (`admin_delegation_user_probe_unwired`), and
  `FederationUserProbeWiringTest` resolves the real production container graph
  to pin that the wiring is present — a forgotten seam degrades silently by
  design, so the guard is the loud half.
- **Honesty.** The docblock, `docs/websockets.md` `:8805` DATA row and the
  openapi `x-phlix-websockets` line keep stating the write-only truth: the
  master-side producer is still unimplemented and `isUserAdminOnPeer` still
  has zero request-path consumers — this lane hardens the receiving contract
  for the day both ends light up, it does not enable the feature.
- **Proof.** The handler stays behind the H-4 pre-verification DATA gate
  (`handleDataFrame()`'s `!$this->channelVerified` guard is its only entry
  point — cited in the test comments; all delegation tests drive the payload
  through `handleDataFrame()`, never by reflecting into the handler). 11 new
  unit tests + the rewritten gate-off control in `FederationPeerManagerTest`
  (44 total); mutations: provider probe→null reddens the wiring guard, stripping
  the peer_id cross-check reddens exactly its pin, neutering the user check
  reddens exactly its pin. `scripts/parallel/test-durations.json` carries the
  new/changed file entries.

### Fixed — HUB-DB lane: R19-01 / R19-04 / R19-08 / R19-11 / R20-03 / R20-04 / R17-06 / R18-15 — 2026-10-15

Review campaign (2026-10-14) database and hardening findings for the hub, shipped
as seven commits on master.

- **R19-01 (HIGH)** `ClaimRequestHandler` paired-servers locking SELECT used
  `WHERE REPLACE(claim_code,'-','') = ? FOR UPDATE` — a function over the column
  defeats `claim_code`, forcing a full-table scan under next-key locks during every
  pairing. Migration `048_claim_code_norm.sql` adds
  `claim_code_norm CHAR(8) GENERATED ALWAYS AS (REPLACE(claim_code,'-','')) STORED`
  with `UNIQUE KEY uk_server_claims_code_norm` (the mint is `XXXX-XXXX`, the
  handler's normalizer at entry strips non-alphanumerics and upper-cases —
  `CHAR(8)` fits exactly). The locking SELECT now hits the unique index by
  equality; `ClaimCodeNormRealDbTest` (integration, real MySQL) proves the
  generated-column semantics end-to-end and a unit pin asserts the `REPLACE()`
  form is gone from the query path.
- **R19-04 (MED)** `HeartbeatHandler` wrote `last_seen_at` / `received_at` from the
  PHP clock while `ServerReaper` compares them with SQL `NOW()` — any host/DB
  timezone or clock skew produced false offline flips (and false reaps). Both
  handlers now stamp those DATETIME columns with the DB clock (`NOW()`); the
  `server_heartbeats` insert and the libraries path got the same treatment.
  Int-column `now` payloads are unaffected.
- **R19-08 (MED)** `invite_links.token_hash` carried only a plain INDEX, so an
  atomic-claim `UPDATE ... WHERE token_hash = ?` could in principle over-consume
  on duplicate-hash rows. Migration `049_invite_token_hash_unique.sql` guards
  first (duplicate-hash pre-flight and non-64-hex width audit — both fail loudly,
  server-096 idiom), then `MODIFY token_hash CHAR(64) NOT NULL`, drops the old
  index by its real name and adds `UNIQUE KEY uk_invite_links_token_hash`.
  Every write site already stores `hash('sha256', …)` (64-hex) and the reader
  pre-rejects non-conforming input; `client_relay_tokens.token_hash` is a
  different table and stays as-is.
- **R19-11 (MED)** `audit_logs` was INSERT-only with zero retention. Added
  `ServerReaper::sweepAuditLogs()`: two-phase batched delete (`SELECT id … WHERE
  created_at < DATE_SUB(NOW(), INTERVAL ? DAY) ORDER BY id LIMIT 1000`, then
  `DELETE … WHERE id IN (…)`, looped until exhausted per tick) with deadlock
  retry, armed on the existing maintenance-worker `onWorkerStart` timer group
  (fork-safe). Retention knob: env `HUB_AUDIT_RETENTION_DAYS`, default **365**,
  read per sweep via `config/server.php` — deliberately NOT a `hub_settings` key
  (that would require a phlix-shared schema bump; noted as the upgrade path if
  admins ever need runtime tuning).
- **R20-04 (LOW)** claim-request INFO logs printed the plaintext pairing code.
  Logs now carry `claim_id` plus `claim_code_fp` (first 8 hex of SHA-256 over the
  normalized code); the plaintext survives only in the legitimate wire response.
- **R20-03 (LOW)** the `src/Application.php` static fast-path refused only `.php`;
  `.map` (source maps) and `.tpl` were servable. Ported the phlix-server
  `85c06de1` idiom: `DENIED_STATIC_EXTENSIONS = ['php','map','tpl']` behind
  `isDeniedStaticPath()`, pinned by three new `ApplicationStaticAssetCacheTest`
  cases (deny set, lookalike-servable set, exact-constant reflection pin).
- **R17-06 (LOW)** `ServerProxyController` docblocks claimed the server-side
  parental rating gate "stays inert" for proxied traffic — stale since server
  S301 (`b73f9ffa`): `RelayIdentityResolver` maps the crossing hub UUID to a
  server user via verified account linking, so **linked** users do get the
  server's RatingGate/stream-limit/session protections while unmapped
  principals keep pass-through. Prose corrected; the wire-law test keeps
  asserting that no profile marker crosses the tunnel.
- **R18-15 (LOW)** `FederationPushDispatcher` built PSR-3 messages by
  interpolation (`"Processing {$action} …"`). Log records now use static message
  templates with the variable in structured context (`'action' => $action`),
  keeping the messages groupable.

Verification: targeted phpunit filters over claim/heartbeat/invite/reaper/
federation/static/proxy suites green; `phpcs` PSR-12 and the repo standard clean
on every changed file; PHPStan level 9 clean on changed src+tests. Migrations
048/049 apply under the guarded-MariaDB-compatible idiom and are exercised by
the real-MySQL integration leg.

### Fixed — R12-03 + R12-05 + R12-02(hub) MED: the `/app` SPA shell gains a nonce'd CSP, revalidating Cache-Control, and `__PHLIX__` socket-hint fields — 2026-10-14

(1) R12-03: `SharedUiController::shell()` injected the `window.__PHLIX__` config as
an inline `<script>` with **no nonce**, and the hub had **no `script-src` CSP** on
the shell at all — only `Response`'s F3 baseline (`frame-ancestors 'none'`,
nosniff, X-Frame-Options), applied at render. Ported the phlix-server pattern
(`Server/WebPortal/Controllers/SharedUiController.php` +
`Server/Http/Middleware/SecurityHeaders.php`): the shell now mints a per-request
`base64_encode(random_bytes(16))` nonce, stamps it on both the inline tag and the
`script-src` of a full `Content-Security-Policy` header, so the bootstrap block is
the only inline script that runs without ever adding `'unsafe-inline'`. Directive
set (derived from what the committed `public/assets/app/` bundle actually loads,
not copied from the server):
`default-src 'self'; script-src 'self' 'nonce-…'; style-src 'self' 'unsafe-inline';
img-src 'self' data: blob:; font-src 'self'; connect-src 'self' ws: wss:;
media-src 'self' blob:; worker-src 'self' blob:; frame-ancestors 'none'; base-uri 'self'`.
Rationale: `style-src 'unsafe-inline'` is the token-theming law (SPA writes CSS
custom properties via `el.style.setProperty()`); `img-src` carries `data:` (one
inline SVG texture) and `blob:` (object-URL posters) but **no TMDB CDN** — the hub
relay-proxies art same-origin, so the server's `image.tmdb.org` hosts are
deliberately absent; `media-src`/`worker-src blob:` are required by hls.js (MSE
object URL + blob-sourced transmux worker, both present in the `hls-*` chunk).
**connect-src** = `'self' ws: wss:`: the SPA dials WebSockets on non-default ports
verified in the bundle — `:8804` hub syncplay relay and `:8097` backing-server
direct — always on the page host but CSP cannot express "any port on the current
host", and hardcoding the client's port constants would couple two independently-
versioned artifacts and break cross-origin `hubBaseUrl` relay setups. The
exfiltration-via-WS threat that exact connect-src sources would defend is already
foreclosed by the `script-src` nonce (no foreign script executes), so the socket
schemes are wildcarded and documented. `frame-ancestors 'none'` is carried inside
the explicit header because stamping a CSP now bypasses the `Response` baseline
(hub F3 posture, stricter than the server's `'self'`); X-Frame-Options DENY is a
separate header and still applies. 503 "not built" pages keep the minimal baseline
(no `__PHLIX__`, no full CSP) — server parity. `Application.php` was NOT touched:
the header rides inside `shell()`. (2) R12-05: `Response::html()` set no
Cache-Control, so browsers cached the dynamic shell heuristically and pinned stale
hashed asset references after a deploy. Now seeds `Cache-Control: no-cache` **only
when absent** — a caller that set one before keeps it, and one set after overwrites
(OAuth `secure()` still wins with `no-store`). (3) R12-02 (hub half): the
`__PHLIX__` payload gains `wsUrl` and `wsPath` derived from `HUB_WS_URL` /
`HUB_WS_PATH` (grammar-validated; both `null` by default = the client's legacy
same-origin derivation, so no behavior change until the ui consumer lands in its
sibling lane). Accepted `wsUrl`: `ws(s)://host[:port]` with no path/query/userinfo;
accepted `wsPath`: a single absolute path segment set. Fail-soft (invalid ⇒ null),
mirroring the `HUB_COOKIE_INSECURE` precedent — the bootstrap hint must never break
the shell. JSON_HEX_TAG/AMP + JSON_UNESCAPED_SLASHES preserved. **ui-lane contract:**
consume `window.__PHLIX__.wsUrl` (`?string`, explicit `ws(s)://origin[:port]`) and
`window.__PHLIX__.wsPath` (`?string`, e.g. `/syncplay`); both `null` ⇒ derive
same-origin as today. Tests:
`tests/Unit/Http/Controllers/SharedUiControllerCspTest.php` (34) pins the exact
directive set + the `image.tmdb.org`/`unsafe-eval`/`script-src 'unsafe-inline'`
absences, inline-tag↔header nonce equality and per-request rotation, one CSP on the
wire with X-Frame-Options intact, `no-cache` default with both explicit-override
arms, 503 minimalism, and the `__PHLIX__` payload shape + `HUB_WS_URL`/`HUB_WS_PATH`
grammar (accept/reject datasets).

### Fixed — R14-15 + R14-17 + R3-02 LOW-MED/MED/LOW: relay/federation/channel ports become real config keys; the federation-boot swallow is logged; start.php stops promising a deleted shim — 2026-10-14

(1) R14-15: `Application::boot()` read `relay_port` / `client_relay_port` /
`syncplay_port` / `channel_port` through `?? <literal>` fallbacks — and
`config/server.php` set NONE of them, so every "override" path was theater and
the hub always bound the hardcoded ports; the federation worker went further and
was constructed with the bare `FederationWorker::DEFAULT_PORT` const (the review
asked to *add* that const — it already existed at :62, disk-verified). Config
now ships all five keys through the file's existing `$envInt` seam —
`HUB_RELAY_PORT` 8802, `HUB_CLIENT_RELAY_PORT` 8803, `HUB_SYNCPLAY_PORT` 8804,
`HUB_FEDERATION_PORT` 8805, `HUB_CHANNEL_PORT` 2206 — defaults byte-identical to
the consumer fallbacks, and the `HubServicesProvider` federation site parses
`federation_port` with the same idiom before constructing the worker. An
env-less boot binds exactly what it bound before. (2) R14-17: the
`catch (\Throwable) {}` around federation construction in `HubServicesProvider::boot()`
kept its skip but now `error_log`s the throwable — an operator expecting :8805
and getting silence previously had zero evidence of why. (3) R3-02: `start.php`'s
header claimed `public/index.php` "is kept as a thin shim" — the file has not
existed since the S300 serving-model rewrite (docker-entrypoint.sh records the
same correction); the header now states start.php is the ONLY entry point. Tests:
`tests/Unit/Config/ServerPortsConfigTest.php` pins defaults==consumer literals,
per-key env override, the curated `coroutine` block shipping with `hook_flags`
deliberately unset, the Application/provider read-the-key wiring, the logged-not-
swallowed catch shape, and the entry-truth docblock. `scripts/docker-boot-smoke.sh`'s
runtime bind probe intentionally stays at 8802-8804: the federation worker's boot is
conditional (needs key material), so asserting its socket would couple the CI boot
gate to federation setup — recorded as a deliberate non-change, same as in R14-19.

### Fixed — R14-13 + R14-19 MED/LOW: `opcache.enable_cli` activates the inert opcache block for the CLI daemon; dead `docker/nginx.conf` + `docker/supervisord.conf` deleted; `EXPOSE` gains the federation port — 2026-10-14

Three docker-surface defects, one commit. (1) R14-13: `docker/php.ini` set
`opcache.enable = 1` and nothing else CLI-side — but opcache stays OFF for a CLI
process unless `opcache.enable_cli` is also set, and this daemon IS the CLI SAPI
(`php start.php start`, resident for weeks). The whole `[opcache]` block was
decorative; `enable_cli = 1` is now shipped with the rationale comment
(same defect class phlix-server documents in its own ini). `validate_timestamps = 0`
stays: unlike the server, the hub has no runtime PHP writer, so the immutability
premise holds here. (2) R14-19: `docker/nginx.conf` (a `fastcgi_pass :9000` vhost)
and `docker/supervisord.conf` (programs for php-fpm/nginx binaries the
`php:8.3-cli-alpine` base does not ship, plus a `command=` naming the nonexistent
`public/index.php`) survived the S300 serving-model rewrite as on-disk fossils —
the Dockerfile never COPYed them (the contract test pins that absence, and that
assertion is string-based, so deleting the files keeps it green) but AGENTS.md and
CLAUDE.md still described the local stack as running through them. Both deleted;
both docs corrected to the truth (the boot path is `scripts/docker-boot-smoke.sh`;
no compose file has ever existed in-repo). (3) R14-15's image-side half: `EXPOSE`
named 8800/8802/8803/8804 while the daemon has bound the federation port 8805 since
the link shipped — added, and `DockerImageContractTest::RELAY_PORTS` extended to
enumerate it so the pin can actually catch drift on it. The smoke script's runtime
bind-check deliberately still probes only 8802–8804: the federation worker's boot is
conditional (its construction is guarded), so asserting its socket in the boot gate
would couple the gate to federation key material — recorded as a follow-up instead.

### Fixed — R14-08 MED: JWT-secret boot pre-flight — a documented placeholder, empty, or short `HUB_JWT_SECRET` now halts `start.php` before the container builds — 2026-10-14

The review claimed "hub boots with missing/placeholder `HUB_JWT_SECRET` (per-worker
randoms → intermittent auth fails)". Disk-verification split that in two: the
**missing** half was already refused in production (`resolveSecret` throws
`MissingJwtSecretException` at container build — start.php runs it pre-fork), but
the **placeholder** half was a live hole — the gate was a bare `strlen ≥ 32`, and
README.md's own env example ships `HUB_JWT_SECRET=CHANGE-ME-run-openssl-rand-hex-32`
at 33 bytes, so a copy-paste setup booted and minted every HS256 token under a
publicly-guessable key. Port of the phlix-server `AuthServicesProvider` secret
doctrine: a pure `secretViolation(value, devMode)` three-tier policy (empty → fatal
everywhere; a documented placeholder → fatal everywhere — dev boxes have the explicit
random fallback instead; shorter than `MIN_SECRET_BYTES=32` → fatal outside
development), a `PLACEHOLDER_JWT_SECRETS` denylist seeded with the README literal
(plus the server's `default-secret-change-me` sentinel and common variants;
case/space-insensitive), and `assertSecretConfigured()` called from `start.php` as
step 3c — before `ContainerFactory::create` and before `Worker::runAll()` forks
anything — writing the message to STDERR and `exit(1)` on a violation. The placeholder
fold is also enforced inside `resolveSecret` itself, so every container-build path
(HTTP workers, the maintenance fork, `bin/phlix`) hits the same wall, not just the
`start.php` pre-flight. An **unset** secret deliberately passes the pre-flight: that
verdict stays with `resolveSecret` (prod throws, dev/local randoms with a warning),
and `docker-entrypoint.sh`'s persist-or-generate path always exports a real key — so
containers and the `HUB_JWT_ALLOW_DEV_SECRET`/`APP_ENV=dev` quick-starts are
unchanged. Tests: `JwtSecretBootGuardTest` — the README literal's 33-byte length
proving the old gate let it through, the full tier matrix (incl. case/space
folding), `resolveSecret` placeholder refusal from both env and config via reflection,
the PHPUnit early-return inertness pin, and a start.php static pin that
`assertSecretConfigured()` precedes `ContainerFactory::create` and exits non-zero to
STDERR. `AuthServicesProviderTest` + `MissingJwtSecretExceptionTest` unchanged and
green (33 tests total). PHPStan level 9 clean with and without ext-swoole; phpcs
PSR-12 clean on the three changed files.

### Fixed — R14-01/R16-01 HIGH: coroutine hook mask narrowed from `SWOOLE_HOOK_ALL` to the curated allowlist, delivered and behaviorally verified in EVERY worker's `onWorkerStart` — port of the phlix-server `S433` `Runtime\{SwooleRuntime,HookDelivery,HookDeliveryException}` trio — 2026-10-14

`start.php` used to call `\Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_ALL)` in the
master, and the vendored `Workerman\Events\Swoole` adapter constructor re-asserts
`Coroutine::set(['hook_flags' => SWOOLE_HOOK_ALL])` per worker at event-loop build
time — so the full-danger mask (FILE, PROC, CURL, NATIVE_CURL, STDIO, PDO…) was
live in every child regardless of what the master set. The server repo proved the
fix after a production kernel bug (`io_uring` fork-corruption on the estate's
PHP 8.5 + Swoole + Linux 7.x stack, `swoole_runtime.so` SIGSEGV class): a curated
allowlist (TCP/UDP/UNIX/UDG/SSL/TLS/STREAM_FUNCTION/SLEEP/SOCKETS = `0x2a`) plus a
delivery the code *observes* instead of trusts — `Coroutine::getOptions()` is
forbidden on this Swoole (it false-negatives after the adapter's pre-constructor
`install_all`), so `HookDelivery` proves the mask by running a blocking curl in one
coroutine while a sibling ticks: if the ticks keep flowing while curl is inside a
syscall window, the curl hook is NOT delivered and a `HookDeliveryException`
escapes — crash-looping the worker, the designed fail mode (an idle masked worker
is worse than a visible restart storm). Hub-side: the trio lands under
`Phlix\Hub\Runtime\` (same math, hub docblocks), `CoroutineHooks` adds the hub
composition seam — `apply(config)` (extension-guarded resolve → enforce →
verify → `Worker::log` ACK) and `wrap(Worker, config)` (prepends `apply` to an
already-assigned `onWorkerStart` property without touching the classes that own
it). Wiring: master block in `start.php` now gates the pre-fork set behind
`SwooleRuntime::coroutineEnabled` + `resolveHookFlags` (config `coroutine.enabled`
/ `coroutine.hook_flags` escape hatch honored; the child re-set is still
overridden by the per-worker enforcement); `CoroutineHooks::apply` is the FIRST
statement of the HTTP and maintenance `onWorkerStart` closures in `Application.php`;
relay `:8802`, client-relay `:8803` and syncplay `:8804` workers are `wrap`ped at
their construction sites in `Application.php`, and federation `:8805` at its
`HubServicesProvider` site — six workers, zero edits to the four worker classes
(foreign lanes own those files). Tests: ported `SwooleRuntimeTest` (mask matrix,
ALL-exclusion equality, `runtimeHookMask`/`curlHookFlags` semantics) and
`CuratedHookDeliveryProbeTest` (real `\Swoole\Coroutine\run` harness — curated
mask passes the blocking-curl probe, `SWOOLE_HOOK_ALL`-style install is what the
probe exists to catch, contamination guard zeroes hooks after the class) plus new
`CoroutineHooksTest` (seam-driven: mask resolution, ACK line, throw propagation,
wrap ordering incl. double-wrap and class-callback originals) and
`HookEnforcementGuardTest` (static: no `SWOOLE_HOOK_ALL` string survives in
`start.php`, no `Coroutine::set`/`getOptions` anywhere in the delivery path,
per-site census 2 apply + 3 + 1 wraps, first-statement ordering pins, survival
token). Venue note: the host's Swoole 6.2.1 is a DEBUG build emitting unconditional
`TRACE` lines to stdout — the probe tests run green under it; CI's PECL build is
silent. Gates: Runtime suite 53 tests / 202 assertions OK (1 designed skip: the
no-extension variant on this swoole host); `--filter Federation|Relay|Application`
925 tests / 11879 assertions OK; PHPStan level 9 clean both with and without
ext-swoole loaded (CI installs none); S299 corpus 556 files 0 errors / 0 warnings;
`composer validate --strict` OK.

### Changed — docs currency: every server `File.php:NNNN` cite in `ServerProxyController` (deny + allow blocks) and its test re-measured against phlix-server `c9b69f3b` — comment-only, zero behavior — 2026-10-07

The S107 deny-block cites recorded the `69497171` era and drifted with the
server's route-table growth: the collections pair (re-measured at
`ab6d89a5`) and the `WebPortalRouter.php:467` music/scan cite (re-measured
at `c42e166a`) held, the rest had not. Re-check also found two denies that
contradicted the block's collective `69497171` era claim: the `:1653-1654`
scan-status/history pair (that era had them at 1706/1707) and `:1787`
regenerate-assets (that line was a collections route there — the endpoint
itself post-dates `69497171`). The S63 cast/DLNA cites carried no era stamp
at all; they were stale-unmeasured legacy. All
coordinates now carry `c9b69f3b` truth: libraries family 2092-2138, the
collections pair stays 2207/2208, media 762/763, subtitles/download 836,
Chromecast transport 3909-3912 (session-start 3906), DLNA transport
3849-3855 (playTo start 3846), avatar twins 395/396 (users surface
355-396). Test-side: the `s107DeniedActionPaths()` manifest was already
current (its `c42e166a` stamp re-verified line-for-line, untouched);
`resolveRelayIdentity()`'s cite was corrected to the file that defines the
method (`src/Hub/RelayConsumer.php:2081`, was the resolver-class line).
Docblock-only proof: `phpunit --filter ServerProxyControllerTest` byte-
identical both sides (OK — 1194 tests, 5115 assertions); S299 corpus 548
files, 0 errors / 0 warnings. Closes the estate-ledger residual "hub
ServerProxyController stale Application.php coords" (deferred 2026-10-02).

### Changed — dependency + settings-meta lane: `detain/phlix-shared` re-vendored to `^0.52.0` and the `SUPPLEMENTAL_META` bridge RETIRED — the fourteen W5 Phase-6 keys are now upstream in `hub-settings.schema.json`; `loadSchemaMeta()` passes numeric bounds through verbatim — 2026-10-07

The W5 wave (98a10ca) carried the Phase-6 settings metadata in a hub-local
`HubSettingsController::SUPPLEMENTAL_META` const merged UNDER the vendored
schema output, under an explicit yield contract: "if upstream ever ships a
property for one of these keys, the local entry becomes dead weight to
delete." `detain/phlix-shared` v0.52.0 ships all fourteen — helpText copied
verbatim, types/bounds/defaults/enums mirrored — so this commit deletes the
bridge and its merge loop: `schemaMeta()` is now a pure projection of
`loadSchemaMeta()` (static cache retained; the schema is immutable vendored
config). `composer.json` constraint `^0.50.0`→`^0.52.0` (0.51 touched only
`server-settings.schema.json`, which this repo never reads; the lock node
moved `v0.50.0`→`v0.52.0` directly — the vendored
`hub-settings.schema.json` is byte-identical to the tag
`git show v0.52.0:schemas/hub-settings.schema.json`, cmp-proven, md5
`5e8080f01fe9aa2e0a4ccaf1b174407d`); the lock diff is surgical — only the
phlix-shared node + `content-hash`, zero unrelated composer churn.

**Extraction law flip (the one real code change beyond deletion):**
`loadSchemaMeta()` previously `(float)`-cast every numeric bound. With the
bridge gone, a single extraction path must serve BOTH the four original
keys — whose meta pins in `HubSettingsControllerTest` are float
(`assertSame(60.0, …)`, inherited from the cast era) — AND the fourteen W5
keys, whose cap pins in `HubSettingsBoundsAndMetaTest` are int
(`assertSame(0, …)`). The schema now writes each bound in the literal type
its pin expects (`60.0` vs `0`), and the extractor passes `is_int ||
is_float` values through VERBATIM instead of coercing. The wire is
unaffected either way: `Response->json()` encodes without
`JSON_PRESERVE_ZERO_FRACTION`, so float `60.0` renders as `60` — the
settings API's per-key meta payload stays byte-identical for every key that
existed pre-pin. One deliberate additive wire delta: `helpLinks` for the
fourteen keys went `[]` → one curated link each (shared's own plan §3.5
law requires ≥1 link per schema property); no hub test or SPA file reads
`helpLinks`.

Test rotation (bridge-era wording only; every wire/bounds/restart pin held
green UNMODIFIED): `testUpstreamSchemaWinsWhereBothDefineAKey` was
tautological without the bridge — replaced by
`testMetaIsSourcedSolelyFromTheVendoredSchema` (served meta key set ==
schema property set, same order — the strongest form of "schema is the sole
source") plus `testSupplementalMetaBridgeIsDeleted` (reflection pin: the
const must never return). Unit suite 4752→4753 (+2 new, −1 rotated),
assertions 42276 unchanged; Federation|HubSettings filter 440/1835 OK;
phpstan level 9 clean; S299 phpcs corpus 548 files 0E/0W; psalm (docker
8.4 venue) clean on touched files — the only reported lines are the
pre-existing `PhlixMySQLConnection.php:180` ext-stub noise in a file this
commit does not touch (0 diff vs base); CI is authoritative there.
`public/assets/app` untouched — helpText is served dynamically, zero SPA
churn by design.

### Fixed — test venue: the real-TLS federation E2E dialed `localhost`, which CI resolves `::1`-first against its IPv4-only child listener — the dial died at ECONNREFUSED before any TLS byte (the TLS test has been red on every CI run since it landed) — 2026-10-06

Three consecutive master CI runs (519c0c0 → run 37480895351, 372b407 → run
37486319241, and this lane's 422bfb6 → run 37541775899) failed the single
test `FederationMasterTlsDialTest::testHttpsMasterOverRealTlsCompletesCeremonyAndSwapsDataFrames`
("the full https→TLS ceremony never completed") while the identical suite
was green on the dev host. Reproduced deterministically in a clean
php:8.4-cli container — whose `/etc/hosts`, like GitHub runners, maps
`localhost` to BOTH `127.0.0.1` and `::1`: Workerman's `AsyncTcpConnection`
issues a single non-blocking `connect()` to the FIRST getaddrinfo answer
(`::1`), while the child TLS listener binds the IPv4 wildcard `0.0.0.0`, so
the SYN is refused in ~0.5 ms — leaf.log shows
`connect localhost:PORT fail` + the 5 s/10 s backoff ticks — and the 20 s
watchdog fires. The dev host maps `localhost` to `127.0.0.1` only, which is
why the introducing lane saw green.

Fix is test-side only, production law untouched: `masterPeerRow()` now dials
the literal `https://127.0.0.1:<port>` — the throwaway cert's SAN already
carries `IP:127.0.0.1`, so the positive leg still proves the strict seam end
to end (cafile pinning + `verify_peer` + `verify_peer_name` against the
certificate), and the negative leg now reaches the handshake for real
(previously in CI it also "passed" but vacuously — refused at TCP, never at
TLS). The docblocks in the test and in `FederationTlsMaterial` record the
venue law (async dial needs an address-family-honest host; sync clients like
the Alexa probe server's fetcher are unaffected because they try every
resolved address, which is why those long-standing tests never went red).
Verified: container (the reproducing venue) red→green on the exact test,
mutation `127.9.9.9` reddens it again, and the full Federation filter (276
tests) is green inside the container; host suite unchanged green.

### Fixed — federation: the two scheme-table legs the 519c0c0 cut left short — explicit `ws://` masters stay PLAINTEXT, and a TLS dial in a process without php-openssl now fails LOUD at dial time — 2026-10-06

A re-read of the ratified https-master spec against the shipped
`buildMasterDialPlan()` found the mapping narrower than the design on its
plaintext side and blinder than the design on its runtime-failure side:

- **`ws://` → TLS (wrong leg).** The landed table put only `http` on the
  plaintext side, so an operator deliberately configuring a plaintext
  `ws://master:8805` acquired the ssl transport + a strict context and
  failed the handshake against a plaintext listener. The ratified scheme
  table names `ws` alongside `http` as plaintext — matching the phlix-server
  `RelayConsumer::resolveHubTransport()` precedent ("a `ws://` URL yields no
  SSL context and no ssl transport (plain tcp)"). `buildMasterDialPlan()`
  now returns the plain plan for the whole `http`/`ws` pair; every other
  scheme (https, bare host, foreign, operator-written `wss://`) keeps the
  secure-by-default TLS leg exactly as shipped. Pinned by
  `testExplicitWsSchemeStaysOnThePlaintextLeg` (explicit-port +
  default-port rows) and a new `ws://` row in the real-construction matrix;
  the renamed `testNonPlaintextSchemesMapToTlsLegNeverToWssUri` states the
  fallback law for the complement.
- **Missing php-openssl was an opaque error.** The spec required a fail-loud
  check AT DIAL TIME naming the extension; S258 asserts openssl only in CI,
  not on production hosts, and without the check a TLS dial died in
  `connect()` with a `Worker::getEventLoop`/stream-socket shape that says
  nothing about the actual cause (measured — it is literally what the new
  red-first test's failure output showed pre-fix). `establishConnection()`
  now refuses a TLS plan when the extension is absent: one RELAY error line
  naming `openssl`, an early return (deliberately NOT a throw), and a
  backoff re-arm so the chain survives exactly like every other dial
  failure — enable the extension, restart, the link dials again with no
  explicit trigger. Plaintext dials never consult the extension (scoped
  guard, pinned). The check runs through a
  `tlsExtensionProbe` constructor seam mirroring the `enabledResolver`
  shape — null everywhere in production reads the real
  `extension_loaded('openssl')`.

Tests: `testTlsDialWithoutOpensslRefusesLoudlyAndKeepsChainAlive` (no throw,
no construction, named log line, sole re-arm timer),
`testTlsDialWithOpensslPresentReachesConstruction` (positive control — the
guard is invisible when the probe says present; real construction +
`transport === 'ssl'` read back off the connection),
`testPlaintextDialProceedsWithoutOpenssl` (scope law),
`testDefaultProbeUsesRealOpensslAvailability` (null-wiring law, premise
asserted against the S258 image), and `testCreatePeerAcceptsWssMasterUrl`
(boundary law: PUT/POST validation accepts `wss://` peer URLs —
`FILTER_VALIDATE_URL` always did; now pinned so no future scheme enum can
re-lock the door the dial fix opens). Mutation ledger — each planted and
killed: guard block removed (opaque-error red), guard throws instead of
returning (error), TLS-scope dropped (plaintext leg red), probe wiring
ignored (refusal-leg red), re-arm removed (timer-count red), ws exemption
removed (both ws rows red).

Prose: `docs/websockets.md` `:8805` section gains the dial-side scheme truth
(accepted URL shapes, the transport=ssl idiom, strict-verification law,
`PHLIX_FEDERATION_CA_BUNDLE`, the openssl-at-dial requirement);
`buildMasterDialPlan()`/`establishConnection()` docblocks mirror the pair.
No new wire error codes (registry stays owner-sealed), no new files (census
untouched), helpText/openapi carried no contrary claim.

### Fixed — federation: `https` masters now CONNECT — ws://-URI + `transport=ssl` is the WSS client idiom; and the real-TLS E2E found the leaf was misrouting every HELLO_ACK — 2026-10-06

The owner finding stood since the e225443 era: a peer configured with an
`https://` URL could never link — `buildMasterWsUrl()` mapped the scheme to
`wss://`, and the vendored workerman v5.2.2 has no `Protocols\Wss`, so the
AsyncTcpConnection CONSTRUCTOR threw on every dial (loud and self-retrying
since the child-boot fix, but never connecting). Per the ratified design this
ships the documented workerman idiom instead of any protocol shim: **keep the
`ws://` scheme and set `$con->transport = 'ssl'` before `connect()`** — TLS
via php-openssl, no new dependency.

- `buildMasterWsUrl()` → `buildMasterDialPlan(): array{uri, transport,
  socket_context}`. `http` → byte-preserved plain-ws plan; `https` (and the
  bare-host / foreign-scheme fallbacks that always intended TLS) →
  `ws://host[:port]` + `transport='ssl'` + an EXPLICIT strict context:
  `verify_peer`, `verify_peer_name`, `SNI_enabled` and `peer_name` all set by
  hand — `peer_name` is load-bearing because the URI scheme says `ws://`
  while the certificate is for the real host, and workerman only auto-sets
  it on its proxy paths (verified in the vendor source). Strict verification
  is law here: there is no `verify_peer=false` and no self-signed tolerance
  anywhere in the client path — unlike the server repo's documented
  relay-mirror escape.
- Trust-anchor seam: `PHLIX_FEDERATION_CA_BUNDLE` pins a CA bundle into the
  context `cafile` (needed because `openssl.cafile` is not runtime-settable
  and private-CA deployments exist). It selects an anchor, never weakens
  verification, and REFUSES the dial loudly if the path is unreadable rather
  than silently falling back to the system store. Default unset = system
  trust store.
- Single construction site: every master dial (child boot
  `bootstrapFromWorker`, role-PUT and toggleRelay explicit triggers, the
  reconnect ticks) funnels through `connectToMaster()` →
  `establishConnection($dialPlan, …)`; a recursive scan pins exactly one
  `new AsyncTcpConnection` in src fed by the plan, and a tokenized law pins
  that no quoted `wss://` literal and no verification-weakening flag pair
  can re-enter the client path (the legitimate SERVER-side TLS listener
  context in `RelayWorker` is exempted by name).
- **Production bug the real-TLS E2E immediately caught:**
  `isTextFrame()` decoded with `assoc=false` and accepted only
  array-or-scalar — so every JSON *object* (a `stdClass`) counted as
  BINARY. The leaf fed every genuine `hub_hello_ack` to the relay-frame
  decoder, logged "undecodable frame", and closed — on ANY scheme, ws
  included. Reflection-driven tests called `handleTextFrame`/`handleHelloAck`
  directly and never crossed the dispatcher, so this was invisible until a
  real socket existed in the room. Fixed (assoc decode + `is_array`) and
  pinned by a classification provider; the same E2E now proves the full
  ceremony over TLS.
- Tests: plan-shape pins in `FederationPeerManagerTest` (explicit-port,
  :443-default, plain-http byte-preservation, fallback schemes, CA-bundle
  select + fail-loud); `FederationMasterDialConstructionTest` (vendor wss
  throw reproduced, 7-URL real-construction matrix, vendor's ssl→443/80
  port defaults, single-site + tokenized literal law); and
  `FederationMasterTlsDialTest` — a process-level REAL-TLS loopback: a
  genuine workerman `websocket://` listener with `transport='ssl'` and a
  throwaway-CA cert (in-process openssl, no CLI dependency) in a child
  process, the REAL `FederationPeerManager` dialing `https://localhost`,
  strict `verify_peer` against the pinned CA, the genuine Ed25519 H-4
  ceremony, and DATA frames both ways with M-5 offer rebasing observed on
  both ends — plus the negative leg: trusting an unrelated CA must die at
  the handshake before a single application byte flows, with the backoff
  chain re-armed behind the wreckage.
- The boot-bootstrap tests' throw fabrication moved from the retired
  `wss://`-constructor shape to a settings-repository throw (the catch's
  standing raison d'être in the transport=ssl era); e225443-era prose that
  said https masters cannot connect is flipped to shipped truth in
  `FederationPeerManager`, `FederationWorker`, `HubServicesProvider` and
  these tests.
- phlix-server audit (lane item 5): **no same-class defect.**
  `RelayConsumer::resolveHubTransport()` already implements this exact idiom
  (strips `wss://`→`ws://`, sets `transport='ssl'`, pins
  `Protocols\Ws`, strict by default via `relayTlsVerify`). No server commit.

### Fixed — behavior (follow-up to the entry below, same day): the BOOT half of that self-heal claim was a phantom in the master process — the leaf chain is now armed/dialed in the federation worker's CHILD, which is where the claim above becomes true — 2026-10-05

Adversarial review of the entry below asked whether "a hub that BOOTED with
federation off self-heals too" actually holds end-to-end. A dedicated STEP-0
repro (real `FederationPeerManager`, simulated master context, `pcntl_fork`)
says it did NOT, and the same repro shows the enabled-boot path was
similarly degraded PRE-EXISTING — both boot dials ran in the MASTER
(`HubServicesProvider::boot()` is a documented pre-fork method; its own
comments acknowledge the master has no event loop and route the maintenance
timers away for exactly this reason):

- `Worker::$globalEvent` is children-only and `Worker::getEventLoop()` is
  typed non-nullable, so a master-context `AsyncTcpConnection::connect()`
  dies with `TypeError: … must be of type EventInterface, null returned`
  (measured, `ws`-scheme peer). `establishConnection()`'s catch turns that
  into a `scheduleReconnect()` — in the MASTER, where `Timer::add` succeeds
  via Workerman's pcntl task table. The chain then wakes in the master every
  ≤60 s and can NEVER connect there; worse, the fork copies
  `reconnectScheduled = true` (naming a master-table id) into every child,
  and children's `Timer::init($globalEvent)` makes
  `Timer::signalHandle()` short-circuit — the inherited table never ticks and
  the dedup guard refuses every child-side re-arm. POISONED LATCH: children
  hold no chain and cannot build one.
- For an `https`-scheme peer the repro found a strictly worse shape: the
  vendored workerman v5.2.2 ships `Protocols\Ws` but NO `Protocols\Wss`, so
  even the AsyncTcpConnection CONSTRUCTOR throws `RuntimeException("class
  \Protocols\Wss not exist")` — at a line OUTSIDE establishConnection's own
  catch — escaping `connectToMaster()` into `boot()`'s `catch (Throwable)`
  and vanishing SILENTLY: no chain, no error log, nothing retried. (The
  missing wss protocol class is itself a separate pre-existing vendor gap —
  every production wss dial throws it in ANY context — reported to the
  owner, out of this lane's remit; what this lane fixes is that the boot
  path now catches it LOUDLY and arms the backoff instead of swallowing it.)
- The in-worker park law the entry below shipped (tick parks at the cap,
  re-enable re-dials within one capped tick) is UNCHANGED and was always
  true for chains that live in a child — the phantom was only the BOOT-time
  arm landing in the wrong process.

Fix, forward-only:

- `FederationPeerManager::bootstrapFromWorker()` (new public child-boot
  entry) runs as the FIRST act of `FederationWorker::onWorkerStart()`, in
  its own log-and-continue guard ahead of the push-dispatcher join (an
  unresolvable dispatcher must never strand the link bootstrap):
  latch-reset law first (`reconnectScheduled = false`,
  `reconnectTimerId = null` — inherited ids name MASTER task-table slots and
  are forgotton, NEVER `Timer::del()`'d against the child loop, where the
  numeric id can collide with a live child timer — pinned); then M-7 across
  fork (a deliberate `disconnectFromMaster()` still suppresses everything,
  checked BEFORE the settings gate); then disabled → arm the park chain IN
  THIS LOOP, enabled → `connectToMaster()` now. A dial that throws before
  the socket exists (the wss shape) logs at ERROR and hands the chain to the
  backoff instead of ending silent.
- `HubServicesProvider::boot()` no longer resolves the peer manager or dials
  in the master at all — the pre-fork block is replaced by an inline note
  explaining why the move exists. With nothing dialing pre-fork, no chain
  can poison the fork, and the latch-reset stays as the defensive law.
- Single-dialer invariant: the federation worker is count=1 by its own
  documented law, so exactly one child boots exactly one link; the pin
  asserts the constructor default and refuses a silent rotation.
- `scheduleReconnect()`'s enabled proceed step now wraps the callback's
  `connectToMaster()` in a throw-catch that re-arms (a throwing dial must not
  end the chain or crash-loop the worker on event-loop drivers); enabled-path
  statement ORDER inside the callback is untouched.
- Prose precision folded with the fix: the "zero repository reads" claim on
  the parked tick was only ever true of the FEDERATION repositories — each
  wake performs the live `federation.enabled` settings-store read (one
  `hub_settings` SELECT per cap, the resolver's live-read law). Corrected at
  the `scheduleReconnect()` docblock, the class header item 6, the
  `RECONNECT_DELAY_CAP_SECONDS` const docblock, and the
  `FederationDisabledTransportTest` gate-site docblock (the boot-half
  causality comment), plus this note. The entry BELOW stays verbatim: its
  end-state claim is what this fix makes true; history is not rewritten.
- No admin-visible copy needed touching: the settings `helpText` and the
  rebuilt SPA bundle already promise exactly what this fix delivers ("no
  restart or explicit trigger needed" for a booted-off hub), so the bundle
  stays as-is (no `web-ui` rebuild; S253 untouched).
- Tests: `FederationWorkerBootBootstrapTest` NEW, 10 tests — disabled boot
  arms exactly one child park chain (tick parks at the cap, transport and
  peer repo never touched, one park announcement); enabled boot dials once;
  the poisoned-latch reset law (mutation-proven: removing the two reset
  lines arms ZERO timers); failed enabled dial keeps climbing the ladder in
  the child; forked M-7 honored before even consulting the gate; the wss
  constructor-throw shape logs loudly and arms; its tick-side twin — an
  enabled proceed tick whose dial throws re-arms through the callback's own
  catch instead of escaping the timer
  (`testEnabledTickWithThrowingDialReArmsInsteadOfDying` — the
  M4 mutation-killed case for the throw-catch above); inherited timer id
  survives as a live unrelated child timer (the del-the-inherited-id mutant
  dies); count=1 single-dialer pin; fail-soft on null/throwing containers.
  The pre-existing `FederationPushChannelRoundTripTest` worker-boot pins (broker
  absent, dispatcher unresolvable) pass UNMODIFIED against the new first
  act.
- Full Unit suite green (exact figures in the close report); filter
  `Federation|HubSettings` green; phpstan L9, psalm (touched files), phpcs
  S299 corpus and `composer validate --strict` green.

### Added — behavior (BEHAVIOR lane): periodic reconnect re-arm — re-enabling federation now ACTUALLY self-heals dropped links without a restart, lifting the limitation documented by the `5a048a6` truth pass — 2026-10-05

`FederationPeerManager::scheduleReconnect()` used to arm a ONE-SHOT timer
whose callback was the gated dial: a tick firing while
`hub.federation.enabled` was off returned at `connectToMaster()`'s gate
before `establishConnection()`, so no onClose/onError re-armed anything and
the chain died after exactly one refused tick (owner feature-call recorded
at the foot of the `5a048a6` entry). Now the tick callback tests the gate
itself: while it is closed the chain PARKS at `RECONNECT_DELAY_CAP_SECONDS`
(new const, value 60 — the ladder's pre-existing inline cap literal,
extracted and reused) — one wake per cap, zero TCP attempts, zero
repository reads — and the next tick after re-enable dials for real within
that cap window. Additionally, an explicit `connectToMaster()` refused
while disabled arms the same parked probe (guarded: never while a socket is
live, never across a deliberate `disconnectFromMaster()`), so a hub that
BOOTED with federation off self-heals too.

- **Single-in-flight-timer invariant preserved** at every new arming site
  through the existing `reconnectScheduled` dedup (plus live-socket /
  M-7 intentional / already-armed guards at the gate site);
  `scheduleReconnect()` now also rolls the latch back if `Timer::add`
  throws outside a Workerman runtime, so a swallowed arm can never strand
  the chain.
- **Log cadence:** the park is announced once per off-window on the RELAY
  channel (throttled by `reconnectHoldAnnounced`, reset on enabled proceed
  and on deliberate disconnect). No audit entries added — the outbound
  gated dial never audited anything (the `FEDERATION_DISABLED` audit is
  the frame handler's inbound law, untouched), and the enabled path's
  audit trail is byte-preserved.
- **Enabled path byte-preserved:** callback statement order (clear flags →
  ladder increment → M-7 check → dial) is untouched; the disabled test sits
  strictly between the M-7 guard and the dial. The 5→10→20→40→60→60 ladder
  and "chain re-arms only via connection events while enabled" are pinned
  by a new test; every pre-existing Federation test passed UNMODIFIED.
- **Tests:** `FederationDisabledTransportTest` header flipped from the
  chain-dies truth to chain-parks (the suite's dying-behavior pins updated —
  the repository-silence pin holds and now also asserts the armed park);
  +8 tests / +50 assertions: park-at-cap on a disabled tick (the exact
  thing that died before), held tick proceeds past the gate on re-enable,
  5-tick park never touches transport and announces exactly once (log-file
  count), enabled ladder matrix, no-double-timer under disabled churn,
  M-7 suppression at every new site including a late-fired enabled tick,
  live-socket untouched, no-runtime latch rollback. Each mutation-killed:
  removing the park branch (3F), the cap pin (3F), the gate arm (2F), the
  dedup guard (1F), the live-socket guard (1F), the announce throttle (1F),
  the intentional-before-park ordering (1F), and the latch rollback (1F).

Prose flipped to the new truth at the six mirror sites of `5a048a6`:
`FederationPeerManager` class header + ctor comment, `HubServicesProvider`
wiring comment, `HubSettingsController::SUPPLEMENTAL_META` helpText, this
entry, and `web-ui` `HubFederationPage.vue` (+rebuilt bundle). Bundle:
clean `npm ci` (npm 11 via `npx --yes npm@11`,
`NPM_CONFIG_USERCONFIG=/dev/null`) + `npm run build`, rebuilt twice
byte-identical (aggregate md5 of the 210-file tree
`ad5298da7dce9719a4f0a7d9e454e345`); churn = the edited sentence lands in
the main `index` chunk (`index-BSZCAfH8.js` → `index-CvDvCQhS.js`), the
other 56 renamed chunks verified byte-identical modulo chunk-hash
references, `index.html` + `.vite/manifest.json` carry the new entry
filename — the same surgical shape as `3c8d3f7`/`8a8780c`. Recovery
doors that remain, now as conveniences rather than requirements: surviving
links still re-admit instantly; hub-config PUT role change / peer relay
toggle still dial immediately.

### Fixed — docs-truth (web-ui): the federation page hint still promised "re-establishes the link automatically (≤60 s reconnect backoff), no restart needed" — the SPA half of the `5a048a6` truth pass — 2026-10-03

Copy-only; zero behavior change. `5a048a6` corrected the PHP-side
prose sites and the admin `helpText` but deliberately left the
committed SPA bundle untouched; `HubFederationPage.vue`'s hint clause
was the one remaining admin-visible claim of the retired
"self-heals on re-enable" law. The page copy now mirrors the ratified
helpText: re-enabling instantly re-admits traffic on links that
survived the off-window; a link that dropped while off stays down
until a process restart or a hub-config save / peer relay toggle
re-dials it (the ≤60 s backoff is one-shot and only retries while
federation is on). The docblock's "self-heal law" phrasing received
the same correction. Settings pages are unaffected by design: they
render the settings-API `helpText` dynamically (verified: the built
Settings chunk holds only a generic property access, no baked copy),
so the ratified wording already flows through at runtime.

Bundle: clean `npm ci` (npm 11, `NPM_CONFIG_USERCONFIG=/dev/null`) +
`npm run build` (vue-tsc + vite), rebuilt twice with byte-identical
md5 manifests (aggregate 8f8341f3650eac14316a4a0c630b37ee, 210 files
before and after). Churn: the edited string lands in the main `index`
chunk (`index-BBwLQUqE.js` → `index-BSZCAfH8.js`); the other 56
renamed chunks verified byte-identical modulo the changed chunk
reference, and the index chunk itself verified byte-identical modulo
the sentence (plus its em-dash-to-full-stop clause split) and hash
references — a surgical diff. `index.html` and `.vite/manifest.json`
carry the new entry filename. `npm test` (web-ui) 31/31; the string
is pinned by no test on either side.

### Fixed — docs-truth: the `federation.enabled` "self-heals on re-enable" claim (shipped in `98a10ca`) is false for links that drop while disabled — 2026-10-03

Prose-only; zero behavior change. Forward correction of the W5
Phase-6 entry below, whose `federation.enabled` bullet claimed "the
≤60 s reconnect backoff keeps re-arming, so re-enabling self-heals
without a restart" — `98a10ca`'s commit message of record says the
same ("dial skip w/ self-healing backoff"). History is not rewritten
here; the correction is this entry.

Disk-verified truth: `FederationPeerManager::connectToMaster()`
returns at the enabled gate BEFORE any state mutation or
`establishConnection()`, and `scheduleReconnect()` arms a ONE-SHOT
`Timer::add(..., persistent: false)` whose callback is exactly that
gated dial. A link that drops while federation is off therefore
consumes one refused tick, fires no onClose/onError, and never
re-arms — the reconnect chain dies after that single tick. Re-enabling
alone does NOT resurrect it. The corrected recovery doors, now stated
at the ctor comment, the wiring comment, the disabled-transport test
header and the admin helpText:

- Frames gate LIVE in both directions (per-frame inbound refusal,
  per-dial outbound refusal); disabling never tears down an
  established socket (inbound binary is dropped, not closed), so a
  link that survives the off-window re-admits traffic the moment the
  flag flips back — no backoff wait.
- A link that dropped while disabled re-dials only via (a) a process
  restart — the boot sequence calls `connectToMaster()` and the gate
  passes once federation is enabled again — or (b) an explicit dial
  trigger: `PUT /api/v1/me/federation/hub-config` with a role field
  (`putHubConfig` is deliberately OUT of the 409 guard; its role
  change runs `disconnectFromMaster()` + `connectToMaster()`) or the
  peer relay toggle (`toggleRelay` calls `connectToMaster()` on
  enable; the endpoint itself is 409-gated while off).
- The ≤60 s exponential-backoff description stays accurate for the
  ENABLED path and was kept as such.

Flagged owner feature-call (NOT implemented — behavior change):
periodically re-arming the reconnect tick while disabled (re-arm
inside the gated path) is what would make the original
"self-heals without a restart" claim true.

### Added — W5 Phase-6 settings program: 14 administrable keys (allow-list 4 → 18), live enforcement at every consumption site, PUT bounds law, hub-local schema-meta bridge + SPA page hints — 2026-10-03

Twelve Phase-6 toggles were audited against the plan corpus
(`plan_settings_findings/audit/phase6_hub.md` F-05); each ships a settings
layer, or closes with evidence. All defaults PRESERVE today's effective
behavior — flipping a key is the only way behavior changes.

- **Schema admission:** `HubSettingsRepository::ALLOWED_KEYS` grows 4 → 18.
  Every new key carries a LIVE consumer cite in the const comment (admission
  rule 1) and resolves a non-null default from the real `config/` dir
  (`HubSettingsAllowListTest` loops the const — 6/6 green). New config files
  `config/hub.php`, `config/federation.php`, `config/requests.php`,
  `config/invite.php` join `config/server.php` sections; `Connection` queries
  added by this program use NAMED `:param` placeholders (hub law).
- **`hub.maintenance_mode` (bool, default false — no prior gate existed):**
  new `src/Hub/MaintenanceGate.php` consulted in `src/Application.php`
  between the static-file fast path and router dispatch; blocks ALL `/api/*`
  with 503 `provider_unavailable` while exempting `/health`,
  `/api/v1/auth/*`, `/api/v1/me/hub-settings`, `/api/v1/admin/settings` and
  `/api/v1/admin/restart` so an operator can always sign in, inspect and
  lift. Live read with a 1-second memo (resident-process hot path bound);
  every outage path fails OPEN to the boot flag — a DB blip never bricks a
  healthy hub. `restart:false`.
- **`federation.enabled` (bool, default true — federation booted
  unconditionally pre-W5, `HubServicesProvider` FederationWorker definition):**
  live gates on BOTH directions: `FederationController` refuses all 11
  mutations with 409 `provider.not_configured` (GETs + hub-config CRUD stay
  open so re-enabling is possible through the same surface),
  `FederationFrameHandler` drops inbound text frames (audited
  `FEDERATION_DISABLED` close reason) and binary DATA/heartbeat frames, and
  `FederationPeerManager::connectToMaster()` early-returns before dialing —
  the ≤60 s reconnect backoff keeps re-arming, so re-enabling self-heals
  without a restart (`restart:false`). The listener socket itself stays
  bound (architecture-fixed pre-fork resource — documented).
- **`requests.auto_approve` (bool, default false — the `'pending'` INSERT
  literal in `RequestManager::createRequest`):** after the row commits, the
  effective flag is read and `approveRequest()` runs best-effort inside a
  try/catch — an approve failure (ARR disabled/unreachable) logs
  `Auto-approve failed; request stays pending` and NEVER fails the create.
  On success the response re-reads the row so it honestly carries
  `approved`.
- **`invite.default_expiry_seconds` (int 0..31 536 000, default 604800 — the
  pre-W5 literal at `InviteLinkController::createInviteLink`):** live at the
  create- invite site; an explicit body `expires_in` still wins, and 0 keeps
  the never-expiring `null` path.
- **`server.max_servers_per_user` / `server.max_users_per_server` (int,
  default 0 = unlimited — no prior count query existed at either site; the
  F9 bounds law ships with them, clamped 0..1 000 / 0..10 000 on every read):**
  the server cap counts `servers.user_id` rows inside the claim transaction
  (FOR UPDATE-serialized; overshoot across concurrent claims disclosed in
  the docblock) and answers 409 `quota.exceeded` via
  `ServerClaimController::mapError`; the collaborator cap sits at the single
  `LibrarySharingHandler::shareLibrary` choke (covers e-mail shares AND
  invite redemption), counts DISTINCT non-revoked non-expired collaborators
  bound with the PHP clock (TZ-skew law) and exempts reactivation of an
  existing collaborator. Both surfaces map to 409 `quota.exceeded`.
- **`server.metrics.enabled` (bool, default true `config/server.php`) and
  `server.metrics.retention_days` (int 1..3650, default 7):** enabled is read
  live-once when the per-worker `MetricsCollector` first resolves —
  boot-consumed per worker, so `restart:true` is honest; retention is a LIVE
  per-prune-tick read injected into `MetricsFlushService` (count=1 relay
  worker tick cadence, never a hot path), `restart:false`.
- **`server.relay.reconnect_drain_grace_seconds` (float 0..300, default 5.0
  `config/server.php:141`):** `TunnelManager` gains a live resolver consulted
  at the single displacement site (`beginDrain`), boot float preserved when
  unwired.
- **`server.rate_limit` (json, `restart:true` — limits are captured when
  each worker's limiter instances first resolve):** one sparse admin-editable
  blob `{cap, <surface>: {max, window}}` deep-merged OVER the
  `config/server.php` rate_limit section inside the `CommonServicesProvider`
  factory closures (per-surface chain override→boot→profile default; only
  positive ints count as overrides).
- **`server.arr.sonarr.{enabled,url}` / `server.arr.radarr.{enabled,url}`
  (defaults env/false + `http://localhost:8989` / `:7878`):** live at every
  approval — `RequestManager` rebuilds the `ArrClientFactory` from the
  effective config (boot `api_key`s carried forward from env; the
  `server.arr.*.api_key` keys stay DENIED per admission rule 3 — secrets are
  env-only and the allow-list test pins their exclusion). helpText documents
  the admin-trust boundary for URL changes.
- **Deliberate closes with evidence (no settings layer shipped):**
  registration_open — ALREADY live as `auth.signups_disabled` (`9c41784`,
  `AuthManager::registrationsAreClosed`); invite-only sign-up — hub invites
  redeem to LIBRARY SHARES for existing users (`InviteLinkHandler::redeem` →
  `LibrarySharingHandler`); there is no invite→account provisioning
  machinery to gate (shipping half of it is the lockout risk the plan warns
  about); `public_server_listing` — no public listing exists: every server
  surface is `userId`-scoped behind `auth.required`
  (`ServerListController::index` 401 gate). Cross-key lockout guard
  (registration off + everything off): UNREACHABLE — password admins,
  admin-gated `AdminUserController::create`, the `bin/phlix`
  user-create/promote CLI and the maintenance-exempt auth/settings/restart
  paths remain, so no 422 guard was added; the analysis is recorded in the
  key helpText blocks.
- **PUT bounds law (closes the F-09 "advisory only" residual):**
  `HubSettingsController::putSettings` now validates int/float payloads
  against the merged meta `minimum`/`maximum` — VENDORED schema bounds are
  enforced too (`server.enrollment_ttl` 30 → 400 `Must be >= 60.`), all
  errors accumulate before the all-or-nothing persist.
- **Meta bridge re-introduced:** the vendored `hub-settings.schema.json` is
  immutable inside this repo (phlix-shared is a separate lane), so the
  controller again serves `SUPPLEMENTAL_META` (14 blocks — label/helpText/
  tier/group/bounds/restart) UNDER the schema output, upstream key wins,
  retiring per-key when phlix-shared ships the property. `restart:true` is
  limited to the two boot-consumed keys — the honest per-key flags law.
- **SPA page hints (plan F-10 trio):** `@phlix/ui` v0.99.9 exports no
  PageHint seam, so the three hints ship hub-local in `web-ui`:
  `HubPageHint.vue` (dismissible, localStorage) wraps the MyServers,
  Federation and ManageShares routes with text citing the real setting keys
  and wire codes shipped above. `public/assets/app` rebuilt (deterministic,
  manifest-verified).
- **Resident-process resolver kit:** `src/Hub/HubSettingsResolvers.php` —
  `bool/int/float/string/array` factories returning memoised-repo closures
  (mirror of the `auth.signups_disabled` resolver idiom): unbooted pool →
  boot default, `Throwable` → boot default, type-guarded, clamped EVERY
  read, never a static value cache.
- **Tests:** +93 unit tests / +555 assertions (full suite 4737 → 4830,
  skips unchanged at 123): per-key defaults-preservation pins (no resolver →
  byte-identical statement sets), clamp/0-is-a-value/live-per-call pins,
  MaintenanceGate exemption matrix + memo + fail-open, cap transaction
  semantics (rollback-before-commit, reactivate exemption, PHP-clock bind),
  auto-approve best-effort trio incl. stub-transport approve-to-approved and
  outage-stays-pending, federation guard loop over all 11 mutators + frame
  drop + dial skip, drain-grace and retention seams, rate-limit merge chain,
  bounds rejection (both supplemental AND vendored), meta-shape and
  restart-flag census, numeric-key bounds law over `ALLOWED_KEYS`.
  `scripts/parallel/test-durations.json` re-blessed.
- **Gates:** PHPUnit 4830/0/0 (123 skipped, estate-identical set), PHPStan
  level 9 clean, Psalm L1 src+scripts / L5 tests clean on touched files
  (docker 8.4 venue; remaining lines are the pre-existing swoole-absence
  family in untouched DB-infra files — CI installs swoole per its job
  comment), PHPCS S299 corpus 543 files 0E/0W, `composer validate --strict`,
  security-audit 97 packages clean.


### Changed — web-ui repin: `@phlix/ui` v0.99.8 → v0.99.9 tag tarball — served SPA rebuilt and shipped — 2026-10-03

- **The `@phlix/ui` pin advances to the `v0.99.9` release-tag tarball** (tag object
  `c7130f70…`, peeling to commit `cc931723…`). The release is the playlist create-contract fix:
  `createPlaylist(name, libraryId)` now sends EXACTLY `{name, library_id}` to
  `POST /api/v1/playlists` (server `CollectionController::create` requires `library_id` and never
  read `media_id` — the member-facing 'Add to playlist' flow 400ed for every role before the pair
  `ui 09bf8248` × `server c42e166a`), parses the `{collection}` 201 envelope with fail-loud
  `ApiError`s on malformed 200s, and chains `POST /api/v1/collections/{id}/items/{mediaItemId}` so
  the item lands. Also rides: the contracts `#v0.5.3` re-pin (204-code error catalog;
  `syncplay.queue_limit_exceeded` now present in the served corpus) and the `library_id`
  wire-truth doc pass (ui dist chain `db114905`/`7792546c`/`06b1253b`).
- **Blob identity measured on the installed tree:** `node_modules/@phlix/ui/dist/phlix-ui.js` =
  `sha256 5efa7cb5de88ee6941095361164ebc8e602ce8590fa7db51edd912858aa78cdc` — the same blob the
  server lane (`4f06573a`) pinned, byte-identical to the tag's tree blob. Proofs on the shipped
  bundle: the `{name:t,library_id:n}` create payload lives in the `client-*.js` chunk, the per-leg
  failure toasts in the `MediaCard`/`MediaDetail` chunks, the `['bearer', …]` WS carrier is still
  live (`new WebSocket(t,[\`bearer\`,e])`), and ZERO `[?&]token=` occurrences in any emitted file.
- **Lock churn is the v0.99.8 precedent shape** (npm 11.19.0 / node 24.20.0,
  `npm_config_userconfig=/dev/null`): root echo + the `node_modules/@phlix/ui`
  `version`/`resolved`/`integrity` triple + its recorded contracts dep spec `#v0.5.2`→`#v0.5.3` —
  5+/5−, zero other version/resolved moves; the stale hoisted `@phlix/contracts`/`@phlix/syncplay`
  git resolutions (pre-dating v0.99.6) stay as this repo has carried them — neither package is
  build-reachable (vite resolves no `@phlix/*` import outside the ui tarball; proven zero direct
  imports in `web-ui/src` and zero external `@phlix/contracts` specifiers in the ui dist), so the
  served bytes are unaffected. `npm ci` clean.
- **Bundle rebuilt CI-faithfully:** 210 tracked files, two consecutive `vite build`s
  byte-identical (md5 census), the S253-twin gate (`git diff --exit-code` + untracked-set check)
  replayed green against the committed tree. `web-ui` `node --test` 31/31 on the new pin. Zero
  PHP changes.

### Fixed — proxy doc-comment currency: collection-write coords re-measured, ownership prose aligned — 2026-10-02

- **What.** Prose-only pass over `ServerProxyController` after phlix-server
  `ab6d89a5` moved collection writes from the interim `c53b1490` admin gate to
  per-user ownership (member-scoped reads; owner-or-active-admin writes
  in-handler; foreign miss = the same 404 as absence). `SCOPE_DENY_PATTERNS`
  cited `Application.php:1783/1784` for bulk-add/refresh — true only at server
  `69497171`; re-measured to `:2207/:2208` at `ab6d89a5`, with a coordinate-
  currency note dating the remaining cites in that block to the `69497171` era.
  The `POST /api/v1/playlists` allow entry now states the server's current
  owner-or-admin posture (member creates over relay are legitimate) alongside
  the dated interim-admin-gate history. No scope pattern, middleware, or
  behavior line changed; the hub's deny/allow decisions are route-shaped and
  posture-independent.

### Removed — the write-only `Http/RequestContext` scaffolding is deleted: nothing ever read it — 2026-10-02

- **What and why.** `src/Http/RequestContext.php` (step 0.2c) was a typed
  `support\Context` facade for publishing the authenticated user-id
  coroutine-locally. Owner decision after a fresh 2026-10-02 audit: the
  hub has **zero readers** of `getUserId()`/`hasUserId()` anywhere in
  `src/`, `scripts/` or `public/` — only two writers (`AuthMiddleware`,
  `OAuthResourceMiddleware` after successful auth) and tests that existed
  solely to exercise the wrapper. Identity travels on `Request::$userId`
  (and `$request->claims` / `$request->oauthGrant`); the facade was dead
  scaffolding, and per the no-static-state law deleting it makes the
  middlewares' "no cross-request state" posture strictly MORE true. The
  performance worklog's 2026-07-13 incident entry that first flagged it
  ("hypothesis REFUTED … never read = dead code") had an open follow-up
  "remove dead RequestContext" — this closes it.
- **Deletions.** `src/Http/RequestContext.php` (the class); the two
  writers and their comment blocks + imports in `AuthMiddleware::__invoke`
  and `OAuthResourceMiddleware::__invoke` (both methods keep hydrating
  `Request` and returning `null` unchanged); `AuthMiddlewareTest`'s two
  publication tests (`testPublishesUserIdToRequestContextOnSuccessfulAuth`,
  `testDoesNotPublishUserIdOnAnyRejectionPath` — the success/rejection
  paths they leaned on stay covered by the per-path tests above them);
  the seven wrapper-specific tests in `ContextIsolationTest` (the file
  keeps the raw `support\Context` Fiber-isolation proof and both
  `start.php` swoole-branch tests); `RequestContext::getUserId()` pins in
  `OAuthResourceServerTest`'s gate sentinel (`Request::$userId` and
  `clientId` pins stay — the mutation-killing "nothing that fails a gate
  reaches the handler" contract is untouched); the dead `'RequestContext'`
  entry in `McpToolIsolationTest::FORBIDDEN` (a nonexistent class cannot
  be named in loading code; the identity-bypass guard stays armed via
  `userId`/`McpTokenService`).
- **Not-found items (re-verified against disk).** The audit's claims of a
  DI registration in `CommonServicesProvider` and a `RequestContext`
  citation in `src/Workerman/Request.php` name coordinates that exist in
  **phlix-server**, not hub — hub has neither, so those steps were no-ops.
- **Docs truth.** `AGENTS.md`/`CLAUDE.md` architecture bullets no longer
  list the class; `performance_worklog_hub.md` narrative preserved with
  the class named descriptively and the follow-up marked DONE.

### Fixed — the dialect latch now gates INBOUND: bare room-family frames on a canonical socket are refused, ghost-host vector closed — 2026-10-02

- **The gap.** Owner #14's latch gated the fan-out direction (`broadcastToRoom()`/
  `broadcastCanonical()` filter by dialect) and routed `group_leave`/`onClose` by the latch, but the
  bare room-family arms of the worker switch (`group_join`, `playback_*`, `time_sync`) ran their bare
  handlers regardless of latch. A canonical-latched socket sending one of those names therefore
  violated the documented absolute law — "a canonical client never sees a bare frame": a bare
  `group_join` was answered with a bare `room_state`, a bare `time_sync` with a bare
  `time_sync_reply`. The `group_join` arm was worse than a wire leak: when the sender already held
  canonical membership, its internal re-home ran the BARE leave — no host election, no canonical
  notices, canonical books (host slot, `roomStates`, activity) left stale — a ghost host until the
  60s sweep, and the client's new bare homing then escaped the canonical teardown on close.
- **The guard.** One helper, `refuseBareFrameOnCanonicalLatch()`, applied at the three bare
  room-family arms: a canonical-latched connection gets the closed canonical floor's own answer —
  `syncplay_error` with `UNKNOWN_MESSAGE`, the code `:8097` gives a bare `group_join` on the
  server's catalog-only socket, with the refused name carried in the human-readable `message`
  (clients branch on `error_code`, so naming costs no compatibility) — and NOTHING mutates: no
  re-home, no anchor write (bare `playback_*` also stopped clobbering the shared playback anchor
  that canonical `group_state.playback` reads), no fan-out. Bare-latched connections are
  byte-unchanged; `group_leave` keeps its route-by-latch behavior (leaving has a dialect-correct
  canonical handler; joining does not). The bare unknown-name extension floor (verbatim relay to
  bare members) stays open by design — its receivers are already dialect-filtered.
- **Truth sweep.** With the leak plugged, `docs/websockets.md` and the `openapi.yaml` `:8804`
  entries now STATE the inbound gate alongside the absolute law (which the fix makes true in every
  direction; the only lane outside the claim, `pending_command`, is named and scoped out — it is
  user-addressed, not room-bound). `SyncPlayRelayWorker`'s class docblock and
  `SyncPlayClient::$canonical` carry the same law; the docblock edit is deliberately line-neutral
  so the `phlix-syncplay` SPEC §8.4 carrier coordinates stay anchored.
- **Tests.** `SyncPlayRelayCanonicalDialectTest` +4 tests: the ghost-host vector end-to-end (bare
  `group_join` on the canonical host → refusal frame, zero bare reply, host rank and books intact,
  later leave still elects and notifies), bare `time_sync` and bare `playback_play` refusals (the
  latter pinning the shared anchor to the canonical write), and a bare-latched control round-trip
  proving the legacy path is byte-unchanged. Measured red first: all three refusal tests fail on
  the pre-guard switch; the control passes on both sides. `--filter SyncPlayRelay` 55/55.

### Added — `:8804` learns the canonical `syncplay_*` catalog: the relay room lane owner decision #14 opened — 2026-10-02

- **What and why.** Until now the hub's SyncPlay relay spoke only its private BARE room vocabulary
  (`group_join`/`room_state`/`playback_*`/`time_sync`) while every syncplay client speaks the
  canonical `syncplay_*` catalog of `phlix-syncplay/SPEC.md` §3 — so relay-mode clients had to refuse
  the feature outright (mobile's `RELAY_NOT_SUPPORTED` guard). The hub now speaks BOTH vocabularies on
  the same socket; the mobile refusal is deleted downstream in the same owner ruling.
- **Per-connection latch, zero translation.** A connection defaults to `bare` and latches to
  `canonical` on its first `syncplay_*` frame, permanently (`SyncPlayClient::$canonical`). Replies and
  room fan-outs are encoded in each member's latched dialect; `broadcastToRoom()` skips canonical
  members and a parallel `broadcastCanonical()` skips bare ones. Cross-vocabulary frames never exist.
  The design choice is justified by measurement: grepping every client repo for the bare room types
  yields only docblock prose — each `:8804` consumer gates strictly on `type === 'pending_command'` —
  so the bare room lane has ZERO live consumers and nothing can break; its handlers stay as-is.
- **Canonical ops mapped.** `group_create`/`group_join` (shadow rooms keyed by the existing
  `(server_id, owner)`-scoped room; first member becomes host; join implies leave; `password_hash`
  accepted-and-ignored because the token triple-check already scopes rooms to their owner),
  `group_leave` (info ack + `group_state` to remaining; host departure elects the oldest member and
  broadcasts `host_elect` then `group_state`), `playback_play`/`_pause`/`_seek` (host-gated,
  `:8097` audience laws: play acked to sender + relayed to others, pause/seek others-only),
  `playback_sync` (room truth, host-stamped, to everyone including the reporter), `playback_queue`
  (host-only, server's all-or-nothing normalization and the 1000-cap twin refusal code), `chat`
  (all-inclusive), `typing` (others-only, silent roomless), `host_transfer` (the server's five-rung
  guard ladder verbatim), `group_list` (own scope only), `time_ping` (ms pong, roomless OK).
- **Envelope and identity laws pinned.** The hub's frame factory owns `type`/`protocol_version: 1`/
  `timestamp` (ms) and strips client-supplied copies, and every outbound command carries the
  hub-derived `member_id`, never the sender's claim (SPEC §9). GroupState payloads follow the
  server's `GroupState::getState()` shape — members DICT, ms `playback_position`, SECONDS
  `joined_at`/`created_at`/`last_activity_at`. The pending_command lane is untouched, including its
  pinned unix-seconds `issued_at` exception; a user's idle and room sockets coexist and
  `deliverToUser` counts every matching socket (pinned by tests).
- **Loud floors, honest deferrals.** Unknown `syncplay_*` names are refused with `UNKNOWN_MESSAGE`
  (closed 19-type set, `:8097`-strict) while bare names keep the open verbatim-relay floor;
  `syncplay_time_sync` inbound is refused `hub.protocol_unsupported` (the relay holds no clock
  authority — ping
  is the lane), the S446 out-of-sync nudge is not relayed, and cross-user rooms remain impossible by
  construction. All deferrals are documented in `docs/websockets.md`, not silent holes.
- **Spec currency.** `openapi.yaml` `x-phlix-websockets` `:8804` entry and `docs/websockets.md`
  extended IN THIS COMMIT with the two-catalog tables, the latch law, and the dialect-split floors;
  `OpenApiSpecMatchesRouterTest` and the yaml gates stay green.
- **Tests.** `tests/Unit/SyncPlay/SyncPlayRelayCanonicalDialectTest.php` — 28 tests / 311 asserts on
  the real worker switch: full create→join→playback→sync→leave→teardown round-trips with canonical
  names/fields/unit laws, dialect isolation in mixed rooms, the guard ladders, cross-owner scope
  isolation, join-implies-leave rehoming, two-socket coexistence with `pending_command`, malformed
  sanitation, and last-member bookkeeping sweeps. The existing `SyncPlayRelayWorkerTest` bare-dialect
  suite passes untouched (23/23) — the compatibility claim is executed, not asserted.

### Added — federation cross-process master push: the channel bridge the H-4/H-5 rework left as the open hole — 2026-10-02

- **The hole closed.** `FederationMasterPusher` runs in the `:8800` HTTP worker, but the leaf's live
  WebSocket — and the H-4 verified stamp authorising any push over it — lives in the `:8805`
  `FederationWorker` process. `FederationConnectionManager` is per-process, so master-side
  `pushOffer`/`pushRevocation` died at the empty local map's `isVerified()` gate and
  `closePeerConnection` no-oped: share creates/revokes never reached a connected leaf until its next
  hello, and revokes never converged at all. This is the topology note the 84f49f5 rework round (b)
  documented; the owner approved building it.
- **House pattern, parallel implementation.** The SyncPlay S93 pair
  (`ChannelPendingCommandPusher`/`PendingCommandDispatcher`) already crosses this exact boundary with a
  single command + measured reply — the shape this bridge needs. `RelayProxyBridge` was evaluated and
  rejected for reuse: it carries proxy semantics (status/headers/body/stream phases) that would have to
  be widened, destabilising the proven relay lane for no gain. New `Federation/FederationPushProtocol`
  (command/reply envelope), `Federation/FederationPushBridge` (HTTP side, mirrors the S93 pusher incl.
  the per-worker-singleton reply-event law) and `Federation/FederationPushDispatcher` (`:8805` side,
  gates and writes against the process-real connection map).
- **Transport moves intent, never authority.** The bridge dispatches after the local-first triage in the
  pusher: when this process genuinely holds the verified socket (or a test stands one up) the frame
  writes locally exactly as before; otherwise the command crosses the broker and the dispatcher
  re-passes the SAME `isVerified()` law in the process that owns the stamps before any byte touches a
  socket. `close_peer` carries no verification gate by parity with the in-process path (the goodbye
  asserts nothing; tearing down a socket a deleted peer row can no longer own is safe). Malformed
  commands get NO reply (never fabricate a verdict the dispatcher didn't measure); understood-but-
  refused commands answer a measured `delivered: false`.
- **Failure posture — fail-loud, degrade-never-corrupt.** Broker down / publish refused → the bridge
  catches (deliberate deviation from the S93 pusher, which lets publish throw: the DB truth is already
  committed by the time a command ships, and the admin request must not 500 over an advisory push),
  logs `action`+`leaf_hub_id` loudly, returns false. No reply within 2 s → warning + false. The leaf
  converges on its next hello replay either way; nothing queues in memory across requests.
- **Wiring:** `HubServicesProvider` binds the bridge (per-worker singleton — pinned by
  `FederationPushBridgeWiringTest`, same hazard the S93 pusher documents) into the pusher factory and
  the dispatcher factory onto the process-real `FederationConnectionManager`;
  `FederationWorker::onWorkerStart()` joins the broker (log-and-continue, `count = 1` subscriber law
  documented) and subscribes `FederationPushProtocol::COMMAND_EVENT`; the HTTP worker's `onWorkerStart`
  subscribes the singleton bridge's reply event. The `:8805` worker receives the SAME
  `channel_port` config the HTTP side parses (`app.config`, single broker instance in the master).
  Internal plumbing only: no routes, no openapi changes, no new wire error codes.
- **Tests:** `FederationPushChannelRoundTripTest` (28 cases: verdict crosses the broker unchanged;
  unverified-channel refusal never written; malformed-command no-reply law with succeeding control;
  non-bool reply reads as false; late replies dropped; no-subscriber/publish-throw postures degrade
  without throwing; worker boot survives an absent broker; protocol/timeout constants pinned) and
  `FederationMasterPusherBridgeTest` (local-first law on all three surfaces, bridge carries the exact
  wire payload, guards precede transport, historical no-bridge semantics verbatim). The four existing
  `FederationControllerTest` push-routing pins are untouched — the mocked pusher's seam signatures did
  not move. `scripts/parallel/test-durations.json` re-blessed for the three new files.

### Changed — wire law: the three `leaf_hub_id` sites flip to the dedicated `leaf_hub_id_already_bound` code — 2026-10-01

- **Deferred-mint flip landed with the v0.5.3 re-vendor.** `FederationController`'s whole
  `leaf_hub_id` family — the two malformed-UUID 400 parse sites (`createPeer` :274,
  `bindPeerLeafHubId` :356, both `badRequest('invalid_request', 'leaf_hub_id must be a UUID')`)
  and the 409 immutable-rebind conflict (:378, `'code' => 'invalid_request'`) — now ride the
  dedicated registered code `leaf_hub_id_already_bound`, exactly as the contracts registry's
  RESERVED docblock prescribed ("the hub switches these sites … when the next contracts release
  pins it"). All three swaps are same-line: every `verify:cites` anchor into this file (274/356/378
  plus the 347–956 cite cluster) holds byte-for-byte, file length unchanged at 1052 lines.
- **Payload shape is otherwise identical:** the free-form `reason` (`'leaf_hub_id must be a UUID'`
  on the 400s, the already-bound sentence on the 409) is unchanged; `leaf_hub_id_already_bound` is
  not in `badRequest()`'s message map, so `message` still falls through to the reason — byte-stable
  wire for every field except `code`. Stale "no dedicated leaf_hub_id code is minted yet" prose
  replaced at all four sites (both 400 comments, the 409 comment, the `badRequest()` docblock).
- **Tests rotated honestly, spec untouched:** the three `assertSame('invalid_request', …)` payload
  pins in `FederationControllerTest` (400×2, 409×1) now assert the dedicated code with re-worded
  wire-law comments; the flip's own wire-law proof is that `ErrorCodesContractTest`'s call-site
  sweep passes the new literal against the freshly-vendored 204-code fixture (distinct-literal
  census 78→79: `invalid_request` still lives at its other registered homes — ServerClaim,
  InviteLink, relay ERROR frame). `openapi.yaml` enumerates no code literals on these endpoints
  (prose-only 400/409 descriptions), so the spec needed no error-ref change.
  `Federation|ErrorCodes|RegistrarAuth` filter green at 389 tests.

### Changed — Contracts error-code fixture re-vendored to `@phlix/contracts` v0.5.3 (202→204 codes) — 2026-10-01

- **Byte-copy re-vendor from the tag tarball.** `tests/fixtures/contracts/error-codes.json` is now
  the verbatim `dist/error-codes.json` of the `@phlix/contracts` **v0.5.3** tag (fetched via
  codeload `refs/tags/v0.5.3`; content md5 `40c1da48787f37d00a6fc9af6c64a1ac`, replacing the
  v0.5.1-era `b919685d3816940fc76f2f67c9b9eee2`). Registry delta is pure-append: two additions,
  zero removals, zero reorder — `leaf_hub_id_already_bound` (federation peer domain) and
  `syncplay.queue_limit_exceeded` (syncplay domain). Census 204 codes / 37 domains, matching the
  contracts release's own CHANGELOG census.
- **Lockstep rotated in one commit per the vendored-fixture law:** `error-codes.PIN` `v0.5.1` →
  `v0.5.3` and `ErrorCodesContractTest::CONTRACT_TAG` + its docblock/assertion-message era markers
  rotated together; `CODE_FLOOR` stays 147 (it is an anti-vacuity floor, not a count pin, so the
  growth needs no rotation). The fixture-honesty marker check and the empty wire-law whitelist are
  untouched. `AlexaRejectionCodeMapLawTest`'s registry-era message now names v0.5.3.
- **OpenAPI enum regenerated from the fixture:** the two members were inserted at their registry
  declaration-order slots in `components.schemas.Error.code.enum` (`leaf_hub_id_already_bound`
  after `missing_library_name`; `syncplay.queue_limit_exceeded` after `syncplay.group_full`) and
  the enum's description reads `v0.5.3: 204 codes / 37 domains`. `ErrorCodesOpenApiEnumContractTest`'s
  whole-list/ordered/exact `assertSame` is green against the new fixture (contract family 19 tests /
  955 assertions; full `Federation|ErrorCodes|RegistrarAuth` filter 389 OK).
- `syncplay.queue_limit_exceeded` ships as vocabulary only in this commit — its server-side emit
  flip off `syncplay.group_limit_reached` is the server lane's deferred-mint step.

### Changed — Dependency lane: `detain/phlix-shared` pin advanced to `^0.50.0` (lock `v0.50.0`), `SUPPLEMENTAL_META` bridge retired, `nbf` gate now the shared predicate — 2026-10-01

- **One-release advance to the freshly tagged upstream.** `composer.json` moves
  `^0.49.0` → `^0.50.0` (the repo's standing `^0.<latest-minor>.0` pin style) and
  `composer update detain/phlix-shared` resolved `v0.50.0` from packagist directly —
  the compose-cs/packagist-flow webhook had the tag within the same minute, no VCS
  override or retry fallback was needed. Lock provenance: source and dist both pin
  `1880888c…`, the commit the annotated `v0.50.0` tag peels to. The delta over
  `v0.49.1` is additive-only (new `JwtClaims::isNotYetValid()`, new
  `auth.signups_disabled` schema property, docblock-only `RelayFrameType`
  0x09–0x0F deprecations, test/tooling), proven in the shared release's own
  CHANGELOG; nothing hub-side compiled against removed surface because nothing was
  removed.
- **`HubSettingsController::SUPPLEMENTAL_META` retired — the bridge's stated yield
  condition fired.** The const existed solely so the SPA could render
  `auth.signups_disabled` before `hub-settings.schema.json` shipped it; its docblock
  said "when phlix-shared ships the property, its block wins verbatim and this map
  should drop the key." v0.50.0 ships it, so the const, its merge loop, and the
  upstream-wins guard are gone — `schemaMeta()` is now a pure upstream projection,
  and the vendored schema (verified: 4 properties incl. `auth.signups_disabled`,
  label "Disable new signups") covers the whole `ALLOWED_KEYS` allow-list.
  Observable diff for operators: that row's copy is now upstream's verbatim, and
  `helpLinks` carries the RFC-6819 reference where the bridge emitted an empty list.
  `testEveryAllowedKeyHasRenderableSchemaMeta` keeps allow-list ↔ schema drift red
  from this side; shared's new `PHLIX_HUB_REPO` drift guard keeps it red from there.
- **`validateToken()`'s `nbf` gate adopts `JwtClaims::isNotYetValid()`.** The inline
  `$claims->nbf !== null && $claims->nbf > time()` becomes the zero-leeway shared
  call — bit-identical semantics (`leeway` defaults to 0, `now` defaults to
  `time()`), a two-line swap inside an existing guard chain. Pinned from the hub
  side by two new `JwtHandlerTest` cases that name the dependency: a hand-minted,
  correctly-signed token with `nbf` 600 s ahead is rejected exactly because
  `isNotYetValid()` is true, and the past-`nbf` twin is accepted exactly because it
  is false — so a future semantics change in the shared predicate trips here instead
  of silently re-opening the not-yet-valid window on a live hub.
- **Gates at this commit:** php -l all touched files; `phpunit --filter
  'Settings|HubSettings'` OK (68 tests) and `JwtHandlerTest|HubSettingsControllerTest`
  OK (22 tests); full suite, phpstan level 9, psalm (both configs), S299 phpcs
  corpus, `composer validate --strict`, and the S246 security-audit results are
  recorded in the commit message.

### Changed — route snapshot currency-sync to server `758f9149` + contracts export re-vendor (410 → 412 tuples) — 2026-10-01

- **The repin's CI run turned the S492 tripwire red for a FOREIGN reason**: the vendored S332
  snapshot still described server `730e55b7` (410 tuples) while live server master carries the M-6
  book-progress pair (`GET`/`POST /api/v1/books/{id}/progress`, landed at `da70cfa8`/`b3aece4e`
  era, content-regenerated contracts-side by e2f2d53) — 412 tuples. Content drift is exactly what
  the gate reddens on; this commit executes the sanctioned fix in one lockstep:
  `dump-phlix-server-route-manifest.php` re-run against server `758f9149`, `S332_EXPECTED_SERVER_SOURCE_SHA`
  bumped to the same sha, and the vendored contracts export
  (`Fixtures/contracts-server-route-manifest.json`) re-vendored byte-identical from
  `@phlix/contracts` e2f2d53 `dist/server-route-manifest.json` (md5 `91579683…`).
- **Why the snapshot pins `758f9149` rather than live HEAD `fa3a15ff`:** S492 (owner ruling
  batch39 F2 option (b)) judges by CONTENT digest, not the provenance string — `fa3a15ff` is a
  provenance-only merge (web-ui repin + docs; the F-08 controller change touches no registration),
  and the gate itself instructs that provenance-only server merges must not force sha churn. Pinning
  the last CONTENT-changing server commit is what keeps the S280 both-copies-same-sha parity law
  satisfiable: the contracts export is itself generated at `758f9149`, so hub-snapshot sha == export
  sha is the only steady state that is green on BOTH the S492 currency job (content-equal, advisory
  lag warning) and the S280 twin test. The generator's `--check` byte-compare against a moving
  server HEAD embeds `source_sha` in the compared bytes and is therefore a same-instant premerge
  ritual, not a CI job (per the script's own header — CI carries no server checkout).
- **Gate constants moved honestly:** `S280_EXPECTED_ROUTE_COUNT` 410 → 412 (breakdown prose now
  375 Application + 48 WebPortal − 11 shared), the survival token re-suffixed
  `@412-91579683`, and the vendored-bytes md5 pin refreshed to `915796837d38a77733c169996d97640c`.
- **Local gates:** `ServerProxy|RouteManifest|S332|S107|S280|S350` 1199/5131 OK; `SnapshotCurrency`
  wiring 13 OK; `check-route-snapshot-currency.php` exits 0 against live server master with the
  designed non-blocking lag warning; S299 phpcs corpus 521 files 0/0; phpstan level 9 no errors.

### Changed — web-ui repin: `@phlix/ui` v0.99.7 → v0.99.8 tag tarball — served SPA rebuilt and shipped — 2026-10-01

- **The `@phlix/ui` pin advances to the `v0.99.8` release-tag tarball** (tag object `35f727a6…`,
  peeling to commit `a580410f…`). Unlike the v0.99.7 pin — where the whole tag delta never reached
  the bundle — this release lands real wire changes in the served `/app/*` SPA: the SyncPlay `:8097`
  handshake flips to the two-entry `['bearer', <jwt>]` subprotocol carrier with credential-free URLs
  (retiring the last `?token=` WS-URL producers in the estate), invite links become one-time secrets
  mirroring hub `779fc7f` (`CreateInviteLinkResponse.token`, listed rows carry `url:null`), the
  L-4 `paths?` redaction guards ship, and `@phlix/ui/player.css` joins the exports map.
- **Blob identity is the estate-wide tag proof, measured on the installed tree:**
  `node_modules/@phlix/ui/dist/phlix-ui.js` = `sha256 63fe4ab3696d3e46e89cedae9147fccb07da86df91e7047ba03b220c92c8ef63`,
  identical to the Windows (`5b457f4`), Tizen (`ac4c7c0`) and server (`fa3a15ff`) lanes' v0.99.8
  installs, and to `git cat-file blob v0.99.8:dist/phlix-ui.js` in phlix-ui. Proofs on the installed
  package AND on the shipped bundle: exactly one WS construction `new WebSocket(t, ["bearer", e])`,
  ZERO `[?&]token=` occurrences in any emitted `.js`/`.cjs` (both in the ui `dist/` tree and in the
  hub bundle; remaining `token=` strings live only in `.map` `sourcesContent` docblock prose),
  `paths?.` read guards present in both the `LibraryScanPage` and `LibrariesPage` chunks.
- **Lock churn is ui-node truth plus npm's peer annotation, zero version churn.** The dependency
  spec, the `node_modules/@phlix/ui` `version`/`resolved`/`integrity` triple, and the removal of
  `pinia`/`vue`/`vue-router` from the ui node's `dependencies` (v0.99.8 declares them peers-only)
  are the substantive edits; npm additionally auto-marks the now-peer-only trees
  (`vue`, `pinia`, `vue-router`, `yaml`, `acorn`, the unplugin toolchain…) with `"peer": true`
  annotations — no node is added, removed, or re-versioned (verified by installed set: vue `3.5.40`,
  vue-router `5.2.0`, pinia `3.0.4` unchanged). The hoisted root trio stays exactly where the
  devDependency pin requires; the `@phlix/contracts` resolved node stays `0.4.6` untouched (the
  pre-#317 divergence, still a future lane's call). Same lock shape the windows/tizen lanes shipped.
- **The bundle really moved this time: 210 tracked files before and after — 131 new files,
  131 retired, `manifest.json` + `index.html` updated in place.** The S253 gate was honored from
  disk, not assumed: consecutive `npm run build` runs are byte-identical (confirmed across four
  builds — double/triple/quadruple hash comparison). Toolchain note: local reproduction ran node
  `24.21.0`/npm `12.0.2` while the S253 job pins node `24.20.0` (npm 11) — the ui v0.99.8 dist
  regen (ui `25173764`) already shipped deterministically through a same-shape CI on the newer
  toolchain, and the SPA Bundle gate at HEAD is the arbiter; a toolchain-divergence red would be
  closed by rebuilding under the exact pinned node, not by editing the gate.
- **Gates:** `web-ui/tests` 31/31 green on the new pin (registry-parity drift guard included — the
  locale SET is unchanged; catalog content 412→441 flows through the pin automatically, which is the
  design of this seam). PHPUnit spot filter `Settings|Health|Response`: 201 tests, 0 failures
  (2 pre-existing skips). Zero PHP files in the diff (`src/`, `tests/`, `scripts/`, `openapi.yaml`
  untouched).
- **Docs sweep: found-none requiring change.** `docs/websockets.md` frames `?token=` only as the
  server-side REMOVED carrier and names no client producer; `hub_deploy.md` cites the tarball URL in
  `vX.Y.Z` placeholder form. One stale pin literal was deliberately NOT touched here: the
  `v0.99.5` prose in `web-ui/src/i18n/index.ts` (already wrong under the v0.99.7 pin) was edited
  then reverted on this lane because that comment reaches the served artifacts only through the
  sourcemap's embedded `sourcesContent` — rotating a shipped map for a prose literal is bundle churn
  with no law behind it; the doc-truth fix rides a future source lane that moves bytes anyway.
- **S181 pin-skew posture.** This bump lands the hub row at the live newest `@phlix/ui` tag
  (OK, matching windows/tizen/server). Server stays the one pin-form (tarball-URL) consumer to
  cascade; contracts `#v0.5.2` / syncplay `#v0.1.5` transitive specs inside the ui node are
  unchanged, so no downstream fixture cascades open from this commit.

### Fixed — sweep follow-up: the blind class gets its THIRD executable census (opaque call-site feeds) — 2026-09-30

- Reviewer precision notes on the 90e496f sweep tests, closed. The residual
  limit paragraph claimed the variable-site census "forces" helper feeds
  coming from runtime variables to be enumerated — but nothing actually saw
  call sites like `(new Response())->error(400, $wireCode, …)`, so the claim
  was prose again. It is now a test:
  `testEveryOpaqueCodeFeedIntoSweptHelpersIsEnumerated()` token-walks every
  swept-helper call site (same gate as the literal sweep, refactored into a
  shared `sweptCallSiteOpen()` so the two cannot drift) and censuses every
  NON-literal argument at a code position into `OPAQUE_CODE_FEEDS`
  (`<path>::<method>::<call>@<pos>` keys, `hop:` + ≥40-char reason doctrine,
  anti-vacuity floor). Array-literal args are excluded by construction —
  every swept code parameter is typed `string` under strict_types, so the
  ~50 PSR-3 logger `error($msg, […])` calls cannot reach the wire; sole
  code-shaped literals stay registry territory. Two real feeds today:
  `AuthController::errorFrame`'s internal `$code` forward and
  `AlexaSignatureMiddleware::reject`'s `REJECTION_CODE_MAP` hop (law test
  named). Self-proof test plants variable feeds, a forward hop, and human
  text in memory and pins all four exclusion classes; out-of-band
  falsification: a planted `FrameEncoder::error(0, $guessed, …)` in
  `ClientConnection` turned the census RED with its exact new key, revert
  green.
- Precision prose: the residual limits now state (a) dynamic dispatch
  (`$fn='error'; $svc->$fn(…)`) bypasses the token walkers — inherent static
  analysis limit; (b) both censuses key by SHAPE not occurrence — new
  path/method/helper/position goes RED, a repeat occurrence inside an
  already-enumerated key collapses silently (verified by probe); (c) reasons
  stay human-authored — censuses force visibility, not truth. Optional
  hardening: `Response` added to the `error@2` sweep's static receivers
  (zero call sites today; closes the future `Response::error('literal', …)`
  impersonation gap). LPT duration cache re-blessed alongside.

### Fixed — wire law: the SECOND unregistered `code` emit (`Relay/ClientConnection`) re-anchored, and the blind class made EXECUTABLE — 2026-09-30

- **Correction to the entry below: "this was the only violation" was
  overstated.** An independent re-review of f30e8a7 found a second
  unregistered literal on the wire `code` channel the manual sweep had
  missed: `Relay/ClientConnection.php` (fad2f2a-era L-3 work) rode
  `FrameEncoder::error(0, 'invalid_frame_type', …)` — a variable-riding
  helper call site, exactly the class the three-shape literal scanner cannot
  see. `invalid_frame_type` was never registered in `@phlix/contracts`.
- **Fix follows the same precedent:** the relay ERROR frame now emits the
  registered generic `invalid_request` (contracts `common` family) with the
  full condition kept in the frame's human `message` field. Rejected by
  meaning: `relay.encode_error` is registered for the hub's own frame-encode
  failures (`RelayProxyManager.php:278`) — this site's encoder succeeded —
  and `hub.protocol_unsupported` is registered for `protocol`-header
  negotiation refusals, not per-frame client violations. Wire-shape
  consequence: `code === 'invalid_frame_type'` no longer appears; no
  consumer (web-ui/openapi/docs/clients) referenced it.
  `ClientConnectionTest` pin flipped honestly to the new code + message
  assertions, mutation property retained (dropping the `code` key still
  fails the `?? null`-pinned assert).
- **The durable fix — the blind class is now policed by tests, not prose.**
  `ErrorCodesContractTest` gained two executable sweeps over `src/`:
  (a) `testEveryCodeRidingVariableSiteIsEnumerated()` censuses every
  `'code' => $var` / `'error_code' => $var` token-level occurrence and
  requires two-way-set registration as `swept:…` or
  `excluded:<written reason>` (15 sites today: 7 swept helper params, 8
  reasoned exclusions — OAuth/claim codes, JSON-RPC integers, log/audit
  context, `REJECTION_CODE_MAP`); (b)
  `testCodeRidingHelperCallSitesEmitRegisteredCodes()` token-walks all call
  sites of the swept helpers (`Response->error`, `Response::errorBody`,
  `FrameEncoder::error`, both `badRequest`s, `unauthorized`, `challenge`,
  `errorFrame`) and registry-checks the literal at each code-carrying
  argument position — 103 literals / 44 distinct today, zero violations,
  floor-guarded against walker decay. `testTheHelperSweepCatchesBothHistoricalViolations()`
  re-plants BOTH historical literals (`invalid_leaf_hub_id`,
  `invalid_frame_type`) in-memory and proves the sweep catches each; an
  out-of-band re-injection into a `/tmp` copy of `src/` was likewise observed
  to turn the live sweep red. Manual completeness claims ("sole violation")
  are hereby superseded by these tests.
- Gates: phpunit `Federation|ErrorCodesContract|ClientConnection|FrameEncoder`
  314/1706 OK + full Unit,Integration canonical parallel run; phpstan level 9
  CI-faithful 0 errors; psalm BOTH corpora clean (cisim:8.3, pdo_mysql+swoole);
  S299 phpcs corpus clean.

### Fixed — wire law: the one unregistered `code` emit in `FederationController` re-anchored to the registered generic — 2026-09-30

- **`badRequest('invalid_leaf_hub_id')` (introduced d483f29) put an unregistered
  literal on the wire's `code` field** at `POST /me/federation/peers` and
  `PUT /me/federation/peers/{id}/leaf-hub-id` (400s; tests confirmed the value
  arrived in `code`). `ErrorCodesContractTest` stayed green because its scanner
  sees only literal `'code' => '…'` shapes and the helper writes
  `'code' => $code` through a variable — the class docblock's acknowledged
  variable blind spot, previously undocumented for this helper.
- **Fix follows the 409 sibling precedent in the same controller:** both sites now
  emit the registered generic `invalid_request` with the specific condition riding
  the free-form `reason` field (`'leaf_hub_id must be a UUID'`); no dedicated
  leaf_hub_id code is minted yet (`leaf_hub_id_already_bound` is reserved pending a
  contracts release). `badRequest()` gained an optional `$reason` parameter and a
  wire-law docblock; the unregistered key left the messages map. All 14 sibling
  `badRequest` arguments, every inline `'code' =>` literal in the file, and
  `AdminUserController`'s helper args were re-checked against the vendored 202-code
  fixture — this was the only violation.
- **Shape pinned** in `FederationControllerTest` (both 400s assert
  `code === 'invalid_request'` + exact `reason`), and the contract test's
  known-scan-limits docblock now names this helper so the blind spot can't hide a
  future emit. Behavior change is limited to the two 400 bodies' `code`/`reason`
  fields; no consumer (web-ui/openapi/docs) referenced the old literal.

### Changed — Dependency lane: `detain/phlix-shared` pin advanced to `^0.49.0` (lock `v0.49.1`) — estate parity with phlix-server — 2026-09-29

- **A 21-release span that lands purely additively — proven, not assumed.** The hub
  pinned `^0.28.0` while phlix-server pinned `^0.49.0`; the constraint style mirrors
  server's exactly and the lock source reference now matches server's `v0.49.1`
  byte-for-byte (`653a755f…`, packagist dist both sides). Census against the pre-bump
  vendor tree: ZERO files removed, 16 added (the `src/Subtitle/*` family, package-side
  tests, `scripts/security-audit-check.php`), and inside `src/` the ONLY modified file
  is `Version.php` (constant `0.27.0` → `0.49.1`) — consumed solely by `HealthController`
  and its test, which reference `SharedVersion::VERSION` dynamically, so no version
  string is pinned anywhere. Every other shared class hub imports is byte-identical
  across the span. `composer update` moved exactly one package; the lock diff is
  content-hash plus the `detain/phlix-shared` block.
- **Settings schema: unchanged, so the SUPPLEMENTAL_META bridge stays load-bearing.**
  `hub-settings.schema.json` is byte-identical (md5 `daf7919a…`) — the shared lane's
  `auth.signups_disabled` addition (6395c97) has NOT shipped as of `v0.49.1`, so the key
  is still rendered solely by `HubSettingsController::SUPPLEMENTAL_META`: exactly one
  admin row, no duplicate, and the upstream-wins guard (`array_key_exists`) stands armed
  for the release that does ship it. `manifest.schema.json` and
  `server-settings.schema.json` updated in-package but have zero hub consumers
  (no reference in src/, tests/, or scripts/).
- **Gates, all green on the bumped tree:** phpunit `Unit,Integration` via the S458
  parallel runner — 4663 tests, 41901 assertions, 0 skipped, with 117 real-database
  Integration cases (S173 floor 31); full phpstan 0 errors; S299 phpcs corpus
  521 files 0 errors/0 warnings; both psalm configs clean in the CI-faithful
  `php:8.3`-based sim image (host PHP 8.3.6 sits below psalm's ≥8.3.16 platform floor —
  environment, not code); `scripts/security-audit-check.php` audited all 97 locked
  packages with no advisories; `composer validate --strict`; openapi.yaml +
  redocly.yaml parse; ErrorCodes contract fixtures byte-clean.

### Security — H-4: federation peer auth is now a mutual Ed25519 proof-of-key handshake, and the wire spec matches the shipped envelope law — 2026-09-29

- **Knowledge of the `hub_id` no longer buys a federation channel.** The upgrade gate stayed
  existence-only (routing hint), but trust now comes from signatures: the master's `HELLO_ACK`
  carries a fresh single-use `nonce` plus an Ed25519 `signature` over
  `phlix-federation/hello-ack/v1\n{session_id}\n{master_hub_id}\n{nonce}` (master hub keypair), the
  leaf verifies it against the master's registered public key BEFORE honoring any identity binding,
  then answers with `HELLO_AUTH` proving possession of its registered key over
  `phlix-federation/hello-auth/v1\n{session_id}\n{nonce}\n{leaf_hub_id}`. Both canonicals live in one
  shared helper (`FederationHandshake`) so the ends cannot drift; no new key material —
  `Ed25519KeyManager` is reused.
- **Verified-channel gate on both roles.** The connection flips to verified only after both proofs;
  until then every DATA payload — offers, revocations, admin delegations — is dropped and audited
  (`federation_data_frame_before_verification`), and master-side pushes refuse on unverified
  channels. Replay refused: the nonce is consumed exactly once per session
  (`FederationSessionManager::consumeHandshake`); forged/wrong-key proofs close the link with an
  audit-fail and (leaf-side) the reconnect backoff. `closePeerConnection` teardown stays exempt.
- **The spec was lying about the wire.** `0x09`–`0x0F` were declared as binary federation frame
  types, but all real traffic (including the shipped `FederationMasterPusher`) rides JSON TEXT
  handshake frames plus generic `DATA` (`0x05`) envelopes with JSON discriminators and
  `HEARTBEAT`/`DISCONNECTED`. `openapi.yaml` and `docs/websockets.md` now state the shipped
  envelope law and mark the hub-specific codes RETIRED (the vendored `RelayFrameType` enum is
  untouched); a spec-conformant peer's `0x0C`–`0x0E` frames previously vanished silently — now the
  docs say why nothing listens for them.
- **d483f295 review rework:** typed extraction in `FederationMasterPusher::strField` (psalm
  MixedAssignment), the honest process-local docblock on `FederationConnectionManager`/`send()`
  (:8800 HTTP worker vs :8805 FederationWorker hold separate maps — live `sendTo` no-ops
  cross-process until a channel bridge exists; `send()` is that seam), and the `getPeerById`
  comment corrected to credit `PhlixMySQLConnection::connect()` forcing
  `PDO::ATTR_EMULATE_PREPARES=true` for repeated-`:id` safety — not workerman's `bindMore()`,
  which only collects parameters.
- **Tests:** `FederationHandshakeTest` (canonical pinning, encoding matrix, fail-closed paths), a
  cross-role `FederationHandshakeCeremonyTest` running the full ceremony on real sodium keys in both
  directions with replay refusal, and per-role ceremony/gate units — forged ACK refused leaf-side,
  wrong-key leaf refused master-side, pre-verification admin delegation dropped on the leaf,
  unverified-channel push refusals.

### Fixed — auth spec debt consumed: bearer-only AUTH paths in openapi + the live `auth.signups_disabled` hub setting — 2026-09-29

- **The spec caught up with the bearer-only rework.** `/api/v1/auth/logout` still promised
  "Clears the session cookies" with a 200-with-schema response — the cookie surface was deleted
  in `bcbad51` (nothing ever set it) and the controller has always answered 204. The operation now
  documents the real contract: optional `{refresh_token}` body (the lineage to revoke), 204 No
  Content, idempotent. The `AuthSession` schema lost its "refresh token is also set as a cookie"
  line for the same reason.
- **Every AUTH failure frame the controllers actually emit is now on the spec.** login gained
  400 `auth.missing_credentials` + 401 `auth.invalid_credentials`; refresh gained 400
  `auth.missing_credentials` + 401 `auth.invalid_token`; register/signup gained 400
  `validation_failed`, 400 `auth.missing_credentials`, 403 `auth.signups_disabled` and the 429
  `rate_limited` budget trip. All five operations carry the house-envelope note: failures are
  `Response::error` frames — `{error, code}` with the legacy top-level `message` mirror retained.
  register/signup gained their request bodies (username 3-50, email, password 8-4096 — the cap is
  the Argon2id DoS bound), and their stale success status was truth-fixed 200 → 201.
- **The signup gate went live.** `auth.signups_disabled` joined `HubSettingsRepository::ALLOWED_KEYS`,
  and `AuthManager::register()` now consults the EFFECTIVE setting per request through a resolver
  wired by `AuthServicesProvider` — the same seam that made the auth TTLs live. Precedence is the
  settings override row → `HUB_SIGNUPS_ENABLED` (via the `config/auth.php` `signups_disabled` twin
  of `signups_enabled`) → open; every failure path (store not booted, DB unreachable, non-bool
  junk) fail-safes to the boot-time flag, so a settings outage can never silently open or close
  registration. Admins can now close or re-open signups from the settings UI with no restart.
- **Settings surface:** the PUT/GET validation is driven by `ALLOWED_KEYS`, so the new key is
  accepted and echoed automatically; the SPA row is bridged by a hub-local supplemental-meta map
  because the vendored `detain/phlix-shared` schema predates the key — an upstream schema entry
  wins the moment it ships (follow-up PR to that repo; the supplemental entry drops out then).
- **Tests:** resolver-precedence units on `AuthManager` (row closes an env-open hub, re-opens an
  env-closed one; null verdict and throwing resolver both defer to the boot flag), controller
  end-to-end 403/201 frames through a real manager, and `HubSettingsRepository` env-precedence
  regressions (no row → `HUB_SIGNUPS_ENABLED=false` reads as disabled; row beats env).

### Fixed — platform-edge audit bundle: opaque invite tokens, MySQL deregister delete, share reactivation, request-status filters, transport hardening — 2026-09-29

- **Invite links are opaque bearer tokens** (`779fc7f`, F8/F9): creation used to hand out a
  full owner access JWT (1 h, non-revocable) inside the link — anyone holding the URL owned the
  account — while redeem hashed the JWT string that was never the stored hash, so create→redeem
  could never succeed. Tokens are single-use opaque secrets matched against the stored SHA-256,
  and the list response no longer leaks `token_hash`.
- **MySQL correctness** (`c568e72`, F4/F10/F5/F6): deregistration ran PostgreSQL
  `DELETE … RETURNING` — a guaranteed 1064 on the MySQL deploy target that 500'd and orphaned
  rows; it is now a plain delete with an affected-rows verdict (zero rows → 404 `SERVER_NOT_FOUND`
  per the openapi contract). Re-sharing a revoked library reactivates the row in place instead of
  colliding with the `uk_library_share` unique key forever. `GET /api/v1/admin/requests` honors the
  approved/rejected/all status filter it always advertised, and approve/reject/mark-available/
  delete moved from check-then-act to atomic conditional statements.
- **Transport hardening** (`6e3b61c`, F1/F2/F3 + lows): case-insensitive `Content-Length` capture
  (a lowercase header from an upstream relay disarmed the short-body force-close — a
  response-splitting vector); unhandled 500s and the restart endpoint echo constant messages
  instead of exception text (SQL/path fragments); `X-Content-Type-Options: nosniff` plus
  `X-Frame-Options: DENY` / CSP `frame-ancestors 'none'` default onto every hub-emitted HTML
  surface; Ed25519 key files close the chmod-after-write TOCTOU and the cross-process keygen race;
  enrollment 401s distinguish `auth.invalid_token` from genuine `auth.enrollment_expired`; and
  `user:create --password` became an optional interactive prompt so secrets stop landing in argv.

### Fixed — CI greening — 2026-09-29

- `fcc56b8` format-only phpcs/unused-import greening of the corpus, `2f61e2e` re-blessed the S468
  LPT duration cache for Unit+Integration, `26f53c2` typed the federation 409 bind-conflict reason
  node for phpstan. No behavior changes.

### Fixed — auth audit: real logout revocation, race-free first-admin election, signup abuse limiter, bearer-only wire — 2026-09-28

- **Logout means revoke.** A `RefreshTokenRevocationService` jti registry
  (`auth_revoked_refresh_tokens`, migration 047) is written when logout is presented the refresh
  JWT and consulted on every `refresh()`: logged-out tokens, tokens of deleted users, and revoked
  jtis no longer mint pairs — the openapi logout promise became true.
- **First-admin TOCTOU closed** by a race-free election on a one-row `auth_signup_guard` sentinel
  (migration 047) with read-back verdict inside the registration transaction — two simultaneous
  bootstrap signups can no longer both self-elect (residual shape is fail-safe: zero admins, never
  two).
- **Signup abuse bounded:** DB-backed global signup limiter (`rate_limiter.signup`, 3/3600 s per
  real client IP, counting every attempt BEFORE the Argon2id work) plus a `HUB_SIGNUPS_ENABLED`
  gate answering 403 `auth.signups_disabled`; unknown-user logins pay a dummy hash so response
  time cannot enumerate accounts; passwords are capped at 4096 chars; JWT `nbf` is enforced.
- **OAuth reuse detection un-gutted:** `pruneExpired` now retains revoked rows for 1 day — the
  60 s reaper had been deleting the very evidence reuse detection reads.
- **Contract codes on every auth failure** (`auth.invalid_credentials`, `auth.missing_credentials`,
  `auth.invalid_token`, `validation_failed`) via `Response::error`, legacy `message` retained; and
  the dead session-cookie surface (read/clear of cookies nothing ever set) was deleted with its
  dead helpers — the hub auth API is bearer/body-only end to end.

### Changed — web-ui repin: `@phlix/ui` v0.99.6 → v0.99.7 tag tarball — rebuilt bundle verifies byte-identical — 2026-09-25

- **The `@phlix/ui` pin advances to the `v0.99.7` release-tag tarball** (tag object `da9f1625…`,
  peeling to commit `bc1d29bf…` — verified against the live tag ladder before the bump; fetched
  bytes `sha256 c7c3970c…5888f1`, stable across two independent downloads). What the release
  carries, per its tag range (ui #427 + #428): the internal re-pin of `@phlix/contracts`
  `#v0.5.1` → `#v0.5.2` (the registry docblock-coordinate/verify:cites lane — registry JSON held
  byte-identical at 202 codes), the version-literal bump `0.99.4` → `0.99.7`, a `.gitattributes`
  LF shield added upstream, and docblock/test-file refreshes only.
- **Lock churn is six lines, five of them the known #320 set.** `web-ui/package-lock.json` changes:
  the dependency-spec string, the `node_modules/@phlix/ui` `resolved` + `integrity` pair, and the
  transitive `@phlix/contracts` spec text the new tarball's manifest declares. The sixth line is
  the lock's `@phlix/ui` `version` field `0.99.4` → `0.99.7`: the known version-literal skew is
  RETIRED by the release itself — v0.99.7 is the first ui tag whose package.json finally tracks its
  tag, and the lock now matches the installed manifest instead of inheriting the stale literal.
  The `@phlix/contracts` RESOLVED entry stays untouched (`97bcda06` v0.4.6-committish, divergence
  pre-#317): `npm ci` installs the lock verbatim, the installed contracts bytes are unchanged by
  this bump, and a deliberate re-resolve remains a future lane's call.
- **The rebuilt bundle is byte-identical to the committed one.** Three consecutive
  `npm ci && npm run build` runs on the CI-pinned node 24.20.0 (npm 11.19.0,
  `NPM_CONFIG_USERCONFIG=/dev/null`) are byte-identical to each other (S253 gate honored) and —
  measured, not assumed — identical to the committed `public/assets/app/` corpus: 210 tracked files
  before and after, zero renames, zero content diffs. Explanation verified by direct tarball
  comparison: the whole `dist/` delta between tags is one `.d.ts` docblock string
  (`routeGateServer.d.ts`, v0.5.1→v0.5.2 wording), which type-checks but never enters the bundle.
  The served SPA therefore changes not one byte at this pin — the pin advance is provenance, the
  lock is the record.
- **`web-ui/tests` green on the new pin: 31/31** under `node --test` (`npm test`), including the
  registry-parity drift guard.
- **S181 pin-skew posture.** This bump lands the hub row at the live newest `@phlix/ui` tag
  (STALE → OK). Windows/tizen/mobile/ui-repo already carry the newest `@phlix/contracts` `v0.5.2`;
  server/windows/tizen stay STALE on ui at v0.99.6 until their own repin lanes land — the known
  cascade shape, visible by design, never masked.
- **Zero PHP changes** (`src/`, `tests/`, `scripts/`, `openapi.yaml` untouched); redocly surface and
  route snapshot unchanged.

### Changed — last named residual promoted: subdomain 404 `SERVER_NOT_FOUND` gains the `server.not_found` code channel — 2026-09-24

- **Closes the residual named by the wave-2 entry below.** The registry lane ran first
  (contract-first): `@phlix/contracts` PR #80 extended the `server.not_found` docblock coords to
  name hub `SubdomainController.php:126` as the sanctioned reuse target, with the text-field
  caveat. Wire vocabulary unchanged there — 202 codes, `dist/error-codes.json` byte-identical
  (md5 `b919685d3816940fc76f2f67c9b9eee2`), no new tag, so this repo's fixture and PIN files are
  untouched.
- **Additive code attach in the #321 promotion idiom:** the allocation 404 now emits through
  `Response->error(404, 'server.not_found', 'SERVER_NOT_FOUND', ['message' => …])` — the legacy
  SCREAMING literal stays byte-identical in the `error` TEXT, the dotted twin rides `code`, and
  the exception message threads through `message` unchanged. The wire-law scan sees the inline
  literal; `ErrorCodesContractTest`, the vendored fixture, and the openapi `Error.code` enum
  already covered the code — no spec or fixture edits needed.
- **Whole-frame pin:** `ErrorPromotionFramesTest::testSubdomainNotFoundFrameCarriesRegisteredTwinCode`
  asserts exact status + decoded key order + byte-exact serialized body. The
  `SubdomainController` class docblock now states complete registry coverage (the stale
  "stays text-only" sentence retired with the site's promotion).
- **Consumers:** string-matching `SERVER_NOT_FOUND` in the `error` TEXT keeps working unchanged;
  code-matching consumers may now match `server.not_found` — the same twin the ServerController
  404s carry.

### Changed — wave-2 deferred emit: `alexa.*` flip, 401-gate promotions, claim `Bad Request` codes — 2026-09-24

- **Completes every family #318 deferred.** Registry authority: `@phlix/contracts` v0.5.1 vendored
  fixture (202 codes) — no pin change, no registry gap; every emitted code was verified registered
  before shipping, and the wire law now sees the whole promoted set.
  - **Alexa flip (the registry caveat is now spent).** `AlexaSignatureMiddleware::reject()` no
    longer puts the 14 `ALEXA_*` literals on the `code` channel: it maps them through the new
    public `REJECTION_CODE_MAP` const and emits `{error:'ALEXA_X', code:'alexa.y'}` — the exact
    enrollment-flip dual-placement shape from #318, key order unchanged. `ChainVerification` keeps
    producing SCREAMING internally (it is an internal type, not a wire frame); log and audit rows
    deliberately keep the SCREAMING form (historical value space), and the auditor interface's
    docblock now names where each form lives. The variable-channel the wire law could not see is
    covered by a dedicated law test.
  - **401-gate promotions.** `SubdomainController` (13 frames: 3×`missing_server_id`, 2×header
    `auth.required`, and the four per-message JWT arms ×2 — `auth.required` /
    `auth.enrollment_expired` / `auth.server_mismatch` per the registry's planned-target wording),
    `RelayController` (6 JWT/missing-id frames + the 426 `UPGRADE_REQUIRED` steer gains the
    `relay.ws_http_endpoint` twin its ClientMount sibling has carried since #318), and
    `ClientMountController` (`missing_server_id`). The dead `unauthorized()`/`errorResponse()`
    helpers are deleted so every code rides an inline, scan-visible literal.
  - **Claim `Bad Request` trio.** `ServerClaimController` newClaim's `ClaimRequest::fromPayload`
    shape rejection gains `invalid_payload` (registry usage: body-document parse contract), the
    two missing-required-part gates gain `invalid_request` (registry usage: route/field absent —
    same shape as the existing InviteLink/QuickConnect precedents). Text kept byte-identical;
    code additive.
- **New law: `AlexaRejectionCodeMapLawTest`.** Four laws over the mapping table the literal wire-law
  scan cannot see: (1) book-keeping pin that the map is EXACTLY the 14 registry-sanctioned pairs;
  (2) every dotted twin is present in the vendored contracts fixture; (3) anti-drift — every
  `'ALEXA_*'` string literal in `AlexaSignatureMiddleware.php` + `ChainVerification.php` is a map
  key and every key is still produced (token-based scan, comments excluded); (4) representative
  whole-frame pins (header-missing, SSRF-reject, empty-body, recorded-Amazon expiry, stale
  timestamp, fail-closed catch arm) with exact status + decoded key order + byte-exact serialization.
  `AlexaSignatureMiddlewareTest::assertRejected` now checks BOTH channels for all 14 guards.
- **Whole-frame pins for every wave-2 promotion** added to `ErrorPromotionFramesTest`: all 13
  Subdomain sites × arms, all 7 Relay frames (incl. the 426), the ClientMount 400, and the claim
  trio — every frame asserted as exact decoded array + exact serialized body.
- **Existing assertions re-anchored honestly, none weakened**: the three direct `$decoded['code']`
  guard-identity checks in the Alexa suites now read the `error` TEXT channel (where the precise
  literal lives post-flip); the auditor-side expectations stay SCREAMING unchanged; route-manifest
  and rate-limit suites untouched and green.
- **Residual, named:** `SubdomainController`'s 404 `SERVER_NOT_FOUND` frame stays text-only — the
  registry carries no `server_not_found`-family code for that semantic (`server.not_found` is
  server-directory-shaped and its docblock does not name this gate); inventing a mapping was not
  honest, so the site waits for a registry lane. Alexa *audit/logger* vocabulary intentionally
  unchanged (documented above). openapi `/alexa/skill` 400 description updated to the dual-placement
  frame; the `Error.code` enum already covered every emitted code.
- **Consumers:** the 14 dotted `alexa.*` codes were already IN the 202-code registry at v0.5.0/v0.5.1,
  so the ui/tizen/windows catalogs need no change (verified: ui `errors.ts` carries all 14).

### Changed — web-ui repin: `@phlix/ui` v0.99.5 → v0.99.6 tag tarball + rebuilt committed bundle — 2026-09-24

- **The `@phlix/ui` pin advances to the `v0.99.6` release-tag tarball** (tag object `7d0b71d1…`,
  peeling to commit `98a5bf38…` — verified against the live tag ladder before the bump). What the
  release carries, per its tag message: the W4 error catalog (202 codes × 7 locales), the
  login/signup/fetchUser error-code consumers, the player's `AccessScheduled` legacy-text match,
  and the internal re-pin of `@phlix/contracts` `#v0.5.0` → `#v0.5.1` (the W1b registry expansion).
- **Minimal lock churn, as required.** `web-ui/package-lock.json` changes are the dependency-spec
  string, the `node_modules/@phlix/ui` `resolved` + `integrity` pair, and the transitive
  `@phlix/contracts` spec text the new tarball's manifest declares. The lock's `version` field
  keeps the known `0.99.4` skew (the ui repo's package.json version literal never tracks its
  release tags; the tag itself is the truth), and the `@phlix/contracts` RESOLVED entry is
  unchanged — the declared-spec-vs-resolved-committish divergence predates this pin (v0.4.7 edge
  over a `97bcda06` v0.4.6 resolution since #317) and `npm ci` installs the lock verbatim, so no
  new drift class is introduced here; a future lane that wants v0.5.1 bytes in the bundle should
  re-resolve deliberately.
- **Committed bundle rebuilt CI-faithfully.** Three consecutive `npm ci && npm run build` runs on
  the CI-pinned node 24.20.0 (npm 11.19.0, `NPM_CONFIG_USERCONFIG=/dev/null`) are byte-identical
  (S253 gate honored); the `index.html` diff is pure hashed-name swaps and the tracked corpus under
  `public/assets/app/` is 210 files, same as before the bump.
- **`web-ui/tests` green on the new pin: 31/31** under `node --test` (`npm test`), including the
  registry-parity drift guard — v0.99.6's locale set still matches the hub's `SUPPORTED_LOCALES`
  minus `en`, so the i18n seam from #317 needs no follow-up here.
- **S181 pin-skew posture.** Run before this PR (CI-faithful seams: the three external
  `package.json`s curled from master + live `ls-remote` tag ladders): all four ui pinners
  (hub/server/windows/tizen) STALE at v0.99.5 vs live newest v0.99.6; contracts rows OK where
  pinned (windows/tizen/mobile/ui-repo at v0.5.1), hub's contracts row ABSENT-by-design. After the
  bump the hub row goes OK; server/windows/tizen stay STALE until their own repin lanes land — the
  known cascade shape, visible by design, never masked.
- **Zero PHP changes** (`src/`, `tests/`, `scripts/`, `openapi.yaml` untouched); redocly surface and
  route snapshot unchanged.

### Changed — W3 emit-wave: error-code-first wire — registry codes on `code`, legacy SCREAMING parked in `error` text — 2026-09-23

- **The hub now speaks the `@phlix/contracts` error-code vocabulary on the wire.** Doctrine:
  registered stable codes in `code`, English text as debug fallback in `error`. This is the hub
  half of the wave the registry's caveats named ("rides the error TEXT field today; promote to the
  code channel") — every promoted frame keeps its legacy SCREAMING literal byte-identical in the
  `error` TEXT field, so today's string-matching clients (mobile et al.) keep matching while
  protocol-aware clients (ui) move to `code`.
  - `ServerClaimController`: protocol gate 400 → `hub.protocol_unsupported`; the claim 401 flips
    `UNAUTHENTICATED` from the `code` channel to the text channel and `code` carries the dotted
    forward form `auth.unauthenticated` (registry dual-placement note); `mapError` arms gain
    `claim.code_not_found` / `claim.code_expired` / `claim.code_already_claimed` /
    `hub.protocol_unsupported` / `server.key_invalid` / `hub.internal_error` (default 500).
  - `ServerController`: both protocol gates → `hub.protocol_unsupported`; the four "Server ID
    mismatch" 403s → `auth.server_mismatch`; the info 404 and `mapError`'s `SERVER_NOT_FOUND` arm →
    `server.not_found` (registered reuse-target twin); `mapError` gains `auth.enrollment_expired`
    and `hub.internal_error`.
  - `HubProtocolMiddleware` 400 → `hub.protocol_unsupported`.
  - `EnrollmentJwtMiddleware::unauthorized()`: `ENROLLMENT_TOKEN_EXPIRED` moves from `code` to the
    `error` text; `code` carries `auth.enrollment_expired`.
  - `ServerProxyController`: its six already-dotted flat error frames now route through the shared
    helper with byte-identical output; the two nested `error:{code,message}` shapes are untouched
    wire forms, and bare-snake registered codes everywhere else stay exactly as-is (they ARE the
    registry — no dot-ification of wire values).
- **`Response::error(int $status, string $code, string $message, array $extra = [])`** and
  **`Response::errorBody(string $code, string $message): string`** (compact, byte-compatible
  relay-frame JSON) are promoted into `src/Http/Response.php` as the estate's single error-envelope
  home; the duplicated private `errorBody()` in `RelayProxyManager`/`RelayProxyBridge` is deleted
  and their four-plus-one call sites now use the shared helper.
- **Vendored vocabulary + wire law.** `tests/fixtures/contracts/error-codes.json` is the byte copy
  of `dist/error-codes.json` from the `@phlix/contracts` **v0.5.1** tag (202 codes / 37 domains;
  tag peel `e3c14f07…`), pinned by `tests/fixtures/contracts/error-codes.PIN` + a hardcoded
  lockstep constant — the mcp-scopes law reproduced (anti-vacuity floor ≥147 asserted BEFORE any
  comparison, generator-marker fixture-honesty check). New `ErrorCodesContractTest` additionally
  scans `src/` statically: every literal reaching a `code`/`error_code` wire field (array-entry,
  `Response::error()` arg-2, `Response::errorBody()` arg-1) must exist in the fixture; the
  documented whitelist is EMPTY, and a red-green self-proof points the scanner at a synthetic
  planted unknown code so the gate can never rot into `assertSame([], [])`. Variable-passing sites
  (`AlexaSignatureMiddleware::reject()`'s 14 `ALEXA_*` codes, JSON-RPC integers, OAuth `code`
  values) are documented scan limits — the `alexa.*` flip is its own deferred wave per the
  registry's note.
- **OpenAPI enum pin.** `components.schemas.Error.code` now carries the full 202-member registry
  enum; new `ErrorCodesOpenApiEnumContractTest` pins it whole-list/ordered/exact to the fixture
  (the S260 McpScope precedent, same line-by-line YAML reader — no `yaml` ext in CI).
- Deferred, named for the next wave: the Subdomain/Relay/ClientMount 401-gate `UNAUTHORIZED`/
  `MISSING_SERVER_ID` text traps (registry lists them as *planned targets* needing per-message
  mapping onto `auth.required`/`auth.enrollment_expired`/`auth.server_mismatch`/`missing_server_id`)
  and the claim controller's bare `Bad Request` frames (no registry caveat names them).
- `scripts/parallel/test-durations.json` re-blessed for the two new test files (S458 guard).

### Added — web-ui i18n seam: `@phlix/ui` messages wiring + v0.99.5 tag pin — 2026-09-23

- **The `@phlix/ui` messages seam is now wired in the hub's `/app` SPA.** `web-ui` booted
  `createPhlixApp()` with no `messages` config — the config-time i18n seam was vendored but
  unreachable from the hub's own portal (estate i18n audit finding). New `web-ui/src/i18n/`
  mirrors the proven Tizen client: priority explicit → `VITE_PHLIX_LOCALE` → `navigator.language`
  → `'en'`, BCP-47 parsing with the region-aware `pt*` → `pt_BR` rule, and a locale registry over
  the six estate bundles (`es`/`fr`/`de`/`it`/`pt_BR`/`ja`) that `@phlix/ui` exports from its main
  entry — nothing to re-vendor, so ui stays the catalog SSOT through the pin. `'en'` ships a
  deliberately EMPTY override and ui's `mergeMessages` makes an empty override identical to an
  absent one, so English rendering is unchanged (the `index.html` bundle diff is pure hashed-name
  swaps); the locale resolves once at config time (no runtime switcher, per estate doctrine).
  The `@phlix/ui` pin advances `v0.99.4` → the **`v0.99.5` release-tag tarball** — a tag, never a
  raw sha, because S181's `ui-pin-skew` job grades only pins whose ref is a live release tag and
  reddens anything else. The committed `public/assets/app` bundle is rebuilt with it and three
  consecutive builds on the CI-pinned node 24.20.0 (npm 11.19.0) are byte-identical (S253 gate).
  New `web-ui/tests/` suite runs under `node --test` with zero new dependencies: an end-to-end
  proof against the real `@phlix/ui` bundle that a client override reaches rendered strings
  (ZZZ-TEST pin, omitted-messages default pin, es-flip pin), the resolver table, merge-semantics
  pins, and a registry-parity drift guard against future ui locale additions. No PHP changed.

### Changed — W111 (cs47 hub · leg 3): route-manifest CONTENT regen — fence MOVES 404→410 — 2026-09-16

- **cs#47 cascade leg 3 (hub) — a CONTENT regen, the successor of cs#43 and the deliberate contrast
  with the cs#44/cs#45 provenance pins.** The phlix-server span since the last pin carries S518's six
  new routes (quick-connect initiate/status/token/approve plus the telemetry pair): the Application
  wire-guard set grows 367 → 373, WebPortal holds 48, the shared rails hold 11, and the union grows
  **404 → 410** — so the `sha256` fence **moves** (the cs#43 rule: a real content change must move it;
  a held fence here would itself be the alarm). Regenerated in-commit with the S332 dumper booted
  against a read-only phlix-server checkout at the era tip and verified with its `--check` gate
  (byte-identical), then re-vendored the contracts export fixture byte-for-byte from merged
  `@phlix/contracts` master (regen #34 — provenance carries the same server tip → S280 parity green).
  Gate pins advance in the same commit: `S332_EXPECTED_SERVER_SOURCE_SHA` in `ServerProxyControllerTest.php`;
  in the S280 parity test the docblock vendored-export md5, the Application/WebPortal breakdown counts
  (now 373 + 48 − 11 = 410), the survival-token sha/count suffix, and the lane ritual token constant
  (renamed to this wave; two code homes estate-wide, as ever) rotate. The consequence this leg exists
  to retire: the `Server Route Snapshot Currency` job has been CONTENT-RED on hub since S518 merged
  (live 410 vs vendored 404 — drift exactly S518's six routes, proven by REVIEW-1); it goes GREEN again
  with the content digest equal and `source_sha` matching live master (no lag warning). The S107 deny
  enumeration re-derives from the grown snapshot UNCHANGED — still 15 routes meet the four inclusion
  criteria; none of the six new tuples is a write verb under an allowlisted GET read prefix. Hub request
  surface unchanged. No new migration appears this wave (cs legs add none).

### Changed — W85 (cs45 hub · wave closer): route-manifest PROVENANCE re-pin — fence HELD 404 + `@phlix/ui` web-ui pin advanced to v0.99.3 — 2026-09-13

- **cs#45 cascade closer (leg 7/7) — a pure PROVENANCE re-pin, the mirror of cs#44
  and the deliberate contrast with cs#43.** The phlix-server span since the last pin
  is **bundle-only** — no route-registration file and nothing under the server's
  `include/` or `src/` moved (barrier-proven at dispatch: the two-dot diff over
  those trees is empty; the span is a web-ui dependency re-pin). So the vendored
  route snapshot's `[method, path]` tuples are byte-for-byte identical and the
  `sha256` fence **HELDS** — a held fence here is the correct signal that no content
  moved (the cs#43 rule read from the other direction). Only the embedded
  `source_sha` provenance advances to the current phlix-server master tip;
  regenerated in-commit with the S332 dumper booted against a live phlix-server
  checkout at the era tip (`route_count=404`, fence unchanged, `source_sha` set to
  that tip). Re-vendored the contracts export fixture byte-for-byte from merged
  `@phlix/contracts` master (untagged regen #32; provenance carries the same server
  tip → S280 parity stays green). Gate pins advance in the same commit:
  `S332_EXPECTED_SERVER_SOURCE_SHA` in `ServerProxyControllerTest.php`; in the S280
  parity test the docblock vendored-export md5, the Application/WebPortal breakdown
  counts (367 + 48 − 11 = 404, HELD), the survival-token sha/count suffix, and the
  lane ritual token constant (renamed to this wave; two code homes estate-wide, as
  ever) rotate. Hub request surface unchanged.
  **Carried in the same closer (coordinator ladder option (ii), subsuming the parked
  standalone repin PR): the hub `web-ui` `@phlix/ui` archive tarball pin advances to
  the tag every other consumer already names (v0.99.3)**, with the lockfile
  `resolved`/`integrity` refreshed by `npm install --package-lock-only` under the
  pinned node toolchain — the lock `version` field also legitimately moves to the
  tarball's declared manifest version (this tarball declares it; the prior one did
  not — the pinning law keys on `resolved`/`integrity`, never on that field). The
  committed `public/assets/app/` SPA bundle was REBUILT under node 24.20.0 and the
  rebuild measures byte-identical to the committed bundle (the upstream release was
  version-field-only, drift-0), so the bundle is honestly NOT part of this commit —
  two web-ui files moved, nothing more. The `UI Pin Skew` grade and the
  `SPA Bundle Build + Compare Gate` both go green on this tree as a result. No new
  migration appears this wave (cs legs add none).

### Changed — W83 (cs44 hub · wave closer): route-manifest PROVENANCE re-pin — fence HELD 404 + `@phlix/ui` web-ui pin advanced to v0.99.2 — 2026-09-13

- **cs#44 cascade closer (leg 7/7) — a pure PROVENANCE re-pin, the mirror of cs#42
  and the deliberate contrast with cs#43.** Contrast with the prior wave, where the
  fence moved because S240 added rails: here the phlix-server span since the last
  pin is **bundle-only** — no route-registration file and nothing under the server's
  `include/` or `src/` moved (barrier-proven at dispatch: the two-dot diff over
  those trees is empty). So the vendored route snapshot's `[method, path]` tuples are
  byte-for-byte identical and the `sha256` fence **HELDS** — a held fence here is the
  correct signal that no content moved (it is the cs#43 "a held fence would itself be
  the alarm" rule read from the other direction). Only the embedded `source_sha`
  provenance advances to the current phlix-server master tip; regenerated in-commit with
  the S332 dumper booted against a live phlix-server checkout at the era tip
  (`route_count=404`, fence unchanged, `source_sha` set to that tip). Re-vendored the
  contracts export fixture byte-for-byte from merged `@phlix/contracts` master (untagged
  regen #31; provenance carries the same server tip → S280 parity stays green). Gate
  pins advance in the same commit: `S332_EXPECTED_SERVER_SOURCE_SHA` in
  `ServerProxyControllerTest.php`; in the S280 parity test the docblock vendored-export
  md5, the Application/WebPortal breakdown counts (367 + 48 − 11 = 404, HELD), the
  survival-token sha/count suffix, and the lane ritual token constant (renamed to this
  wave; two code homes estate-wide, as ever) rotate. Hub request surface unchanged.
  **Carried in the same closer (coordinator ladder option (ii)): the hub `web-ui`
  `@phlix/ui` archive tarball pin advances to the tag every other consumer already
  names**, with its lockfile resolution/integrity refreshed and the committed
  `public/assets/app/` SPA bundle rebuilt under the pinned node toolchain — the
  standalone web-ui repin lane's consequence-ops folded into currency (cs20 precedent).
  The `UI Pin Skew` grade and the `SPA Bundle Build + Compare Gate` both go green on this
  tree as a result. No new migration appears this wave (cs legs add none).

### Fixed — S489 (s489hub · hardening): the pin-skew reporter now RE-DERIVES its per-package consumer sets — contract-only pinners are no longer invisible — 2026-09-13

- S181 shipped `CONSUMERS` as the hand-written four `@phlix/ui` pinners and the `@phlix/contracts` sweep silently reused
  exactly those four files, so `phlix-mobile-client` — which pins `@phlix/contracts` and no `@phlix/ui` at all — had no
  verdict row: the live report measured 8 rows and could never see mobile drift stale, the precise shape of the v0.4.5
  era that S11-tail once fixed by hand. The constant is now `CONSUMER_PROBES` — the declared fetch universe (the four,
  plus `phlix-mobile-client` and the two self-referential package repos `phlix-ui`/`phlix-contracts`, all fetched by the
  same anonymous raw mechanism, so `ci.yml` needed no edit) — and the per-package CONSUMER SET is re-derived from the
  fetched bytes on every run by the existing key-first/alias-value enumerator. A summary line printed under the table
  shows exactly what was derived; `@phlix/contracts.required_in` now names the estate client apps measured to pin it
  (windows, tizen, mobile), so a pin that vanishes from a real consumer is a blocking MISSING row while hub/server and
  the meta-repos keep their non-blocking ABSENT rows — the landmine's "absent and expected" vs "absent and a regression"
  split. Red-on-unknown is carried by the `(extra)` override route, now proven for a planted CONTRACT-ONLY synthetic
  pinner in both the UNMATCHED and the stale-graded shape; the `@phlix/ui` four's rows are byte-stable. Guard battery
  18 → 26 methods; the positive control's moved denominators (3→6 `github:` classifications, explicit contracts-OK and
  ABSENT row counts) were updated to the derived reality, never relaxed.
- Coordinator add-on (W82 pin wave): `web-ui` repinned `@phlix/ui` v0.99.1 → v0.99.2; the committed bundle under
  `public/assets/app/` was rebuilt from the refreshed lockfile (`npm ci && npm run build`, verified byte-reproducible
  across consecutive builds on node 24.19.0 for the SPA gate). The lock refresh also had to force `@phlix/contracts`
  to re-resolve: `npm install` had moved the nested spec to `#v0.4.6` while leaving the locked resolution at the stale
  pre-S234-era commit — `npm update @phlix/contracts` pinned it to `97bcda06`, the peeled `v0.4.6` tag, matching the
  mobile lock's recorded resolution.

### Added — S181 (s181hub · CI gate): the estate's `@phlix/ui` tag pins are now enumerated and skew-graded on every push and every night — 2026-09-12

- Four consumers pin `@phlix/ui` by tag on TWO syntaxes (archive tarball URL in the server/hub `web-ui`,
  `github:` shorthand in windows/tizen), and S181 measured the windows pin 17 minors behind with every
  gate green — the skew then WIDENED inside a single day because every sweep and runbook to date could
  only see one form. `scripts/report-ui-pin-skew.php` is the reporting mechanism the step asked for: one
  command sweeps hub's own `web-ui/package.json` from disk plus the three sibling consumers' package.json
  (anonymous raw fetches, no token — the cross-repo-paths doctrine), discovers pins KEY-first across all
  four dependency sections with a value-based alias scan on top, classifies each into the two known
  syntaxes, and grades every pin against `git ls-remote --tags` LIVE — a pin is STALE only relative to
  what `phlix-ui` released today, never relative to a baked-in figure, because every version number
  written into the step text rotted within weeks. The `@phlix/contracts` pins riding in the same files
  are enumerated on the same syntaxes for free (the block's "cover both packages or say why not"); their
  absence in a consumer prints a non-blocking ABSENT row so blind spots stay visible without gating a
  shape the estate has not adopted. Nothing is ever silently 3-of-4: an unreadable source, an empty tag
  ladder, a vanished required pin, a branch/prerelease ref, or a syntax the classifier does not know are
  all red with `::error::` annotations — a reporter that cannot measure does not report green. Wired as
  the `UI Pin Skew` job in `.github/workflows/ci.yml` on push+PR **and** a new workflow-level nightly
  `schedule:` (GitHub triggers are workflow-level, so pins moving on OTHER repos' clocks are caught
  between pushes here; the honest cost is one extra full CI pass per night). `UiPinSkewReporterTest`
  drives the script by execution with planted fixtures — zero-skew green, planted v0.81.0 computed to
  "4 release(s) behind" and red, a planted third-syntax fifth pin reported UNMATCHED not dropped, alias
  keys named, vanished required pin loud; `UiPinSkewCiWiringTest` parses the workflow (comment-stripped)
  and reddens on job deletion, check-name drift, dropped fetches, a severed fetch→script join,
  `needs:`/`continue-on-error` neutering, loss of the schedule, or the re-introduction of a path filter.
  Live skew measured ZERO at ship time (all four pins at the then-newest tag), so the check is green on
  the day it lands and red-ability lives in the planted fixtures. No pin was bumped anywhere; unifying
  the two syntaxes remains a PROPOSAL, not this change.

### Added — S468 (s468hub · CI guard): the committed LPT duration cache is now suite-guarded against silent drift — 2026-09-11

- `scripts/parallel/test-durations.json` is the packing input the parallel PHPUnit runner reads at CI
  time; its own docblock says it "must track the suite", and a Unit file with no cache entry is packed
  at cost 0.0 — yet nothing re-derived the inventory and compared it with the cache, so the input could
  rot silently while CI stayed green. `tests/Unit/Support/DurationCacheTracksSuiteTest.php` closes the
  window: it re-walks the Unit inventory with the exact phpunit.xml grammar (every `Test.php` under
  `tests/`, excluding `tests/Integration` and `tests/E2E`) and fails on both directions of key-set
  divergence — a file the suite runs with no duration entry, and a cache key with no file behind it,
  which only a hand-edit or an unblessed deletion can create. Every drift failure prints the runner
  docblock's regenerate incantation verbatim, and the incantation is pinned against the docblock in
  both directions so a rewrite of the sanctioned repair reddens the guard instead of stranding it.
  Duration skew and provenance recency are deferred deliberately and recorded as such in the guard:
  a skew check needs a fresh serial profile (box-clock timings asserted inside the suite — the flake
  class the estate refuses), and the provenance stamp is a short sha no default-depth CI checkout can
  resolve for an ancestry test. Non-vacuity is proven in-suite (both classifiers mutate the real parsed
  data and must report exactly the planted key; a transient on-disk probe test file must be seen by the
  walk, missed by the cache and named by the classifier, then restored to an empty diff) — the
  "nothing matched" defence carries its own guards. The new guard file's own cache entry was added with
  bless's own per-file computation (junit `@time` sum, rounded), not a full-suite regen, so no foreign
  duration was rewritten on this box's clock.

### Changed — W81 (cs43 hub · wave closer): route-manifest CONTENT regen — fence moves 402→404 — 2026-09-12

- **cs#43 cascade closer (leg 7/7).** Contrast with cs#42 (a pure provenance re-pin where the fence
  held): phlix-server S240 merged two **ADDITIVE** query-param rails — `GET /api/v1/music/artist?name=`
  and `GET /api/v1/music/album?name=` — while keeping the legacy `/music/artists/{mbid}` +
  `/music/albums/{mbid}` path rails served. The vendored route snapshot therefore **grows 402 → 404**
  and the `sha256` fence **moves** (it is re-derived from the route list, so a real content change must
  move it — a held fence here would itself be the alarm). Regenerated in-commit with the S332 dumper
  booted against a live phlix-server checkout at the era tip: `route_count=404`,
  `sha256=97d6e62ea523400583853dafe01e3003eaef2cadb834329db8189cf089e13e7e`, `source_sha` set to that era tip.
  Re-vendored the contracts export fixture byte-for-byte from merged `@phlix/contracts` master
  (untagged regen #30; provenance carries the same server tip → S280 parity stays green). Gate pins
  advance in the same commit: `S332_EXPECTED_SERVER_SOURCE_SHA` in `ServerProxyControllerTest.php`; in
  the S280 parity test the docblock vendored-export md5, the Application/WebPortal breakdown counts
   (now 367 + 48 − 11 = 404), the survival-token sha/count suffix (`@404-` plus the
   era sha), and the lane ritual
  token constant rotate to this wave's value (two code homes estate-wide, as ever). Hub request
  surface unchanged; the S107 deny set is re-derived from the snapshot (15 of 404 routes meet the
  inclusion criteria and stay asserted denied). Untagged wave.

### Changed — W79 (cs42 hub · wave closer): pure currency re-pin — 402 tuples, fence held — 2026-09-12

- **cs#42 cascade closer (leg 7/7).** This era the upstream span on phlix-server master is four
  commits of SyncPlay bridge/worker/room and WebSocket plumbing work, a catalog-pin bump and an
  AGENTS.md theming paragraph (an empty diff on the two route-bearing guard-constant files), so the
  route snapshot is a **pure provenance refresh**, not a content change: the vendored server snapshot
  advances its recorded source-sha pin to the current master tip while the route count stays at 402
  and the route-set sha256 fence is byte-for-byte identical to the previous wave — the dumper was
  re-run against a live server checkout at the era tip and reproduced the committed snapshot
  byte-identically apart from that one provenance line.
  Re-vendored the contracts export fixture byte-for-byte from merged `@phlix/contracts` master
  (untagged regen #29; its provenance now carries the same server tip, so its tuple set still
  matches the hub snapshot exactly — the S280 parity gate asserts the two fixtures pin the *same*
  server sha and will not stay green if they drift). Gate pins advance in the same commit: the S332
  expected source-sha in `ServerProxyControllerTest.php`; in the S280 parity test the docblock
  vendored-export md5, the survival-token sha/count suffix, and the lane ritual token constant
  rotate to this wave's value (two code homes only, as ever). Hub request surface unchanged.

### Changed — W75 (cs41 hub · wave closer): pure currency re-pin — 402 tuples, fence held — 2026-09-12

- **cs#41 cascade closer (leg 7/7).** This era the upstream span on phlix-server master is one
  merge confined to the parallel-suite junit-merge tooling, its two new guard tests and
  changelog/release-journal prose (an empty diff under the route-surface directories), so the route
  snapshot is a **pure provenance refresh**, not a content change: the vendored server snapshot
  advances its recorded source-sha pin to the current master tip while the route count stays at 402
  and the route-set sha256 fence is byte-for-byte identical to the previous wave — the dumper was
  re-run against a live server checkout at the era tip and reproduced the committed snapshot
  byte-identically apart from that one provenance line.
  Re-vendored the contracts export fixture byte-for-byte from merged `@phlix/contracts` master
  (untagged regen #28; its provenance now carries the same server tip, so its tuple set still
  matches the hub snapshot exactly — the S280 parity gate asserts the two fixtures pin the *same*
  server sha and will not stay green if they drift). Gate pins advance in the same commit: the S332
  expected source-sha in `ServerProxyControllerTest.php`; in the S280 parity test the docblock
  vendored-export md5, the survival-token sha/count suffix, and the lane ritual token constant
  (renamed to this wave's identifier, code-resident only; asserted 19-char, upper-alphanumeric, and
  absent from both vendored JSON files). No runtime behaviour changes; the SPA bundle is untouched.

### Changed — W72 (cs40 hub · wave closer): pure currency re-pin — 402 tuples, fence held — 2026-09-12

- **cs#40 cascade closer (leg 7/7).** This era the upstream span on phlix-server master is three
  merges confined to the test-teardown race guard, the parallel-runner verdict machinery and its
  support test, the untracked-journal cleanup and changelog prose (an empty diff under the
  route-surface directories), so the route snapshot is a **pure provenance refresh**, not a content
  change: the vendored server snapshot advances its recorded source-sha pin to the current master
  tip while the route count stays at 402 and the route-set sha256 fence is byte-for-byte identical
  to the previous wave — the dumper was re-run against a live server checkout at the era tip and
  reproduced the committed snapshot byte-identically apart from that one provenance line.
  Re-vendored the contracts export fixture byte-for-byte from merged `@phlix/contracts` master
  (untagged regen #27; its provenance now carries the same server tip, so its tuple set still
  matches the hub snapshot exactly — the S280 parity gate asserts the two fixtures pin the *same*
  server sha and will not stay green if they drift). Gate pins advance in the same commit: the S332
  expected source-sha in `ServerProxyControllerTest.php`; in the S280 parity test the docblock
  vendored-export md5, the survival-token sha/count suffix, and the lane ritual token constant
  (renamed to this wave's identifier, code-resident only; asserted 19-char, upper-alphanumeric, and
  absent from both vendored JSON files). No runtime behaviour changes; the SPA bundle is untouched.

### Changed — W70 (cs39 hub · wave closer): pure currency re-pin — 402 tuples, fence held — 2026-09-11

- **cs#39 cascade closer (leg 7/7).** This era the upstream span on phlix-server master is one
  packaging-and-installation merge confined to the install script, release-process and changelog
  journals, and one third-party clone pin-guard test (an empty diff under the route-surface
  directories), so the route snapshot is a **pure provenance refresh**, not a content change: the
  vendored server snapshot advances its recorded source-sha pin to the current master tip while the
  route count stays at 402 and the route-set sha256 fence is byte-for-byte identical to the previous
  wave — the dumper was re-run against a live server checkout at the era tip and reproduced the
  committed snapshot byte-identically apart from that one provenance line. Re-vendored the contracts
  export fixture byte-for-byte from merged `@phlix/contracts` master (untagged regen #26; its
  provenance now carries the same server tip, so its tuple set still matches the hub snapshot
  exactly — the S280 parity gate asserts the two fixtures pin the *same* server sha and will not stay
  green if they drift). Gate pins advance in the same commit: the S332 expected source-sha in
  `ServerProxyControllerTest.php`; in the S280 parity test the docblock vendored-export md5, the
  survival-token sha/count suffix, and the lane ritual token constant (renamed to this wave's
  identifier, code-resident only; asserted 19-char, upper-alphanumeric, and absent from both
  vendored JSON files). No runtime behaviour changes; the SPA bundle is untouched.

### Changed — W67 (cs38 hub · wave closer): pure currency re-pin — 402 tuples, fence held — 2026-09-11

- **cs#38 cascade closer (leg 7/7).** This era the upstream span on phlix-server master is two
  commits confined to CI workflow definitions, docker example files, helm chart value files, three
  support test files and changelog prose (an empty diff under the route-surface directories), so the
  route snapshot is a **pure provenance refresh**, not a content change: the vendored server snapshot
  advances its recorded source-sha pin to the current master tip while the route count stays at 402
  and the route-set sha256 fence is byte-for-byte identical to the previous wave — the dumper's
  `--check` mode confirms the committed snapshot is current against a live server checkout.
  Re-vendored the contracts export fixture byte-for-byte from merged `@phlix/contracts` master
  (untagged regen #25; its provenance now carries the same server tip, so its tuple set still matches
  the hub snapshot exactly — the S280 parity gate asserts the two fixtures pin the *same* server sha
  and will not stay green if they drift). Gate pins advance in the same commit: the S332 expected
  source-sha in `ServerProxyControllerTest.php`; in the S280 parity test the docblock vendored-export
  md5, the survival-token sha/count suffix, and the lane ritual token constant (renamed to this
  wave's identifier, code-resident only; asserted 19-char, upper-alphanumeric, and absent from both
  vendored JSON files). No runtime behaviour changes; the SPA bundle is untouched.

### Changed — W63 (cs37 hub · wave closer): pure currency re-pin — 402 tuples, fence held — 2026-09-11

- **cs#37 cascade closer (leg 7/7).** This era the upstream span on phlix-server master is a
  test-and-CI-only change (workflow definitions, one CI prerequisite script, three test files — an
  empty diff under the route-surface directories), so the route snapshot is a **pure provenance
  refresh**, not a re-dump: the vendored server snapshot advances its recorded source-sha pin to the
  current master tip while the route count stays at 402 and the route-set sha256 fence is
  byte-for-byte identical to the previous wave — the dumper's `--check` mode confirms the committed
  snapshot is current against a live server checkout. Re-vendored the contracts export fixture
  byte-for-byte from merged `@phlix/contracts` master (untagged regen; its provenance now carries the
  same server tip, so its tuple set still matches the hub snapshot exactly — the S280 parity gate
  asserts the two fixtures pin the *same* server sha and will not stay green if they drift). Gate
  pins advance in the same commit: the S332 expected source-sha in `ServerProxyControllerTest.php`;
  in the S280 parity test the docblock vendored-export md5, the survival-token sha/count suffix, and
  the lane ritual token constant (renamed to this wave's identifier, code-resident only; asserted
  19-char, upper-alphanumeric, and absent from both vendored JSON files). No runtime behaviour
  changes; the SPA bundle is untouched.

### Fixed — S467 (hub · code): runtime guidance strings now direct the CI npm-ci incantation instead of a bare `npm install` — 2026-09-11

- The S466 finding, code half. Five operator-facing strings told a reader to run `cd web-ui && npm install &&
  npm run build` when the SPA bundle is missing, but a bare install floats dependency resolution against the host
  `~/.npmrc`; the CI law (the `SPA Bundle Build + Compare Gate` and this repo's documented build command) is
  `NPM_CONFIG_USERCONFIG=/dev/null npm ci`. Aligned all five sites to that form, keeping each string's voice: the four
  `503 — Shared UI not built` responses in `SharedUiController::shell()` (HTML-entity `&&` preserved) and the
  `Vite manifest not found` exception in `ViteAssets::getEntryJsPath()` (backtick/literal `&&` preserved). Added
  `tests/Unit/Support/RuntimeNpmGuidanceStringsTest`, which pins every one of the five to the exact CI-true command
  frame and carries a planted-regression mutation control (revert any site to a bare install and the guard goes red).
  The bare `npm install` in the `SpaBundleCiWiringTest` / `McpE2ECiWiringTest` workflow prose is a deliberate
  counter-example and is left untouched. No behaviour change beyond the guidance text; no migration.


### Changed — W61 (cs36 hub · wave closer): pure currency re-pin — 402 tuples, fence held — 2026-09-11

- **cs#36 cascade closer (leg 7/7).** This era the upstream span on phlix-server master is a
  test-only change, so the route snapshot is a **pure provenance refresh**, not a re-dump: the
  vendored server snapshot advances its recorded source-sha pin to the current master tip while the
  route count stays at 402 and the route-set sha256 fence is byte-for-byte identical to the previous
  wave — the dumper's `--check` mode confirms the committed snapshot is current against a live server
  checkout. Re-vendored the contracts export fixture byte-for-byte from merged `@phlix/contracts`
  master (untagged regen; its provenance now carries the same server tip, so its tuple set still
  matches the hub snapshot exactly — the S280 parity gate asserts the two fixtures pin the *same*
  server sha and will not stay green if they drift). Gate pins advance in the same commit: the S332
  expected source-sha in `ServerProxyControllerTest.php`; in the S280 parity test the docblock
  vendored-export md5, the survival-token sha/count suffix, and the lane ritual token constant
  (renamed to this wave's identifier, code-resident only; asserted 19-char, upper-alphanumeric, and
  absent from both vendored JSON files). No runtime behaviour changes; the SPA bundle is untouched.

### Changed — S466 (s466hub · docs-only): SPA build instructions aligned to the CI npm-ci law — 2026-09-11

- Corrected `npm install` to `NPM_CONFIG_USERCONFIG=/dev/null npm ci` in the three places that instruct a
  reader to run the web-ui/spa build the same way the `SPA Bundle Build + Compare Gate` job does
  (`AGENTS.md`, `CLAUDE.md`, and the on-server Option B build step in `hub_deploy.md`, which follows a plain
  `git pull` with a committed lockfile and must not mutate it). Genuinely-install prose was left as-is: the
  Option A local flow in `hub_deploy.md` (a `@phlix/ui` version bump immediately before it requires lockfile
  regeneration), the git-tag bump gotcha in `CALIBER_LEARNINGS.md`, and skill docs that add new dependencies
  or install global tools. Lane token S466NPCIDOCSX9K7.

### Fixed — S461 (hub): the parallel runner's `nproc` probe degrades to the documented default-cores fallback on a partial `proc_open` failure instead of a fatal TypeError — 2026-09-11

- **`scripts/parallel/ParallelTestRunner.php` — the last real delta kept dirty in the s458 sandbox, harvested onto master, NOT a wholesale file copy:** master's newer
  `elements()` DOMNodeList snapshot, `$load[$lightest]` LPT fix and `array_values()` return stayed. `detectCores()` now guards the nproc probe pipe —
  `$probe = is_resource($pipes[1]) ? (string) stream_get_contents($pipes[1]) : '';` plus a conditional `fclose` — so a `proc_open` partial-failure (a descriptor that
  fails to open yields null in `$pipes`) degrades to the documented default-cores fallback instead of a fatal TypeError under `strict_types`; and the bucket-done
  report line casts its array key to `(int) $id` at the sprintf `%d` boundary.
- **`psalm.xml` (main leg, `errorLevel 1`, no baseline) reported the shipped guard as `RedundantCondition`/`TypeDoesNotContainType` and the cast as
  `RedundantCastGivenDocblockType`** — psalm models `proc_open` pipes as always-resource — so three statement-scoped inline `@psalm-suppress` comments with rationale
  keep the leg green; the suppresses cover the static-model gap, not a runtime defect.
- **New pin: `tests/Unit/Support/ParallelRunnerPipeGuardWiringTest` (7 tests, 21 assertions).** A behavioural null-pipe test is not honestly constructible
  (`detectCores` is private static with a hardcoded `['nproc']`; Reflection cannot substitute a broken pipe into the function's own local), so the test pins the
  shipped shape against the comment-stripped production source and carries mutation controls that revert each guarded shape and require the scanner to report it —
  plus lost-target controls (renamed `detectCores` / deleted bucket-done line fail the gate rather than pass it vacuously).
- **`scripts/parallel/test-durations.json` re-blessed via the runner's own `--bless-from-junit` from a full serial Unit,Integration pcov junit.** The runner exits 2
  on a Unit file with no cached weight (by design), so the new test file required the documented regeneration flow — all weights refreshed together.
- **Verified on the lane box (PHP 8.3.6, pcov; psalm via the psalm-s444 docker mirror with the repo vendor):** phpstan level 9 CI-faithful (swoole-stripped INI scan
  dir), psalm main + psalm-tests configs green, S299 phpcs corpus 496 files 0 errors 0 warnings, `assert-required-extensions`, `security-audit-check`; and a REAL
  execution of the modified runner end to end: `merged totals: 4371 tests, 39961 assertions, 0 skipped` with the S173 integration gate (112 real-DB cases) and the
  S316 coverage gate (81.39%) green on the merged artefacts.

### Changed — W59 (cs35 hub · wave closer): full snapshot regen + contracts re-vendor — route added, 402 tuples, fence moved — 2026-09-11

- **cs#35 cascade closer (leg 7/7).** Unlike the prior pure waves, a new upstream read route landed on
  phlix-server master this era, so the server route snapshot is a genuine full re-dump, not a
  source-line-only refresh: the route count advances to 402, the route-set sha256 fence moves with it,
  and the dumper's `--check` mode byte-passes against a live server checkout after the write.
  Re-vendored the contracts export fixture byte-for-byte from merged `@phlix/contracts` master
  (untagged regen; its provenance now carries the same added route, so its tuple set matches the hub
  snapshot exactly). Gate pins advance in the same commit: the S332 expected source-sha in
  `ServerProxyControllerTest.php`; in the S280 parity test the docblock vendored-export md5, the
  survival-token sha/count suffix, the canonical total (and its module-count breakdown comment), and
  the lane ritual token constant (renamed to this wave's identifier, code-resident only; asserted
  absent from both vendored JSON fixtures — verified zero hits). The per-module group sums and the
  write-route deriving check were re-run against the regenerated fixtures and pass unchanged: the new
  route is a read verb, so it adds no deny-pattern obligation. Clears the standing
  `Server Route Snapshot Currency` red the wave exists to resolve. Untagged wave: dependency tag pins stay put.

### Changed — W58 (cs34 hub · wave closer): snapshot re-dump + contracts re-vendor — PURE, 401 tuples, fence held — 2026-09-10

- **cs#34 cascade closer (leg 7/7).** Re-dumped the server route snapshot against the current
  phlix-server master tip — the fixture diff is exactly ONE line (`source_sha`), the route-set
  sha256 fence and `route_count` 401 HOLD byte-identical, and the dumper's `--check` mode
  byte-passes after the write. Re-vendored the contracts export fixture byte-for-byte from
  merged `@phlix/contracts` master (untagged regen #21; provenance-stripped route-content md5
  unchanged old-vs-new — only provenance bytes moved). Gate pins advance in the same commit: S332
  expected source-sha in `ServerProxyControllerTest.php`; in the S280 parity test the docblock
  vendored-export md5, the survival-token sha/count suffix, and the lane ritual token constant
  (renamed to this wave's identifier, code-resident only; asserted absent from both vendored JSON
  fixtures — verified zero hits). Clears the standing `Server Route Snapshot Currency` red the
  wave exists to resolve. Untagged wave: dependency tag pins stay put.
### Added — S458 (hub): the PHPUnit job runs the suite in parallel buckets with a duration-packed scheduler — 2026-09-10

- **`scripts/parallel/{ParallelTestRunner.php,run-parallel-tests.php,test-durations.json}`.** The
  `PHPUnit Test Suite` job's `Run PHPUnit` step spent ~296s of its ~307s wall re-discovering the same
  66.5s of Unit tests one process at a time. The runner now LPT-packs the 214 DB-free Unit files into
  `cores-1` buckets from a committed, serial-profile-blessed duration cache and gives the 10
  Integration files ONE exclusive bucket — every `RealDatabaseTestCase` shares the single
  `phlix_hub_test` schema (drop-all + migrate + per-test truncate), so co-scheduling them would race
  by design. Per-bucket `phpunit.xml` clones strip `<coverage>` (no worker clobbers the shared
  report) and carry a unique `cacheDirectory`; a `proc_open` pool caps live workers; the per-bucket
  juits merge into `--log-junit`'s path and the per-bucket `--coverage-php` parts merge via
  `CodeCoverage::merge` into `--coverage-clover`'s, at the exact forwarded paths.
- **The CI step still spells the canonical PHPUnit command.** `run-parallel-tests.php` receives the
  verbatim argv after ` -- ` and fails loudly on anything it cannot account for — the S173
  (`IntegrationDbCiWiringTest`) and S316 (`CoverageArtifactGateTest`) guards pin the literal
  `vendor/bin/phpunit … --coverage-clover coverage.xml … --log-junit junit.xml` on one line, and this
  PR edits neither guard. `coverage: xdebug` → `coverage: pcov`: the debugger was never used and
  pcov measured the suite ~2.5× faster for identical collection.
- **Measured on a 4-core cpu-set (GH topology):** 31.6s/31.7s wall across two full final-code
  runs with coverage on (earlier iterations: 32.4s/34.7s), totals `OK (4364 tests, 39935 assertions)` — byte-identical to the
  `ba264fe5` master-push serial baseline (Time 04:56) — 0 skipped, 112 real-DB cases, S173 and S316
  green on the merged artifacts both times; zero flakes.

### Changed — W57 (cs33 hub · wave closer): snapshot re-dump + contracts re-vendor — PURE, 401 tuples, fence held — 2026-09-10

- **cs#33 cascade closer (leg 7/7).** Re-dumped the server route snapshot against the current
  phlix-server master tip — the fixture diff is exactly ONE line (`source_sha`), the route-set
  sha256 fence and `route_count` 401 HOLD byte-identical, and the dumper's `--check` mode
  byte-passes after the write. Re-vendored the contracts export fixture byte-for-byte from
  merged `@phlix/contracts` master (untagged regen #20; provenance-stripped route-content md5
  unchanged old-vs-new — only provenance bytes moved). Gate pins advance in the same commit: S332
  expected source-sha in `ServerProxyControllerTest.php`; in the S280 parity test the docblock
  vendored-export md5, the survival-token sha/count suffix, and the lane ritual token constant
  (renamed to this wave's identifier, code-resident only; asserted absent from both vendored JSON
  fixtures — verified zero hits). Clears the standing `Server Route Snapshot Currency` red the
  wave exists to resolve. Untagged wave: dependency tag pins stay put.

### Changed — W55 (cs32 hub · wave closer): snapshot re-dump + contracts re-vendor — PURE, 401 tuples, fence held — 2026-09-10

- **cs#32 cascade closer (leg 7/7).** Re-dumped the server route snapshot against the current
  phlix-server master tip — the fixture diff is exactly ONE line (`source_sha`), the route-set
  sha256 fence and `route_count` 401 HOLD byte-identical, and the dumper's `--check` mode
  byte-passes after the write. Re-vendored the contracts export fixture byte-for-byte from
  merged `@phlix/contracts` master (untagged regen #19; provenance-stripped route-content md5
  unchanged old-vs-new — only provenance bytes moved). Gate pins advance in the same commit: S332
  expected source-sha in `ServerProxyControllerTest.php`; in the S280 parity test the docblock
  vendored-export md5, the survival-token sha/count suffix, and the lane ritual token constant
  (renamed to this wave's identifier, code-resident only; asserted absent from both vendored JSON
  fixtures — verified zero hits). Clears the standing `Server Route Snapshot Currency` red the
  wave exists to resolve. Untagged wave: dependency tag pins stay put.

### Added — W54 (S253 hub): the served SPA bundle now has a build-and-compare CI gate — 2026-09-10

- **`ci.yml` gains a `spa-bundle` job.** `public/assets/app/` is a committed Vite artefact that
  `ViteAssets.php` serves directly, yet until now nothing tied it to `web-ui/src` and the pinned
  `@phlix/ui`: a repin or a source edit that skipped the rebuild was fully green and changed nothing
  at runtime. The new job installs from the committed lockfile on a pinned Node 24 with the host
  user-config neutralised, rebuilds (`vue-tsc --noEmit && vite build`), and fails on ANY difference —
  modified, deleted, or uncommitted-new — between the build output and the committed bundle. The
  reproducibility this strictness depends on was measured before the gate was written: two consecutive
  builds of the same tree are byte-identical, and building from the exact lockfile that produced a
  committed bundle reproduces it with a clean exit. The job lives in the always-on `ci.yml` and the
  workflow deliberately carries NO path filter, so a commit touching only `public/assets/app/` (or the
  lockfile) still runs it — a `web-ui/**`-only filter is the shape that hid this on the sibling repo.
  The step prints the number of tracked files it compared and refuses to pass on an empty corpus.
  Landing the gate also caught a live instance of the defect it exists to prevent: a recent
  `@phlix/ui` minor repin had moved the lockfile without regenerating the bundle, so the served
  artifact was one release behind its source. The bundle is now rebuilt from the current lockfile
  under the new gate and committed, so the gate holds green — the first commit made mandatory by it.
### Changed — W53 (cs31 hub · wave closer): snapshot re-dump + contracts re-vendor — PURE, 401 tuples, fence held — 2026-09-10

- **cs#31 cascade closer (leg 7/7).** Re-dumped the server route snapshot against the current
  phlix-server master tip — the fixture diff is exactly ONE line (`source_sha`), the route-set
  sha256 fence and `route_count` 401 HOLD byte-identical, and the dumper's `--check` mode
  byte-passes after the write. Re-vendored the contracts export fixture byte-for-byte from
  `@phlix/contracts` master (fresh regen; provenance-stripped route-content md5 unchanged
  old-vs-new — only provenance bytes moved). Gate pins advance in the same commit: S332
  expected source-sha in `ServerProxyControllerTest.php`; in the S280 parity test the docblock
  vendored-export md5, the survival-token sha/count suffix, and the lane ritual token constant
  (code-resident only; asserted absent from both vendored JSON fixtures — verified zero hits).
  Untagged wave: dependency tag pins stay put.
### Added — W52 (S350 hub): lane-token re-verification of the dead trickplay allow-pattern prune — 2026-09-10

- **S350 W52 leg (tests-only; hub proxy surface unchanged).** The two dead trickplay allow patterns
  (`thumb-[0-9]+\.(jpg|png)`, `index\.xml` — mirroring routes S275 deleted server-side) were pruned
  from `ServerProxyController::BROWSE_SCOPE_PATTERNS['GET']` by `4f63ad86` (#243) together with the
  manifest-denominator, scope-table and e2e 403-not-forwarded test rows. W52 re-closes the AC at the
  current tips with a single new test: it pins the production GET trickplay pattern subset **exactly**
  to the two survivors (byte-for-byte via reflection on the real constant — pruned families absent,
  no third entry can land unpinned), and re-visits every route of the byte-frozen S332-derived
  snapshot with exact/anchored `preg_match` only, proving no live route needs either pruned family.
  The denominator is printed before the compare loop and counts are printed, never asserted — a
  legitimate currency re-pin cannot red this leg while the trickplay surface is unchanged; the loop
  carries its own anti-vacuity floor. The lane survival token lives as a test constant (string
  literal, comment-stripped-corpus proof), not in any markdown. `src/` untouched;
  `Fixtures/phlix-server-route-manifest.json` md5 `9b205511…` and
  `Fixtures/contracts-server-route-manifest.json` md5 `045c0984…` hold unmodified.
### Fixed — W52 (S355 hub): the `:8804` relay 101 now echoes the `bearer` subprotocol, never the credential — 2026-09-09

- **Corrects the `4e618052` fix (PR #256), which echoed the relay TOKEN itself.** `SyncPlayRelayWorker::onWebSocketConnect`
  answered the browser carrier `new WebSocket(url, ['bearer', token])` by writing `Sec-WebSocket-Protocol: <token>` into the
  101. That is wrong on its own terms: a credential is not a protocol-id, the hub implements no protocol named by a token
  (RFC 6455 §4.2.2 permits echoing only one the server actually supports), and echoing it re-published a live relay token on
  the RESPONSE wire — the exact exposure S2b/S237 removed from the query string to keep it out of access/proxy logs and
  `Referer` headers. The rewritten gate (`negotiatedSubprotocolEcho()`: per-entry comma split + whitespace trim) selects the
  single protocol-id `bearer` **iff the client offered it**, and stays silent for a client that offers no protocol the hub
  speaks (echoing an unoffered id is itself the §4.1 violation a strict client answers with 1006). Documented deviation: the
  step block's literal example `["Sec-WebSocket-Protocol: bearer, <token>"]` joins two ids and carries the secret; the AC's
  "single `bearer` token form" is the RFC 7230 token `bearer`, so the echo is `bearer` — following the AC + RFC over the example.
- **Negotiation is now proven at the WIRE, not the property.** S237 tested token EXTRACTION only; the 101 response bytes were
  never pinned — the named fixture blind spot. `testRealHandshakeEchoesTheBearerProtocolIdAndNeverTheToken` drives the real
  `Workerman\Protocols\Websocket::dealHandshake()` and asserts on the exact bytes written to the socket: the 101 carries
  `Sec-WebSocket-Protocol: bearer` AND must not carry the token (the token is used as a leak canary, so a regression that
  re-published it reddens both the correctness and the security assertion). Proven RED against `4e618052` — the captured 101
  literally shows `Sec-WebSocket-Protocol: <token>` — and GREEN post-fix. Two sibling wire cases pin header-auth+bearer-offered
  (echo) and a foreign offer (`chat, superchat` — no echo). Hub suite 4353/39084 → **4356/39096** (+3 tests, +12 assertions).

### Added — W50 (S187 hub): unused-import guard (server detector ported) + whole-tree reflow — 66 imports / 43 files — 2026-09-09

- **S187 hub leg (solo window; deliberately deferred at W46 close).** Port `tests/Unit/Support/UnusedImportGuardTest.php`
  from the server precedent (`a5cde27e`, PR #744): zero-dependency `token_get_all` scan — option (b), **no** Slevomat,
  **no** `composer.lock` churn — guarded roots `src,tests,scripts,config` (hub has no `examples`; hub `migrations/` is
  SQL-only, so listing it would trip the guard's deliberate empty-root fail-fast), corpus floor 400 (measured 499).
  Proofs ship with the test: planted unused imports red in **both** a real `src/` fixture and a real `tests/` fixture
  (two-directory plant proof), docblock-only references count as used (server policy), an empty-tree scan **fails fast**.
- **Whole-tree reflow:** removed all **66 unused imports across 43 files** (src 32 · tests 34 · scripts/config/top-level 0).
  Pure line deletions — zero added lines, zero non-`use` removals (audited); content-neutral: byte-frozen route
  fixtures untouched (md5s hold), `openapi.yaml`/`migrations/`/config ENUMs absent from the diff, era-2 currency pins
  intact. Post-merge the guard scans **0** unused imports repo-wide; the test keeps that at zero permanently.

### Changed — W50 (cs30 era-2): PURE route-snapshot + contracts-export re-pin — 401 tuples unchanged — 2026-09-09

- **cs#30 re-cascade, hub leg (wave closer, era-2).** Server moved mid-wave `32183f5b` → `5986b61d`
  (S210 #749 — docker boot-gate bounds only), re-proven route-zero (Router/Application/guard blobs
  and the full `Routes/` + `FastPath/` trees byte-identical). `Fixtures/phlix-server-route-manifest.json`
  re-dumped against server master `5986b61d` — source_sha-line-only diff; `route_count` stays **401**;
  fence `sha256` **holds** at `f9716f1d…` (`--check` OK). `Fixtures/contracts-server-route-manifest.json`
  re-vendored byte-identical from `@phlix/contracts` master `57a8528a` (era-2 regen; full-file md5
  `cb53d53f` → `045c0984`, blob identity `dd0cbaca` verified). Pins advance in the same commit:
  S280 docblock md5, `S280_SURVIVAL_TOKEN` → `…@401-5986b61d` (lane ritual token const UNCHANGED —
  same wave), `S332_EXPECTED_SERVER_SOURCE_SHA` → `5986b61d…`; `S280_EXPECTED_ROUTE_COUNT` stays 401.
  This leg clears `Server Route Snapshot Currency` on the next master push — the wave's point.

### Changed — W49 (cs30): PURE route-snapshot + contracts-export re-pin — 401 tuples unchanged — 2026-09-09

- **cs#30 currency cascade, hub leg (wave closer).** PURE provenance re-pin; no route bytes move.
  The span `e15d9543` → `32183f5b` is two server merges (S266 #747, S171 #748), re-proven route-zero
  at the contracts leg (guard-test/`Router.php`/`Routes/`+`FastPath/` blobs and trees identical;
  `WebPortalRouter.php` comment-only — strip-whitespace md5 equal; the deleted `public/index.php`
  front controller carried zero route-wiring hits). `Fixtures/phlix-server-route-manifest.json`
  re-dumped with `dump-phlix-server-route-manifest.php` against phlix-server master `32183f5b`
  (live-registrar boot) — the only line that moves is `source_sha`; `route_count` stays **401** and
  the route-content fence `sha256` **holds byte-for-byte** at `f9716f1d…` (`--check` OK) — the
  one-line diff is itself the empirical proof the span carries no route delta.
  `Fixtures/contracts-server-route-manifest.json` re-vendored byte-identical from `@phlix/contracts`
  master `767146a8` (untagged regen #17; full-file md5 `27834ef4` → `cb53d53f`, blob identity
  `9068173e` verified against the contracts dist artifact). Pins follow in the same commit:
  `S280ContractsRouteManifestParityTest.php` (docblock md5, `S280_SURVIVAL_TOKEN` →
  `…@401-32183f5b`, lane ritual token const replaced, length assert 16 → 19; `S280_EXPECTED_ROUTE_COUNT`
  stays 401) and `ServerProxyControllerTest.php` (`S332_EXPECTED_SERVER_SOURCE_SHA` → `32183f5b…`).
  Planted-divergence sanity GREEN→RED→GREEN in-lane on both named tests.
  This leg clears the `Server Route Snapshot Currency` job on the next master push — the wave's point.

### Changed — W48 (cs29): PURE route-snapshot + contracts-export re-pin — 401 tuples unchanged — 2026-09-09

- **cs#29 currency cascade, hub leg (wave closer).** PURE provenance re-pin; no route bytes move.
  The span `a5cde27e` → `e15d9543` is two server merges (S211 #745, S114 #746), re-proven route-zero
  at the contracts leg (route-authority blobs/trees identical; zero route-wiring hunks in the moved
  `Application.php`). `Fixtures/phlix-server-route-manifest.json` re-dumped with
  `dump-phlix-server-route-manifest.php` against phlix-server master `e15d9543` (live-registrar boot)
  — the only line that moves is `source_sha`; `route_count` stays **401** and the route-content fence
  `sha256` **holds byte-for-byte** at `f9716f1d…` (`--check` OK) — the one-line diff is itself the
  empirical proof the moved `Application.php` carries no route delta.
  `Fixtures/contracts-server-route-manifest.json` re-vendored byte-identical from `@phlix/contracts`
  master `8697c099` (untagged regen #16; full-file md5 `0331a2d8` → `27834ef4`, blob identity
  `73b945aa` verified against the contracts dist artifact). Pins follow in the same commit:
  `S280ContractsRouteManifestParityTest.php` (docblock md5, `S280_SURVIVAL_TOKEN` →
  `…@401-e15d9543`, lane ritual token const replaced, length assert 19 → 16; `S280_EXPECTED_ROUTE_COUNT`
  stays 401) and `ServerProxyControllerTest.php` (`S332_EXPECTED_SERVER_SOURCE_SHA` → `e15d9543…`).
  This leg clears the `Server Route Snapshot Currency` job on the next master push — the wave's point.

### Changed — W47 (cs28): PURE route-snapshot + contracts-export re-pin — 401 tuples unchanged — 2026-09-09

- **cs#28 currency cascade, hub leg (wave closer).** PURE provenance re-pin; no route bytes move.
  `Fixtures/phlix-server-route-manifest.json` re-dumped with `dump-phlix-server-route-manifest.php`
  against phlix-server master `a5cde27e` — the only line that moves is `source_sha`; `route_count`
  stays **401** and the route-content fence `sha256` **holds byte-for-byte** at `f9716f1d…`
  (`--check` OK). `Fixtures/contracts-server-route-manifest.json` re-vendored byte-identical from
  `@phlix/contracts` master `a1ca39d8` (untagged regen; full-file md5 `5c06306c` → `0331a2d8`,
  blob identity `a6048724` verified against the contracts dist artifact). Pins follow in the same
  commit: `S280ContractsRouteManifestParityTest.php` (docblock md5, `S280_SURVIVAL_TOKEN` →
  `…@401-a5cde27e`, lane ritual token const replaced; `S280_EXPECTED_ROUTE_COUNT` stays 401) and
  `ServerProxyControllerTest.php` (`S332_EXPECTED_SERVER_SOURCE_SHA` → `a5cde27e…`).
  Planted-divergence sanity re-proved: one corrupted route byte reddened
  `testS332ServerRouteManifestIsGenuineAndCurrent` and one corrupted contracts tuple byte reddened
  `testS280RouteSetsAreTupleIdenticalAcrossBothDerivations` by name; byte-exact restore returned
  GREEN. No tags move; the `v0.4.6` contracts pin law stands.

### Changed — W46 (cs27): PURE route-snapshot + contracts-export re-pin — 401 tuples unchanged — 2026-09-09

- **cs#27 currency cascade, hub leg (wave closer).** Both vendored manifests
  move to the new canonical provenance in lockstep. `Fixtures/phlix-server-route-manifest.json`
  regenerated with `dump-phlix-server-route-manifest.php` against phlix-server
  master `afe54c7c` — seven route-zero server merges since `1e14b539`; the
  only line that moves is `source_sha`, `route_count` stays **401** and the
  route-content fence `sha256` **holds byte-for-byte** at `f9716f1d…`
  (`--check` OK). `Fixtures/contracts-server-route-manifest.json` re-vendored
  verbatim from `@phlix/contracts` master `28000fa4` (untagged regen; full-file
  md5 `e3647899` → `5c06306c`, blob identity `81c56ea9` verified against the
  contracts dist artifact). Pins follow in `S280ContractsRouteManifestParityTest.php`
  (docblock md5, `S280_SURVIVAL_TOKEN` → `…@401-afe54c7c`, lane ritual token
  const added; `S280_EXPECTED_ROUTE_COUNT` stays 401) and
  `ServerProxyControllerTest.php` (`S332_EXPECTED_SERVER_SOURCE_SHA` →
  `afe54c7c…`). Planted-divergence sanity re-proved: one corrupted tuple byte
  reddened `testS280RouteSetsAreTupleIdenticalAcrossBothDerivations` and
  `testS332ServerRouteManifestIsGenuineAndCurrent` by name; byte-exact restore
  returned OK (6 tests, 21 assertions). No tags move; the `v0.4.6` contracts
  pin law stands.

### Added — S61 CLI user-management commands with `--json` (2026-09-09)

- Four new `bin/phlix` commands — `user:list`, `user:create`, `user:promote`
  (with `--revoke`) and `user:delete` (with `--force`) — bring the hub's account
  administration to the command line, mirroring the `phlix-server` `user:*`
  surface. Each accepts `--json` and renders the shared
  `{"ok":true,"data":[...]}` / `{"ok":false,"error":"..."}` envelope so a script
  driving the CLI branches on one shape regardless of which command produced the
  line; the `--json` rendering helper is one copy per repo (deliberately NOT
  pushed into the tagged `detain/phlix-shared` package, so neither CLI waits on a
  package release to ship its contract). `user:promote --revoke` and `user:delete`
  enforce the last-admin invariant by reading the repository's public
  `countAdmins()` directly — the final administrator can never be demoted or
  deleted, and `--force` bypasses only the interactive confirmation, never the
  guard. `user:create` reuses the registration field rules (username 3–50
  chars, valid email, non-empty password) before delegating to `UserRepository::create()`.
  All four resolve their `UserRepository` through a lazy factory, so `bin/phlix
  list` still opens no database connection. CLI-only: no HTTP route changes and
  no migrations.

### Changed — cs#26 currency cascade: route-snapshot re-pin to server `1e14b539` — NON-PURE, the fence MOVES (2026-09-08)

- **The hub route snapshot follows server master `2746677e` → `1e14b539`** — and for the
  first time in this cascade the route SET itself moves: S273 added the real route
  `POST /api/v1/admin/updates/check`, so the S332-derived snapshot re-dumps with
  `route_count` 400 → **401** and the route-set sha256 fence `bd71a582…` → **`f9716f1d…`**
  (the fence moving IS the point: a genuine route add must not be laundered through a
  held hash). The vendored contracts fixture re-vendors byte-for-byte from
  `@phlix/contracts` master `97c87f27` (md5 `4f4dc687` → `e3647899`, provenance total
  401). `ServerProxyControllerTest::S332_EXPECTED_SERVER_SOURCE_SHA`, the S280 parity
  survival token (advance to `@401-1e14b539`) and `S280_EXPECTED_ROUTE_COUNT` move in
  lockstep; historical `bd71a582…` entries above stay — they record the fence at THEIR
  time. RED/GREEN proven locally: `--check` green, then a tuple-only edit of the hub
  fixture fails the generator's `--check` with "stale or was hand-edited" (restored
  md5-verified, green again); full phpunit green on BOTH test databases; the
  `Server Route Snapshot Currency` master job this clears is the wave success criterion.
  The planted-divergence and lockstep stories are exactly what the S280 both-same-sha
  and tuple-exact parity gates exist to catch.

### Changed — cs#25 currency cascade: route-snapshot re-pin to server `2746677e` (2026-09-08)

- **The hub route snapshot follows server master `df6aa8e5` → `2746677e`.**
  The two server commits (S166/S112 — plugin composer `ClassLoader` leak on
  disable/uninstall, `MediaItemShaper` URL-surface validation at emission) are
  route-content preserving: the S332-derived snapshot re-dumps in place —
  `route_count` 400 and route-set sha256 `bd71a582…` UNCHANGED, the
  provenance diff is the `source_sha` line alone — and the vendored contracts
  fixture re-vendors byte-for-byte from `@phlix/contracts` master `e837e31c`
  (md5 `b6acafdf` → `4f4dc687`). `ServerProxyControllerTest::S332_EXPECTED_SERVER_SOURCE_SHA`
  and the S280 parity survival token advance
  in lockstep. RED/GREEN proven locally: corrupting one tuple byte in the hub
  fixture fails the S280 parity gate (array-identical diff) AND the S332
  sha256 pin ("the fixture has been hand-edited"); restoring it greens both
  and the generator's `--check` premerge gate. This
  clears the `Server Route Snapshot Currency` master red that server motion
  re-armed.

### Changed — cs#24 currency cascade: route-snapshot re-pin to server `df6aa8e5` (2026-09-07)

- **The hub route snapshot follows server master `bab33ff2` → `df6aa8e5`.**
  The three server commits (S306/S161/S227 — Psalm L5 test split, `UNIQUE`
  index detection by shape, `ThemeRegistry` dead-island deletion) are
  route-content preserving: the S332-derived snapshot re-dumps in place —
  `route_count` 400 and route-set sha256 `bd71a582…` UNCHANGED, the
  provenance diff is the `source_sha` line alone — and the vendored contracts
  fixture re-vendors byte-for-byte from `@phlix/contracts` master `59fd9b02`
  (md5 `e8b23b9b` → `b6acafdf`). `ServerProxyControllerTest::S332_EXPECTED_SERVER_SOURCE_SHA`
  and the S280 parity survival token advance
  in lockstep. RED/GREEN proven locally: flipping one `source_sha` byte in the
  hub fixture fails the S280 same-sha gate naming both pins AND the
  generator's `--check` premerge gate; restoring it greens both again. This
  clears the `Server Route Snapshot Currency` master red that server motion
  re-armed.

### Changed — cs#23 currency cascade: route-snapshot re-pin to server `bab33ff2` (2026-09-06)

- **The hub route snapshot follows server master `8a90e20e` → `bab33ff2`.**
  The three server commits (S289/S291/S443 — SyncPlay identity, reported-position
  semantics, `Uuid::v4` CSPRNG entropy) are route-content preserving: the
  S332-derived snapshot re-dumps in place — `route_count` 400 and route-set
  sha256 `bd71a582…` UNCHANGED, the provenance diff is the `source_sha` line
  alone — and the vendored contracts fixture re-vendors byte-for-byte from
  `@phlix/contracts` master `bcd27dfd` (md5 `7dee0d22` → `e8b23b9b`).
  `ServerProxyControllerTest::S332_EXPECTED_SERVER_SOURCE_SHA` and the S280
  parity survival token advance in lockstep. RED/GREEN proven locally: flipping
  one `source_sha` byte in the hub fixture fails the S280 same-sha gate naming
  both pins AND the generator's `--check` premerge gate; restoring it greens
  both again. This clears the `Server Route Snapshot Currency` master red that
  server motion re-armed.

### Changed — S444: Psalm strictness split — `src`/`scripts` back to L1, `tests/` stays measured L5

- **S306's single widened `psalm.xml` pinned one `errorLevel` (5) over all three
  corpora, silently relaxing `src` + `scripts` — clean at level 1 before it —
  down four tiers of issue types.** Psalm 6.x (the pinned 6.5.0) has no
  per-directory level, so strictness now splits the way the server splits its
  phpstan/phpstan-tests pair: `psalm.xml` analyses `src` + `scripts` at
  `errorLevel="1"` with zero file exclusions; new `psalm-tests.xml` analyses
  `tests/` at the measured `errorLevel="5"` (ladder evidence and written-why
  dumper exclusion migrated verbatim). The `Psalm Static Analysis` CI job runs
  BOTH commands, each failing the build on its own, and the extended
  `StaticAnalysisScopeTest` pins both levels, both command lines verbatim, the
  cross-config exclusion union (still exactly one documented entry) and an
  in-suite negative fuzz proving every silent-regression mutant — dropped
  config path, repointed `--config`, deleted step — actually reddens the gate.
  Both halves verified clean in the s306-style docker venue (0 findings at
  L1 for production, 0 at L5 for tests) and on CI's extension set.

### Added — S306: `tests/` under PHPStan + Psalm with a paths-asserted scope gate

- **PHPStan level 9 now analyses `src` + `scripts` + `tests` from one merged
  `phpstan.neon.dist` (731 findings at intake → 0, no `ignoreErrors` entries —
  the list is literally `[]` and the new `StaticAnalysisScopeTest` keeps it
  that way), and Psalm's `psalm.xml` gained `<directory name="tests"/>` at a
  measured `errorLevel="5"` (826 findings at level 1 → ladder recorded in the
  config header; the 30 level-5 findings fixed honestly, including three real
  undefined-`use`-variable bugs and a duplicate-`kid` JWT fixture). Scope is
  asserted three ways — config `paths`/`projectFiles`, the CI steps' verbatim
  command lines (no `--level`/`--config` escape hatches), and allow-listed
  `excludePaths`/`ignoreFiles` carrying exactly one written-why entry (the
  S332 cross-repo route-manifest dumper) — so silently shrinking coverage
  reddens the suite, not just the analysis jobs. Test-side fixes preserve every
  assertion (tautologies became `addToAssertionCount`, decoded-JSON access goes
  through the new `DecodedJsonAssertions` trait, inline doubles were named).

### Changed — cs#22 currency cascade: route-snapshot re-pin to server `8a90e20e` (2026-09-06)

- **The hub route snapshot follows server master `e729d48a` → `8a90e20e`.**
  The four server commits (S438/S439/S215/S252+S220) are route-content
  preserving: the S332-derived snapshot re-dumps in place — `route_count` 400
  and route-set sha256 `bd71a582…` UNCHANGED, the provenance diff is the
  `source_sha` line alone — and the vendored contracts fixture re-vendors
  byte-for-byte from `@phlix/contracts` master `909a3da0` (md5 `7accd31d` →
  `7dee0d22`). `ServerProxyControllerTest::S332_EXPECTED_SERVER_SOURCE_SHA`
  and the S280 parity survival token advance in lockstep. RED/GREEN proven
  locally: flipping one `source_sha` byte in the hub fixture fails the S280
  same-sha gate naming both pins AND the generator's `--check` premerge gate;
  restoring it greens both again. This clears the `Server Route Snapshot
  Currency` master red that server motion re-armed.

### Changed — cs#21 currency cascade: route-snapshot re-pin to server `e729d48a` (2026-09-06)

- **The hub route snapshot follows server master `f35a5742` → `e729d48a`.**
  The seven server commits are caliber-sync (S433–S437) and route-content
  preserving: the S332-derived snapshot re-dumps in place — `route_count` 400
  and route-set sha256 `bd71a582…` UNCHANGED, the provenance diff is the
  `source_sha` line alone — and the vendored contracts fixture re-vendors
  byte-for-byte from `@phlix/contracts` master `341fc6e2` (md5 `05db9e75` →
  `7accd31d`). `ServerProxyControllerTest::S332_EXPECTED_SERVER_SOURCE_SHA`
  and the S280 parity survival token advance in lockstep. RED/GREEN proven
  locally: flipping one `source_sha` byte in the hub fixture fails the S280
  same-sha gate naming both pins; restoring it greens the suite again. This
  clears the `Server Route Snapshot Currency` master red that server motion
  re-armed.

### Changed — cs#20 currency cascade: route-snapshot re-pin to server `f35a5742` + web-ui `@phlix/ui` v0.99.1 (2026-09-05)

- **The hub route snapshot follows server master `3a253991` → `f35a5742`
  and the web-ui `@phlix/ui` pin moves `v0.99.0` → `v0.99.1` in one PR.**
  The S332-derived server snapshot re-dumps in place — `route_count` 400
  and route-set sha256 `bd71a582…` UNCHANGED (server added no routes; only
  `source_sha` moves) — the vendored contracts fixture re-vendors
  byte-for-byte from `@phlix/contracts` master `f2e284b3` (md5 `5bc7dd6d` →
  `05db9e75`), and `ServerProxyControllerTest::S332_EXPECTED_SERVER_SOURCE_SHA`
  plus the S280 parity survival token advance to current provenance.
  RED/GREEN proven locally: planting one divergent tuple in the contracts
  export fails the tuple-identity gate, restoring it greens all five S280
  tests. This clears the `Server Route Snapshot Currency` master red that
  server motion re-armed. The web-ui leg is the tarball URL + lock entry
  only — the nested `@phlix/contracts` `v0.4.5` / `@phlix/syncplay` `v0.1.4`
  ride in via ui's own manifest, the lock churn stays confined to the
  `@phlix/ui` subtree, and a local `npm ci` proves the lock installs (the hub
  carries no web-ui CI gate); both outputs are quoted in the PR.

### Changed — cs#19 currency cascade: route-snapshot re-pin to server `3a253991` (2026-09-05)

- **The route snapshot follows server master `e74cdc88` → `3a253991`** —
  exactly one commit (S431 executable Request dynamic-property census,
  CHANGELOG + one test file, no `src/`, zero route hunks). The vendored
  contracts fixture
  (`tests/Unit/Http/Controllers/Fixtures/contracts-server-route-manifest.json`)
  is re-vendored byte-for-byte from `@phlix/contracts` master `2250def2`
  (md5 `9f69628d` → `5bc7dd6d`), the S332-derived server snapshot
  (`tests/Unit/Http/Controllers/Fixtures/phlix-server-route-manifest.json`,
  via the dump script — `route_count` 400 and route-set sha256 `bd71a582…`
  UNCHANGED, only `source_sha` moves) re-dumps in the same commit, with
  `ServerProxyControllerTest::S332_EXPECTED_SERVER_SOURCE_SHA` and the
  parity survival token `S280hubgate-manifest-parity@400-3a253991`
  following. This kills the `Server Route Snapshot Currency` master red that
  cs#18 re-armed by server motion. Untagged wave: no version or pin moves.

### Changed — cs#18 currency cascade: route-snapshot re-pin to server `e74cdc88` (2026-09-05)

- **The route snapshot follows server master `4b620f59` → `e74cdc88`.** The
  vendored contracts fixture
  (`tests/Unit/Http/Controllers/Fixtures/contracts-server-route-manifest.json`)
  and the S332-derived server snapshot
  (`tests/Unit/Http/Controllers/Fixtures/phlix-server-route-manifest.json`,
  with `ServerProxyControllerTest::S332_EXPECTED_SERVER_SOURCE_SHA`
  following) are re-pinned in lock-step with the six client re-vendorings
  off contracts master `51ed6cd3`. All 400 tuples unchanged — the route-set
  sha256 is byte-identical, regenerated deterministically by the dump
  script. The parity survival token and the vendored manifest md5 pin
  follow the new provenance. This greens the sanctioned
  `Server Route Snapshot Currency` master red (fixture == live master;
  server hard-quiet for the whole wave).

### Changed — cs#17 currency cascade: route-snapshot re-pin to server `4b620f59` (2026-09-04)

- **The route snapshot follows server master `888a42b2` → `4b620f59`.** The
  vendored contracts fixture
  (`tests/Unit/Http/Controllers/Fixtures/contracts-server-route-manifest.json`)
  and the S332-derived server snapshot
  (`tests/Unit/Http/Controllers/Fixtures/phlix-server-route-manifest.json`,
  with `ServerProxyControllerTest::S332_EXPECTED_SERVER_SOURCE_SHA`
  following) are re-pinned in lock-step with the six client re-vendorings.
  All 400 tuples unchanged — the route-set sha256 is byte-identical. The
  parity survival token is now `S280hubgate-manifest-parity@400-4b620f59`
  and the vendored manifest md5 pin moves `9727f2d3` → `81eeef82`.
- **S428 hub leg folded in (comment-only):** the `HubServicesProvider` route
  docblock now names the real `POST /api/v1/admin/requests/{id}/approve` —
  the `admin/` segment was missing from the comment string.
- **The sanctioned `Server Route Snapshot Currency` master red clears with
  this wave** — fixture provenance and the live server agree again.

### Security

- **The relay proxy no longer forwards dead trickplay paths (S350).** Two allow
  patterns were pruned from `BROWSE_SCOPE_PATTERNS['GET']` in
  `src/Http/Controllers/ServerProxyController.php`:
  `#^/trickplay/[^/]+/thumb-[0-9]+\.(jpg|png)$#` and
  `#^/trickplay/[^/]+/index\.xml$#`, together with the comments that described
  them. They mirrored routes S275 deleted from phlix-server — only the deleted
  `TrickplayGenerator` wrote the `bif_NN.jpg` / `index.xml` files behind them —
  and the S332-derived route snapshot (389 routes, source_sha 49f95f5d) confirms
  no live route needs the pruned patterns: the server's route table registers
  exactly three trickplay routes (`sprite.jpg`, `thumbs.bif`, `timeline.json`),
  and the live `sprite.jpg` / `timeline.json` patterns here are untouched. The
  dead families now fail closed at the hub (403 `proxy.scope_denied`) instead of
  being forwarded to a 404 at the server — a strict narrowing of relay surface.

- **An MCP token minted without a `scopes` field received the WRITE scope
  (S261).** Measured 2026-08-07: `McpTokenController::create()` fell back to
  `McpScopes::all()` whenever the request body omitted `scopes`, so an API caller
  who expressed no opinion about capabilities was granted all four — including
  `mcp:playback:control`, the only scope in the vocabulary that authorises a
  change of state on a media server. **Omitting `scopes` now grants
  `McpScopes::readOnly()`** — `mcp:servers:read`, `mcp:library:read`,
  `mcp:playback:read`.
  - **That is a default, not a ban.** Sending `mcp:playback:control` explicitly
    still mints it, with or without the operator flag, and that control request
    is asserted succeeding beside the omitting one. Without the succeeding
    control the tests would only show the scope is absent, which is equally
    consistent with the capability having been deleted.
  - 🚨 **The mitigating factor was a bug, not a design.** It is tempting to call
    the old default harmless because `playback_control` is default-off
    (`config/server.php`, compared `=== true`) and the tool is not registered
    when the flag is off — so the scope named a tool that does not exist. Read
    that the other way round: the grant was safe only for as long as the feature
    stayed broken. **The day an operator sets `HUB_MCP_PLAYBACK_CONTROL=true`,
    every token minted before that moment silently gains write capability,
    retroactively, with no re-mint and no audit event.** That, not today's
    behaviour, is the risk this closes.
  - **`readOnly()` is enumerated, not derived from a `:read` suffix.** Filtering
    `all()` on a suffix is shorter and fails OPEN: a future
    `mcp:library:sync`-style scope would join the default grant the moment it was
    added to `all()`. A literal list means a new scope is outside the default
    until somebody puts it inside. The omission risk that swaps in — a genuinely
    read-only scope added to `all()` and forgotten — is caught by
    `McpScopesTest::test_every_read_scope_in_all_is_also_in_read_only()`, which
    uses the suffix rule as a cross-check rather than as the implementation.
  - **Decision on already-minted all-scope tokens: they are LEFT AS THEY ARE, and
    that is a decision, not an oversight.** The `mcp_tokens.scopes` column cannot
    distinguish a scope the owner chose from one the old default handed them, so
    a blanket `UPDATE` stripping `mcp:playback:control` would silently revoke a
    capability some owners did choose — trading one silent change for another —
    and the benefit today is hypothetical, because the tool is unregistered and
    no token has ever been able to use the scope. Instead the review is placed at
    the moment it matters: `config/server.php` now carries a
    read-before-you-enable block beside `mcp_playback_control_enabled`, with the
    audit query an operator should run first (`FIND_IN_SET` over the
    space-delimited column, because `LIKE '%mcp:playback%'` would also match
    `mcp:playback:read`), and `HubServicesProvider::mcpPlaybackControlEnabled()`
    says the same thing in its docblock.
  - Note the population is not small: the `/app/mcp-tokens` create form seeds its
    checkboxes from `available_scopes` and pre-ticks every one, so tokens minted
    through the UI carry all four as well.

- **The hub advertised an MCP scope it would not honour (S261).**
  `available_scopes` — returned by `GET /api/v1/me/mcp-tokens` and by the 400
  `mcp_token.no_valid_scopes` envelope — was `McpScopes::all()` unconditionally,
  regardless of the `playback_control` flag. With the flag off, that told every
  client (the create form included) to offer `mcp:playback:control`, a scope
  naming a tool that appears in no `tools/list` and answers `mcp.unknown_tool`.
  - `available_scopes` is now filtered by the flag, read through the SAME
    `HubServicesProvider::mcpPlaybackControlEnabled()` the tool registration uses,
    so the create form and the tool catalogue cannot disagree. Because the SPA
    builds its checkboxes from this list, the hub half alone stops the UI
    offering — and pre-ticking — the write scope on a default deployment.
  - It remains an ADVERTISEMENT, not a validation set: mint still accepts the
    scope explicitly, because the flag is a runtime switch and gating mint on it
    would force every agent to re-mint after a flip.
  - ⚠ The exclusion is an exact `!==` against the whole constant. `mcp:playback`
    is a prefix of `mcp:playback:control`, so a `str_contains`/`str_starts_with`
    filter would also drop the read scope `mcp:playback:read` — proven by
    mutation, which reds three tests.
  - `openapi.yaml` moves with the behaviour: `McpTokenMintRequest.scopes` (the
    line S260 deliberately left describing the old default), the `POST` operation
    description — which already claimed "an omitted list grants every read
    scope", false when it was written and true only now — and a new description
    on `McpTokenList.available_scopes` stating it is a SUBSET of `McpScope`. The
    `McpScope` enum itself is unchanged, so S260's
    `McpScopeOpenApiEnumContractTest` pin and its count floor still hold, and no
    path changed, so `OpenApiSpecMatchesRouterTest` needed no exclusion.

- **The `Security Audit` CI job could not fail on a development dependency
  (S246, hub half).** Measured 2026-08-06: the job ran `composer install …
  --no-dev` followed by `composer audit --no-dev`, which excludes every
  `require-dev` package from the audited set. When CVE-2026-67434 (HIGH, OS
  command injection, GHSA-hmqg-cxww-wqhq) landed against
  `squizlabs/php_codesniffer` `<3.13.6` — and this repo's lock pinned **3.13.5** —
  the job reported **SUCCESS**. Only phlix-server, which audits everything, went
  red. Proven directly on the planted lock: `composer audit --locked --no-dev`
  exits **0** with *"No security vulnerability advisories found"* while the same
  lock without the flag exits **1** on the HIGH advisory. The lock has since been
  bumped (68c0e5c8); this closes the blind spot itself.
  - `scripts/security-audit-check.php` replaces both steps. It audits the whole
    lock with `composer audit --locked --format=json` (no `vendor/` needed, and
    no dependence on Composer's advisory-blocking installer), and computes the
    verdict from the payload rather than inheriting a single exit code that
    conflates advisories with abandonment.
  - **Policy: audit everything, block on everything** — with each finding
    labelled `[require]` or `[require-dev]` so release exposure stays readable.
    A dev advisory is not harmless: the advisory that exposed this hole is command
    injection in a linter CI runs against pull-request content, on the machines
    holding the deploy credentials. Abandoned packages and `config.audit.ignore`
    acknowledgements remain **advisory only** and loud, because a gate that reds
    for a reason nobody can act on gets switched off.
  - **The gate states its corpus**: `Audit corpus: 97 locked package(s) — 33
    require, 64 require-dev`, and refuses to pass below a floor on the total
    (`MIN_AUDITED_PACKAGES`) *and* on the dev half (`MIN_AUDITED_DEV_PACKAGES`).
    The second floor is the direct anti-regression: `--no-dev` returning, or
    `packages-dev` being emptied, now reads as a failure rather than as a clean
    audit of a third of the lock.
  - **No baseline file and no ignore list.** An unactionable advisory is
    acknowledged under `config.audit.ignore` in `composer.json`, in the repo,
    where the gate reports it as IGNORED.
  - `tests/Unit/Support/SecurityAuditCheckTest.php` drives every verdict by
    executing the script — including the exact CVE-2026-67434 shape against a
    `require-dev` package — and parses `ci.yml` **with its comments stripped**, so
    the detector cannot match the comment that explains the defect.

### Added

- **The Alexa skill can start a title in a Phlix app you already have open
  (S93).** New `PhlixPlayInAppIntent` — a NEW intent, not a repurposing of
  `PhlixPlayLinkIntent`, whose link-only behaviour, return shape and name are
  untouched. It resolves the title exactly as the other library intents do, then
  pushes a `pending_command` / `play_media` frame to the user's open apps through
  the `:8804` SyncPlay relay process.
  - **The confirmation is gated on a REAL delivered count, and that gate is the
    feature.** `PendingCommandPusherInterface::pushPlayMedia()` returns the number
    of live, authenticated sockets the frame was actually *written to*.
    `AlexaPhrases::PLAY_IN_APP_SENT` is spoken only on `>= 1`; on `0` the skill
    says plainly that it started nothing (`PLAY_IN_APP_NO_OPEN_APP`). A `void` or
    `bool` return would have blurred "published" into "delivered" — and a
    confirmation for a command nobody received is exactly the dishonesty the whole
    skill's honesty rules exist to prevent.
  - 🚨 **Today the delivered count is ALWAYS 0, and that is correct behaviour, not
    a bug.** Verified 2026-08-08 across every client repo: no client anywhere
    connects to hub `:8804`. Every live client SyncPlay socket points at
    phlix-server's own `:8097`, speaks a `syncplay_`-prefixed vocabulary this
    worker does not share, and carries its token in the query string, which
    `:8804` has refused since S237. No client has handling for an unknown frame
    type and none can navigate-and-play from a media id. So every user hears the
    honest "you do not have the Phlix app open" answer. The hub half is built so
    the failure is honest by construction; the feature turns itself on the moment
    a client implements the consumer, with no change here.
  - **Transport:** new `SyncPlay\PendingCommandProtocol` / `ChannelPendingCommandPusher`
    (HTTP-worker side) / `PendingCommandDispatcher` (`:8804` side), over the same
    `workerman/channel` broker the relay proxy uses — the client sockets are a
    per-process static in the SyncPlay worker and are unreachable from an HTTP
    worker any other way. The reply timeout is a deliberately short **2.0 s**:
    Alexa's own skill-response budget is ~8 s, and a missing reply must degrade to
    "0 delivered" rather than to a timeout the user hears as a 500.
  - **`SyncPlayRelayWorker::deliverToUser()` matches on BOTH `user_id` and
    `server_id`.** The `server_id` half is not decoration: a client bound to
    server B cannot play a media id that only exists on server A, so delivering
    there would inflate the count with a command that silently fails on arrival.
    An empty identity returns 0 immediately rather than fanning out to every
    socket. Room membership is deliberately irrelevant — a pending command is
    addressed to a user's *open app*, and a user who has just opened Phlix has no
    room.
  - **Three existing phrases were CORRECTED, not softened.** `CAPABILITY`,
    `UNSUPPORTED_REQUEST`, `PLAY_LINK_SPEECH` and `PLAY_LINK_CARD_TEXT` said the
    skill "cannot start or control playback on any device" / "cannot start
    playback on a device for you". That became false about the skill itself the
    moment this intent shipped. They now name the new ability *and* its limit
    ("cannot switch a screen on", "a device that does not already have Phlix
    open"). A phrase that denies an ability the skill has is as wrong about the
    product as one that claims an ability it lacks. All 21 templates re-swept
    clean against `AlexaHonesty::BANNED_TERMS`.
  - `AlexaSkillController::SUPPORTED_INTENTS` is now pinned EXACTLY rather than by
    a floor: each entry is one capability the skill claims out loud, so adding an
    intent is a decision about what the capability sentences say.

- **Relayed browse can render posters and avatars (S238, hub half).** Measured
  2026-08-05: `GET /api/v1/artwork/{id}` and `GET /api/v1/users/{id}/avatar` were
  **doubly** unreachable over the relay — 403 `proxy.scope_denied` here (in no
  scope map) and then 404 at `Hub\RelayRequestDispatcher::dispatch()` even if they
  had been, because both are **pre-router fast paths** in phlix-server's
  `HttpHandler` (`serveArtwork()`, `serveUserAvatar()`) and so appear in neither
  production route table. Relayed inline browse could therefore serve no images at
  all. This closes the hub half — the 403; the dispatch half is phlix-server's and
  lands separately, so until then these paths 404 instead of 403.
  - Both landed as **anchored** `ServerProxyController::BROWSE_SCOPE_PATTERNS['GET']`
    entries (`#^/api/v1/artwork/[^/]+$#`, `#^/api/v1/users/[^/]+/avatar$#`), each
    mirroring the server's own matcher exactly — **not** as prefixes in
    `BROWSE_SCOPE_ALLOWLIST`. A `/api/v1/users` prefix would have admitted the whole
    `WebPortalRouter` user surface (`me/settings`, `me/favorites`, `me/history`,
    `me/continue-watching`, `me/next-up`, `me/recently-watched`); a `/api/v1/artwork`
    prefix would have admitted an arbitrary sub-tree the server does not serve.
    Every one of those is pinned DENIED as the control beside the allow rows.
  - Adding no new prefix means the S107 write-route enumeration is **not**
    re-opened (it is keyed on `BROWSE_SCOPE_ALLOWLIST['GET']` prefixes). It was
    still run: the only writes at or under either path are
    `POST`/`DELETE /api/v1/users/me/avatar`, both already refused by the hub's own
    method gate, so no `SCOPE_DENY_PATTERNS` entry is owed and no peer route-table
    accident is relied on.
  - `?size=`, and a signed image URL's `exp`/`sig`, are unaffected: the scope gate
    and `hasTraversalSegment()` take the **path** only, and `$request->queryString`
    still reaches the bridge byte-for-byte (S108b) — pinned by a new test, since a
    dropped or re-encoded query string would make every signed poster 401.
  - `hasTraversalSegment()` and its `%2f`/`%5c` refusal are **unchanged**.

- **OpenAPI description + WebSocket documentation (S66 / updates.md #45).** The
  hub's HTTP and socket surfaces are now written down, and — more to the point —
  the writing is checked against the code.
  - New root `openapi.yaml`: OpenAPI 3.1, **117 operations across 95 paths**,
    covering every route `Application::registerRoutes()` composes. Validates
    clean under `@redocly/cli` (0 errors), which a new pinned `openapi` CI job
    now runs on every push. Rule deviations live in the new `redocly.yaml`, each
    with the reason it exists.
  - New `tests/Unit/Http/RouteRegistration/OpenApiSpecMatchesRouterTest.php`
    pins the description to the REAL composed router in **both** directions: a
    route the hub serves but does not document fails, and a path documented but
    never registered fails too. Each operation additionally declares its
    middleware chain (`x-phlix-middleware`), compared against what the router
    actually holds, so a route that quietly loses its auth or admin gate is red.
    This is the S204 defect class — a mismatch between two artefacts that
    neither side's tests compared — closed for the whole surface rather than for
    two paths.
  - New `docs/websockets.md`: message and frame catalogs for all five sockets —
    `:8802` server tunnel, `:8803` client mount, `:8804` SyncPlay relay, `:8805`
    hub federation, and phlix-server's `:8097` events socket. The four hub
    surfaces are also declared in `openapi.yaml` under `x-phlix-websockets`,
    with each declared port pinned against the PHP constant (or source literal)
    that defines it.

- **Model Context Protocol server: `POST /mcp` with personal-access-token auth
  (S62, updates.md #42).** The hub speaks MCP, so an AI assistant can enumerate
  and query the media servers a user owns, over the existing relay, without any
  new trust boundary.
  - **Transport and dispatch.** `POST /mcp` answers JSON-RPC 2.0 for
    `initialize`, `ping`, `tools/list` and `tools/call`. Batches (a top-level
    array) are refused by name — MCP removed batching in its `2025-06-18`
    revision.
  - **Tools.** `list_servers`, `list_libraries`, `search_media`, `get_media`,
    `get_playback_info`. Every call runs through `McpToolContext`, which
    re-derives the presenting token's `user_id` and hands the request to the
    production controllers, so the hub's ownership and relay browse-scope checks
    apply unchanged. **A token can only ever narrow what its user could already
    do; it can never widen it.**
  - ⚠ **`start_playback` / `get_stream_url` were deliberately NOT built.**
    `/media/{id}/stream` is a phlix-server pre-router fast path that is not
    dispatched over the relay, and HLS/DASH need a transcode WRITE.
    `get_playback_info` shipped in their place.
  - **Auth.** `phlix-mcp-`-prefixed personal access tokens, stored as SHA-256
    hashes only — the plaintext is returned exactly once, at mint, and cannot be
    retrieved again. Managed through `GET`/`POST /api/v1/me/mcp-tokens` and
    `DELETE /api/v1/me/mcp-tokens/{id}` (migration `044_mcp_tokens`).
  - **Expiry sweeping** is wired into `IdleReaper::reapDbMaintenance()`, which is
    armed at 60s, rather than a bare `Timer::add(86400)` — the latter never fires
    on a restarted box, which is the normal state of a home server.
  - **Scopes.** A closed four-member vocabulary (`McpScopes`) —
    `mcp:servers:read`, `mcp:library:read`, `mcp:playback:read` and, from S63,
    `mcp:playback:control`. Unknown values are dropped rather than stored, so a
    typo becomes "no scope" (fail closed) instead of a scope that silently
    matches nothing later.

- **MCP SSE transport, protocol-version negotiation, and the flagged
  `playback_control` tool (S63, updates.md #42).** `GET /mcp` opens the
  server-sent-events stream the MCP specification expects for server-initiated
  messages.
  - **Protocol version, two different checks on purpose.**
    `initialize.params.protocolVersion` is *negotiated*: the hub echoes
    `2025-06-18`, `2025-03-26` or `2024-11-05` when asked for one of them, and
    otherwise answers `2025-06-18` and reports the substitution in
    `result._meta`. The `MCP-Protocol-Version` header on later requests is
    *verified*, not negotiated.
  - **Four JSON-RPC correctness defects closed**, each invisible to the suite
    that shipped them: `jsonrpc` was never inspected at all; a non-string/int/null
    `id` was coerced to `null` and the request answered anyway, leaving the client
    waiting on an id it would never see echoed; `JsonRpc::error()`'s `data`
    parameter had **zero** production callers; and the empty-result encoding was
    a schema violation the real SDK client rejects outright
    (`expected object, received array`, transport tears down) because
    `json_encode([])` emits `[]` while every MCP result type is an OBJECT.
    ⚠ **No decoding test could ever have seen the last one** —
    `json_decode('{}', true)` and `json_decode('[]', true)` are BOTH `[]` in PHP.
    It is pinned by asserting the raw body string.
  - **`playback_control` is default-off** (`config/server.php`, compared
    `=== true`) and is not even appended to the tool registry when disabled.

- **MCP token management in the hub UI (S243 carry-out).** `/app/mcp-tokens` is
  linked from the hub navigation and `@phlix/ui` is repinned to the release
  carrying the page, so the mint/list/revoke API shipped by S62 finally has a
  surface a user can reach. Until this, the API existed and nothing rendered it.

- **The hub's MCP scope vocabulary is pinned to `@phlix/contracts` (S249).**
  `McpScopesContractTest` compares `McpScopes::all()` and
  `McpTokenService::TOKEN_PREFIX` against a byte-for-byte vendored copy of
  `dist/mcp-scopes.json` from the tag named in `tests/fixtures/contracts/PIN`.
  - The check it replaces lived in phlix-ui behind
    `it.runIf(existsSync(<sibling phlix-hub path>))`. CI has no such sibling, so
    it **never executed and reported as PASSING**. It closed the direction that
    mattered least: a hub writer adding a fifth scope got green CI in every
    repo, with phlix-ui and contracts agreeing perfectly while both were wrong
    about the server.
  - The floor on the member count is asserted on **both** sides **before** the
    comparison, so a truncated or wrong-keyed fixture cannot reduce the gate to
    `assertSame([], [])` — a gate that inspects nothing wearing the costume of
    one that inspects everything.

- **No real MCP client had ever touched the hub, and nothing in CI could have
  noticed (S329).** The SSE transport claim behind S62/S63 rested on 14 unit
  test files that drive `RecordingStreamTimers`; PHPUnit never enters the
  Workerman event loop, so the timer/keep-alive cases said nothing about a live
  connection. Measured on master: greps for `modelcontextprotocol|mcp-sdk`
  across `composer.json`, `package.json`, `tests/` and `scripts/` returned
  nothing. This step lands the S57/S305 real-harness shape for the hub — a
  dedicated CI job (`Real MCP Client SSE Session`) that:
  - fails cheaply via `scripts/ci-mcp-e2e-prereqs.php` when node, the pinned
    `@modelcontextprotocol/sdk` (1.30.0, from a committed `package-lock.json`),
    the boot extensions, or the phpunit E2E wiring is missing;
  - applies the migration chain to a MySQL 8 service container and seeds a user
    plus two PATs through the REAL `McpTokenService`
    (`scripts/mcp-e2e-seed.php`, round-tripped through `validate()`);
  - boots the real hub on `:8800` and drives it with the OFFICIAL SDK client
    (`tests/E2E/Mcp/mcp-client-session.mjs`, a thin wrapper over
    `StreamableHTTPClientTransport`) through initialise → tools/list → one tool
    call → clean close, plus a denied-scope case and a broken-transport
    negative control;
  - reads its own JUnit report afterwards and fails when any required case is
    absent, skipped, or asserted nothing (`scripts/assert-mcp-e2e-ran.php`,
    printing its denominator) — a skipped gate counts as SUCCESS with no branch
    protection in this estate, so the job deliberately has no `needs:` and the
    wiring is pinned by `tests/Unit/Support/McpE2ECiWiringTest.php`.
  - The two plan risk-notes that motivated the denied-scope case were verified
    stale on this branch: scope checks are exact `in_array(..., true)`
    (`McpScopes`, `McpToken`, `McpToolRegistry`) with no substring prefix
    matching, and `McpTokenController::create()` refuses empty/unrecognised
    scope lists (fail-closed, S261). The denied-scope case is still shipped
    because it is in the acceptance criteria and would red if the scope gate is
    ever emptied.

- **The S204 cross-repo path assertion finally has an automated home (S411).**
  S204 landed the measurement — `scripts/assert-cross-repo-hub-paths.php`
  compares the path literals hub and server write against each other in real
  source — and S411 measured the half S204 left open: NOTHING ran the script.
  No workflow in either repository invoked it, so a planted hub⇄server path
  divergence would still ship green, the exact silent-gap class S204 opened.
  The fix is a tenth job in the hub's CI (`Cross-Repo Path Contract`): it
  fetches public phlix-server master at depth one, anonymously — no token, the
  way snapshot-currency already reads it — and treats a failed fetch as a loud
  failure, because a job that cannot measure the other side must not report
  success; then it executes the assertion, which compares BOTH contract arms
  and exits non-zero with a `::error::` annotation on any disagreement,
  missing file or pattern-count drift. The job deliberately has no dependency
  chain and no advisory mode: a skipped or soft-failing gate reads as SUCCESS
  with no branch protection in this estate.
  - The workflow's job set is otherwise unpinned — measured: adding and
    removing a tenth job passes every pre-existing parser of `ci.yml` — so
    the absence cannot silently return:
    `tests/Unit/Support/CrossRepoPathAssertCiWiringTest.php` extracts the job
    block by indentation with comment lines stripped, and pins the fetch, the
    invocation, the unconditional-run shape, and that the script it points at
    exists on disk and parses.
  - AC-first proof on the real venue: a temporary one-path rewrite on the hub
    side reddened the new job on GitHub's runners with the named error, and
    the revert re-greened it.

### Fixed

- **The :8804 SyncPlay relay authenticated the `Sec-WebSocket-Protocol:
  bearer, <token>` carrier (S237) but never echoed a subprotocol in its 101, so
  strict RFC 6455 clients aborted the handshake and no browser carrier worked
  (S355).** Workerman sends only headers set on `$connection->headers`, which
  stayed empty after the authenticated handshake — browsers and undici (the
  S298 ui consumer's `new WebSocket(url, ['bearer', token])`) treat a 101
  without a response subprotocol as a failed negotiation: no `open`, close
  1006.
  - `SyncPlayRelayWorker::onWebSocketConnect()` now sets `$connection->headers`
    after a successful authenticated handshake, echoing ONE of the client's
    OFFERED subprotocols — the authenticated token — gated on the token being
    among the offered entries (RFC 6455 §4.1); `Authorization: Bearer`-only
    clients get no echo, so header carriers are unaffected.
  - The echo is the token ALONE, not the comma-joined `bearer, <token>`: the ui
    consumer offers `bearer` and `<token>` as separate protocols, and a strict
    client rejects a response protocol not in the offered list — the joined
    form reproduced the same 1006 (probed against undici 7.29.0).
  - Pinned by a unit test that FAILS on the pre-fix code (empty headers) and
    PASSES after (echo present), alongside the existing S237
    extraction/authentication tests.

- **The maintenance worker crash-looped invisibly whenever its database was
  unreachable, and every signal an operator would check said the container was
  fine (S312).** Measured against master `65763eb`, `docker run --network none`,
  image built from `Dockerfile` on `ghcr.io/detain/phlix-base:latest`:
  - the `phlix-hub-maintenance` process was killed and re-forked **every 61
    seconds** — pids `22 → 281 → 350 → 443 → 536 → 635 → 734` — so its process
    `etime` read `0:39` against the container master's `4:41`, and
    `.logs/workerman.log` gained **exactly three** identical stack traces per
    incarnation, timestamped 60 s after each fork;
  - throughout, `docker inspect` reported `healthy` and `RestartCount=0`, and a
    control with a reachable MySQL held **one** pid (`39`) for the whole
    4-minute window with zero traces.
  - **Three throwers, all `PDOException: SQLSTATE[HY000] [2002] Connection
    refused` out of the lazily-connecting pool:**
    `Hub/RelaySessionManager.php:231` via `Relay/IdleReaper.php:303`
    (`reapDbMaintenance()`), `ServerReaper.php:135` via `ServerReaper.php:119`
    (`tick()`), and `Federation/FederationSessionManager.php:201` via the
    federation-reaper closure in `HubServicesProvider`.
  - 🚨 **The cause was NOT "an uncaught exception at worker startup", which is
    what it looks like.** The arming path was already fully guarded, and the
    first throw came 60 s after the fork, from a TIMER. `Events/Swoole.php`'s
    `safeCall()` *catches* the throw and hands it to the error handler
    `Worker::run()` installs — `Worker::stopAll(250, $exception)`. In a child
    that sets `STATUS_SHUTDOWN`, stops the loop, and lets `Worker::run()` fall
    through to **`exit(0)`**. Exit code **zero** is why nothing reported it:
    `Worker::monitorWorkersForLinux()` logs a dead child only on a NON-zero
    status, and `RestartCount` counts *container* restarts, not worker re-forks.
    An isolated control in the same image — one worker, one 3 s timer,
    `Worker::$onWorkerExit` printing the raw wait status — produced
    `raw_status=0 exitcode=0 signalled=no` on every re-fork when the callback
    threw, and **one pid surviving every tick** when the identical callback
    caught its own exception.
  - **Decision: degrade, not exit.** A fast exit plus a supervisor respawn is a
    legitimate strategy, but all three things that make it legitimate were
    missing here — the exit was indistinguishable from a clean stop, Workerman's
    master re-forks immediately with **no backoff** (the 60 s cadence was just
    the timer interval), and restarting cannot make an unreachable database
    reachable. The sweeps are idempotent and periodic, so a failed sweep now
    costs one skipped sweep and the next tick retries.
  - `IdleReaper::startDbMaintenance()` and `ServerReaper::start()` now arm
    guarded callbacks (`runDbMaintenanceGuarded()` / `runTickGuarded()`), the
    federation closure guards itself, and `MaintenanceWorker::start()` installs
    a loop-level backstop for any callback nobody thought to guard.
  - **And it is now visible.** The maintenance worker writes a small liveness
    record (`var/maintenance-heartbeat.json`, `Health\MaintenanceHeartbeat`) that
    the HTTP workers read, and `/health` answers **503** with
    `{"status":"unhealthy"}` when no sweep has completed inside
    `maintenance.stale_after_seconds` (default 180 = 3 × `poll_seconds`), so
    `curl -fsS` fails and the container stops reporting `healthy`. The record is
    stamped by the SWEEP, not by a beat of its own — each looping incarnation
    lived a full 60 s, so an "I am alive" timer would have stayed fresh across
    every re-fork — and `armed_at` is lineage-scoped so a re-fork cannot renew
    its own startup grace. A worker that is alive but whose sweeps are failing
    reports `maintenance.status: "degraded"` in the body and stays **200**: it is
    a different condition from "the worker is gone", and a database blip should
    not pull a reachable hub out of an HAProxy pool.
  - `scripts/docker-boot-smoke.sh` gains a `maintenance-liveness` check that
    reads the `/health` body **and** the kernel's own `etime` for the worker
    against the container master's, because a signal derived from the thing it
    is checking can self-adjust and `etime` cannot.

- **The hub fetched a version marker from `raw.githubusercontent.com` on the
  BOOT path, and on an egress-filtered box that hung the maintenance worker
  (S308).** `CoreUpdateCheckWorker::start()` ran one check synchronously from
  `HubServicesProvider::startDbMaintenanceTimers()`, i.e. inside
  `MaintenanceWorker::onWorkerStart()`. Measured in a container on 2026-08-10,
  against `s308-hub:master` built from `Dockerfile`:
  - **DNS answers, the connect fails** (`--add-host raw.githubusercontent.com:127.0.0.1`):
    **two** `stream_socket_client(): Unable to connect to
    tcp://raw.githubusercontent.com:443 (Connection refused)` warnings on stdout
    for **one** logical check — vendor `ConnectionPool::fetch()` dials, the
    connection goes `CLOSING`, and vendor `Client::process()` then calls
    `reconnect()` and dials again. That is the repeated warning this step was
    raised on.
  - **DNS blackholed** (the ordinary shape of an air-gapped or egress-filtered
    install): the Swoole-hooked resolver never returned. `start()` never
    returned either, its `Updates: core update check worker started` line was
    never written, and **the daily poll timer was never armed** — the update
    check was dead exactly where an operator most needs to hear that a release
    shipped, with an `onWorkerStart` coroutine parked for the life of the
    process. Nothing armed after that line would have run at all.
  - 🚨 **A hung boot fetch and a clean boot look IDENTICAL in a log.** Both
    produce zero warnings. The container reached `healthy` in both arms, so the
    only tell was the ABSENCE of a debug line. The attribution was made by
    changing one variable at a time: `HUB_UPDATES_MARKER_URL` moved the
    warning's host and port to `s308-marker.invalid:80`, and
    `HUB_UPDATES_CHECK_ENABLED=0` removed both warnings while still logging
    `core update check is disabled, skipping fetch` — a positive control proving
    the code path ran and chose not to fetch.
  - **The fetch is now off the boot path entirely.** `start()` arms one
    persistent 60-second sweep and performs no I/O; each sweep calls
    `CoreUpdateCheckService::checkIfDue()`, which touches the network only when
    `poll_seconds` has genuinely elapsed since the persisted
    `updates.last_checked_at`. That keeps what the boot catch-up existed for — a
    bare `Timer::add(86400, …)` never fires on a box that restarts more often
    than the interval — and is strictly better on a box that restarts often: the
    old shape fetched once per PROCESS START, this one fetches once per
    INTERVAL. Same cadence and same argument as
    `IdleReaper::reapDbMaintenance()`'s S62/S286 pruners; kept out of that class
    because every task in it is a pure DB prune and it would have been the
    thirteenth constructor argument and the ninth nullable dependency there.
  - **Single flight and a real deadline.** A second check while one is
    outstanding is refused (a 60-second sweep against a transport that never
    answers would otherwise park a coroutine a minute, forever), and a one-shot
    `Timer` records a timeout after `deadline_seconds` so the guard cannot wedge
    the feature until the next restart. ⚠ `deadline_seconds` is **not** a
    duplicate of `timeout_seconds`: the vendor client's timeout is enforced by a
    timer that inspects connections it has already created, and the measured
    hang is in `stream_socket_client()` before there is one.
  - **Logged once.** An identical repeated error warns the first time and drops
    to `debug` after that; a success re-arms the warning. An air-gapped install
    answers the same way every day, forever.
  - New: `HUB_UPDATES_SWEEP_SECONDS` (60) and `HUB_UPDATES_DEADLINE_SECONDS`
    (20). `HUB_UPDATES_CHECK_ENABLED=0` remains the supported way to make an
    install perform no outbound request at all.

- **`tests/` had never been under phpcs, and the linter check was green the
  whole time (S299).** Measured 2026-08-10 at `f4ab19f`: `phpcs.xml.dist` named
  only `src` and `scripts`, and the CI step ran phpcs with an explicit PSR12
  standard over `src/` — which ignores the ruleset file entirely. Running the
  standard over the test tree reported **696 errors and 141 warnings across 69 of
  its 241 files**, none of them from any single recent commit. The
  "PHP CodeSniffer (PSR-12)" check had been green on every commit since the
  workflow was written.
  - 🚨 **A gate that inspects zero files is indistinguishable from one that
    passes** — same exit 0, same green tick, usually *less* output. Nothing on
    the old happy path ever stated a file count, so "0 files in `tests/`" and
    "241 clean files in `tests/`" looked identical. The replacement,
    `scripts/assert-phpcs-corpus.php`, prints `N / N (100%) files inspected` for
    every path, fails below a **hard-coded** floor (`src` 180, `scripts` 6,
    `tests` 220 — literals, because a count derived from its own subject
    self-adjusts and can never fail), cross-checks phpcs's file list against the
    files actually on disk, and takes its verdict from the JSON report's totals
    rather than from **phpcs's exit code, which is not read at all**.
  - **`tests/` gets the same standard as `src/`, with no exemptions.** The
    evidence supported it: 2441 of the tree's 3127 methods were already
    camelCase, so the 686 `snake_case` names were minority drift rather than a
    convention, and every one of the 141 over-long lines was ordinary wrappable
    code, not an unbreakable fixture literal. A per-sniff exemption would have
    enshrined the drift and silently admitted every future violation of it.
  - **The reformat cannot have changed what any test asserts.** All 75 changed
    files were compared token-by-token against `origin/master` with whitespace
    removed and the rename map applied: the executable token stream is
    **identical** in every one. Three files additionally carry comment-only
    edits. The suite reports the same **4060 tests, 28923 assertions, 0 skipped**
    before and after.
  - Verified by `tests/Unit/Support/PhpcsCorpusGateTest.php`, which drives the
    real gate against a planted violation (red, naming the file), against an
    empty directory (`0 / 0` is a **failure**, not a pass), and against a clean
    one (green) — with the real corpus counts asserted above their floors in
    every case, so a red caused by "phpcs found nothing" cannot be mistaken for a
    red caused by the plant.

- **`openapi.yaml` told clients the hub's most privileged MCP scope did not
  exist (S260).** Measured 2026-08-07: `McpScopes::all()` returns **four**
  scopes; `components.schemas.McpScope` enumerated **three**, omitting
  `mcp:playback:control`.
  - 🚨 **Worse than an omission.** The schema's own description says the set is
    *closed* and unknown values are *dropped* — so the spec affirmatively told a
    reader that the fourth scope would be **rejected**, while
    `McpTokenController::create()` grants it **by default** whenever `scopes` is
    omitted. `McpScope` is referenced by `McpTokenMintRequest`,
    `McpTokenMinted`, `McpTokenSummary` and `McpTokenList.available_scopes`, so a
    spec-generated client got a request type that could not express, and a
    response type that could not parse, the scope the server issues by default.
  - **Why it drifted, and the actual lesson.** There are three published
    statements of the vocabulary and only two had a gate: S249 pins
    `McpScopes` against `@phlix/contracts`, and `OpenApiSpecMatchesRouterTest`
    pins `paths` — **paths only**. Nothing pinned any schema `enum` to a PHP
    constant. The two sources with a gate agreed and the one without a gate was
    the one that was wrong; that is the gate map predicting the defect's
    location, not a coincidence.
  - New `McpScopeOpenApiEnumContractTest` is the missing pin. It reads the enum
    out of the committed YAML and compares it, exactly and in order, against
    `McpScopes::all()` — two genuinely independent sources, because an equality
    assertion between two lists built from the same source self-adjusts and can
    never red. Verified by mutating **each side separately**, by renaming a
    member without changing the count, and by shrinking **both** sides equally
    (which the anti-vacuity floor catches and `assertSame` would not).
  - Also corrects `McpTokenMintRequest.scopes`, which claimed omitting the field
    grants "every read scope". It grants every scope, including the write one.
    **Whether that default is right is a separate question and is not settled
    here** — this change makes the document describe the shipped behaviour, it
    does not change the behaviour.

- **`FederationWorker`'s docblock named the wrong port.** It said leaf hubs
  connect to `ws://master-hub:8804/…` — the SyncPlay relay's port — while
  `DEFAULT_PORT` has always been `8805`. Documentation-only, but it is the sort
  of error nothing catches while the constant is the only thing anyone runs.

- **Core update check (S75 / updates.md #48).** The hub now learns when a newer
  hub release exists, instead of an operator having to watch the repository.
  - New root `VERSION` marker file, kept in lockstep with
    `Phlix\Hub\Version::VERSION` (pinned by
    `tests/Unit/Hub/Updates/VersionMarkerFileTest.php` — the file is what every
    other install compares itself against, so drift in either direction is a
    bug).
  - New `Phlix\Hub\Hub\Updates\CoreUpdateCheckService`: fetches the remote
    marker, compares it against the compiled constant, and PERSISTS the result
    in `hub_settings`. New `config/updates.php` with `check_enabled` (default
    **true**), `marker_url`, `update_command`, `poll_seconds`, `timeout_seconds`
    — all env-overridable (`HUB_UPDATES_*`).
  - New `CoreUpdateCheckWorker`: a **boot catch-up check plus** a daily poll,
    armed on the dedicated `count=1` maintenance worker. A bare
    `Timer::add(86400, …)` never fires on a box that restarts more often than
    the interval, so the immediate check is not an optimisation — it is the
    only thing that runs on most installs.
  - New admin API, gated `[auth, admin]`:
    `GET /api/v1/admin/updates/status` and
    `PUT /api/v1/admin/updates/settings` (`{"checkEnabled": bool}`).
  - Outbound I/O is non-blocking and event-loop driven
    (`workerman/http-client`, callback mode — never `file_get_contents`, never
    a coroutine-conditional code path), and **no HTTP handler ever reaches the
    network**: the status endpoint reads persisted state only.
  - **The hub never applies an update.** There is deliberately no apply/upgrade
    route; the status payload carries a copy-to-clipboard `curl … | sudo bash
    -s -- --update -y` command for the operator to run themselves. No git, no
    composer, no systemctl from a web request.
- **`scripts/install.sh` now applies the Workerman kernel tuning, on both fresh
  install and `--update`.** Implements the applicable parts of the
  [kernel-optimization appendix](https://www.workerman.net/doc/workerman/appendices/kernel-optimization.html):
  - `LimitNOFILE=1048576` in the systemd unit. This is the one that mattered:
    systemd does **not** read `/etc/security/limits.conf`, so the hub was
    running at systemd's soft default of **1024** open files. That bites here
    harder than anywhere else in the stack — the relay surfaces (`:8802`
    servers, `:8803` clients) run on `count=1` workers, so a *single* process
    holds a socket for every paired server and every connected client at once,
    and the hub would stop accepting tunnels with "Too many open files" long
    before any other resource ran out. Retrofitted into existing units by
    `--update`, only when the directive is absent.
  - `/etc/sysctl.d/99-phlix-hub-net.conf` — `net.core.somaxconn=65535` (was
    4096, and it silently clamps every listen backlog),
    `tcp_max_syn_backlog=262144`, `netdev_max_backlog=30000`,
    and `ip_local_port_range=16384 65535` (a *widening* — 49,152 ephemeral
    ports vs the 28,232 of the 32768-60999 default; the floor stops at 16384
    rather than the page's 10240 so the registered-port band, which includes
    every port the hub listens on, stays outside the ephemeral range).
  - `/etc/security/limits.d/99-phlix-hub.conf` — nofile soft 65536 / hard
    1048576 for `root` and the service user, covering login shells and CLI
    invocations (systemd is unaffected by this file; see `LimitNOFILE` above).

  Four settings from that page are deliberately **not** applied, each with the
  reason recorded in the generated sysctl file: `fs.file-max` and
  `tcp_max_tw_buckets` would *lower* modern kernel defaults,
  `tcp_tw_recycle` was removed from Linux in 4.12, and `nf_conntrack_max` is
  only meaningful behind a stateful firewall. `--uninstall` removes both
  drop-ins.

- **Music library browse is no longer blocked by the relay proxy (S100).**
  `GET /api/v1/music` is now in
  `ServerProxyController::BROWSE_SCOPE_ALLOWLIST`, so the hub's fail-closed scope
  gate stops rejecting music reads with 403 `proxy.scope_denied`. This removes
  the **hub-side block only** — it does not by itself make hub music browsing
  correct: the paired server's music read path is fixed separately (phlix-server
  S99), and until that lands a relayed music request returns `200` with the
  server's current (wrong) payload — a single bogus `Unknown Artist` — instead of
  a 403. The two changes are required together; this one is the half that stops
  the request being refused at the hub.
  - Previously the 403 was invisible: the SPA's music page swallows the error into
    an empty list, so it surfaced as a permanently EMPTY music library rather than
    a failure — which is why a server-side read-path fix alone would have changed
    nothing for anyone browsing via the hub.
  - The single prefix covers every music READ the SPA issues (`/artists`,
    `/artists/{mbid}`, `/albums`, `/albums/{mbid}`, `/tracks`, `/tracks/{id}` —
    used at play time to mint a `stream_url` — and `/now-playing`), since
    `isWithinBrowseScope()` matches an exact path or a `/`-delimited sub-path.
  - **GET only, deliberately.** phlix-server registers a
    `POST /api/v1/music/scan` under the SAME prefix, so `/api/v1/music` was added
    to the `GET` key ONLY — not to any write key, and not to `HEAD` (the hub
    router registers no HEAD route at all, so a `HEAD` entry would be inert
    configuration; see `BROWSE_SCOPE_ALLOWLIST`). The scan trigger is refused
    twice over: it appears in no allow map, and `/api/v1/music/scan` is pinned in
    the new `SCOPE_DENY_PATTERNS`, so even a read verb is denied rather than
    relying on the server having registered it POST-only. Regression tests assert
    it is never forwarded.
  - Security precondition verified before widening: all music routes sit inside an
    `AuthMiddleware` group on BOTH server dispatch paths
    (`Application::loadMusicRoutes()` and `WebPortalRouter::registerRoutes()`), so
    no unauthenticated surface is exposed. DLNA is untouched — `/dlna`, `/cds`,
    `/scpd` and `/description.xml` remain absent from the allowlist (a test pins
    that), preserving the posture phlix-server's `RelayRequestDispatcher` relies
    on.

- **Per-user relay bandwidth THROTTLE — schema + admin surface (S41, updates.md #50).**
  An admin can now set a sustained per-user relay rate cap chosen from a fixed set
  of levels — 1 / 3 / 5 / 10 / 20 / 50 Mbps or Unlimited. This is a NEW value,
  separate from the existing monthly BYTE-CAP quota (`quota_bytes_in/out`); it
  reuses the same identity + admin plumbing but never touches the quota columns.
  - **Migration `042_relay_user_throttle.sql`** adds a `throttle_bps BIGINT
    UNSIGNED NOT NULL DEFAULT 3000000` column to `relay_user_quotas`, mirroring
    the migration-038 `max_concurrent_streams` column exactly (same per-period
    rollup row). Default is 3 Mbps (`3000000`); `0` means Unlimited.
  - **`PUT /api/v1/admin/users/{id}/throttle`** (`UserQuotaController::setUserThrottle()`)
    mirrors `PUT …/quota`: same `AuthMiddleware` + `AdminMiddleware` gate plus the
    controller's inline `requireAdmin()`, same JSON envelope + audited mutation
    (`user.throttle.set`). The body `{ "throttle_bps": int }` is validated against
    the fixed allow-list of levels (any other value → 400 `invalid_throttle`).
    The current value is surfaced as `throttle_bps` on the existing
    `GET …/bandwidth` and `GET /api/v1/me/bandwidth` payloads.
  - **`RelaySessionManager::setUserThrottle()` / `getUserThrottleBps()`** persist
    and read the value (upsert on the current-period row; unconfigured users read
    back the 3 Mbps default, a stored `0` reads back as Unlimited).
  - **No enforcement yet.** S41 is schema + admin surface only; the actual rate
    limiting (token buckets on the WS relay + HTTP proxy paths) lands in S42/S43.
    The admin dropdown UI lives in the separate `@phlix/ui` repo (the hub SPA is a
    build of it, pinned by tag) and currently has no quota control to sit beside —
    the throttle control is a follow-up in that repo.

- **Per-user relay bandwidth THROTTLE — enforcement on the native-client WS relay
  path (S42, updates.md #50).** The `throttle_bps` value persisted by S41 is now
  ACTUALLY enforced for clients that reach a NAT'd server over the client relay
  WebSocket (`:8803`). An unconfigured user is capped at the 3 Mbps default; `0`
  means Unlimited (unthrottled). The HTTP-over-relay proxy path is enforced
  separately in S43.
  - **New `Relay\TokenBucket`** — a small, dependency-free, monotonic-time byte
    token bucket (rate + burst capacity, injectable clock) shared as the reusable
    enforcement primitive (S43 will reuse it). It never blocks or owns a timer.
  - **`Relay\ClientConnection`** now carries the owning user's `throttleBps` and,
    when a finite cap applies, a per-connection `TokenBucket` sized from it
    (capacity = rate × 1 s burst). `0` builds no bucket (Unlimited).
  - **`Relay\Tunnel::sendToClient()`** consults the per-connection bucket: when
    tokens are available the frame is delivered and debited; when the bucket is
    dry the frame is re-queued into the EXISTING per-channel `pendingClientFrames`
    backlog and released by a 50 ms `Workerman\Timer` drain as tokens refill.
    Unlimited (`0`) bypasses the bucket, queue, and timer entirely (unchanged fast
    path). Throttling is strictly per-CHANNEL — it NEVER `pauseRecv()`s the shared
    server tunnel, so one throttled/slow user cannot throttle the other users
    multiplexed over the same server connection.
  - **Bounded buffer.** The rate-limit backlog reuses the existing
    `MAX_CLIENT_QUEUE` cap; a throttled channel that sustains over-rate input past
    the cap has ONLY that channel closed (a visible per-channel failure), never the
    whole tunnel and never the shared server — so memory cannot grow without bound.
  - **`throttle_bps` is resolved at mount** (`TunnelManager::acceptClient()`,
    fed the authenticated user id from `ClientRelayWorker` →
    `ClientMountController`), fail-OPEN: a lookup error mounts the connection
    Unlimited rather than refusing/delaying the mount.

- **Per-user relay bandwidth THROTTLE — enforcement on the browser HTTP-over-relay
  proxy path (S43, updates.md #50).** The same `throttle_bps` cap is now enforced
  for browser playback proxied through the hub (`/api/v1/servers/{id}/proxy/…`
  HLS/DASH segments + the direct-play byte stream), completing S42's WS-path work
  so both remote-streaming paths pace to one cap. `0` = Unlimited streams
  unthrottled; an unconfigured user is capped at the 3 Mbps default.
  - **Reuses `Relay\TokenBucket`** (the S42 primitive — not reimplemented) via a
    new static named-constructor `TokenBucket::fromThrottleBps()` that builds a
    bucket from a bits/sec cap (bits→bytes, 1 s burst capacity) or returns `null`
    for Unlimited — the SAME rate/capacity the WS `ClientConnection` builds.
  - **`ServerProxyController::buildStreamingResponse()`** resolves the owning
    user's durable throttle once at stream admission
    (`RelaySessionManager::getUserThrottleBps()`) and hands the bucket to the
    response-body sink; the buffered JSON-browse path is unaffected.
  - **`Http\ConnectionResponseSink::body()`** paces each response-body fragment
    against the bucket before releasing it and debits it only after a successful
    send. The wait is a COROUTINE yield (`Workerman\Timer::sleep`) — never a
    blocking `sleep()` — so the resident worker keeps serving every other request;
    Unlimited (null bucket) takes the unchanged fast path.
  - **Bounded buffer.** The sink buffers nothing (O(1) pass-through); a paced sink
    stops pulling the bridge's capacity-bounded stream channel, so throttling
    exerts real upstream back-pressure through the SAME mechanism as a slow browser
    — the hub never queues the body without bound.

### Fixed

- **A single migration chain apply now leaves every ledger row with a real
  checksum, so edit-detection is live after ONE run instead of two (S199).**
  `MigrationRunner::run()` collects the checksums the schema could not accept
  during the loop — the `migrations.checksum` column does not exist until
  migration `041_migrations_checksum.sql` runs, which happens part-way through the
  chain — and flushes them once after the loop. Measured against MySQL 8.0.46 on
  an empty database, before: `run 1 -> rows=29 nulls=26`, i.e. 26 of 29 migrations
  had `checksum IS NULL` and an edit to any of them could not be detected, until
  whenever a second run happened to backfill; nothing in the deploy path
  guarantees one (`scripts/run-migrations.php` runs once per deploy). After:
  `run 1 -> rows=29 nulls=0 zeros=0 mismatched=0`. The flush only writes the
  `checksum` column of rows that are already recorded, so it cannot mark anything
  applied that was not, and a migration that fails mid-loop still throws before
  reaching it and is still re-runnable.
  `tests/Integration/Migrations/MigrationRunnerIntegrationTest::testChainApplyLeavesEveryLedgerRowWithItsOwnOnDiskChecksum`
  asserts the invariant against a real database: no NULL, no all-zero sentinel,
  and every recorded value equal to the comment-normalised md5 of its own file.
- **`isMissingChecksumColumnError()` no longer matches itself (S199).**
  `Workerman\MySQL\Connection` prefixes the failing SQL onto the `PDOException`
  message — measured: ``SQL:INSERT INTO `migrations` (filename, checksum) ...
  SQLSTATE[42S22]: Column not found: 1054 Unknown column 'checksum' in 'field
  list'`` — and every statement guarded by that classifier mentions `checksum` in
  its own SQL. Testing for "unknown column" plus "checksum" anywhere in that
  string therefore also matched an unknown-column error about a *different*
  column, swallowing a genuine schema fault as a "pre-041 database" and silently
  degrading to name-only recording. The classifier now drops the echoed SQL
  (everything before the last `SQLSTATE[`) and requires the column name quoted as
  MySQL renders it in error 1054.
- **The migration integration test no longer dumps its own expected warning on the
  suite's stderr (S199).** `testDivergedChecksumTriggersReapplyAndRefresh` plants
  `str_repeat('0', 32)` as a recorded checksum on purpose and then runs the
  migrator, so every full PHPUnit run against a real database printed
  `WARNING: migration 001_users.sql checksum diverged
  (recorded=00000000000000000000000000000000 current=22ebae62966f94a03c276888dad726a1)`.
  That line was read as a production defect; it is the fixture. Pinned by A/B:
  running only that test reproduces the line, running the other eight cases of the
  same class emits 0 bytes of stderr. The production hub's ledger was audited
  read-only in the same session — 29 rows, 0 NULL, 0 zero — so no data needed
  backfilling. The test now redirects PHP's `error_log` destination for the
  duration of the call and ASSERTS the warning (file name, `recorded=`, and
  `current=`), which is strictly more than it checked before; the runner's
  `error_log()` call and the divergence branch itself are untouched, and an
  all-zero recorded checksum is still treated as divergence rather than
  special-cased away.

### Changed

- **The phpcs CI gate no longer hides warnings (S109).** `.github/workflows/ci.yml`
  ran `phpcs --standard=PSR12 -n --colors src/`; `-n` suppresses warnings entirely,
  which is how a PSR-12 line-length regression reached review during S100. The flag
  is gone. Because removing it alone would have turned `master` red — measured on
  `origin/master`: `A TOTAL OF 0 ERRORS AND 6 WARNINGS WERE FOUND IN 5 FILES`, exit
  1 — the six pre-existing over-120-character lines are reflowed in the SAME commit
  (`Application.php`, `Common/Container/Providers/HubServicesProvider.php`,
  `Hub/RelaySessionManager.php`, `Relay/RelayProxyManager.php`, and two in
  `SyncPlay/SyncPlayRelayWorker.php`). All six are pure reflows: a multi-line call
  or signature, a wrapped `@param` continuation, and a SQL column list split to
  match the shape the sibling statement in the same method already uses. No warning
  was silenced with an inline `phpcs:ignore`, and no baseline was added.
  `vendor/bin/phpcs --standard=PSR12 src/` is now `0 errors / 0 warnings`, exit 0.
  ⚠ Note for future runs: phpcs exits non-zero on WARNINGS alone, so judge a run by
  its `FOUND n ERRORS AND m WARNINGS` lines and never by the exit code.
  (⚠ As of S333 the ruleset's `<arg value="np"/>` — which S299's gate had made
  LIVE by invoking `phpcs --standard=<repoRoot>/phpcs.xml.dist` — is gone, and the
  `scripts/add-headers.php` SideEffects warning it shielded was fixed by refactoring
  that script to closures. The gate now fails the build if any `<arg value>` re-adds
  the `n` flag.)

### Security

- **`/api/v1/search` removed from the relay-proxy browse allowlist — the sixth
  and last upstream-less prefix (S165).** The S107 follow-up below dropped five
  dead prefixes and deliberately left `/api/v1/search` alone for scope
  discipline, even though the same route dump already showed it matching
  nothing. This change removes it from BOTH read keys. Re-established by
  execution, independently of that audit: booting both production registrars
  (`Application::loadRoutes()` + `WebPortalRouter::registerRoutes()` — the exact
  pair `RelayRequestDispatcher::dispatch()` consults) yields **379 routes, zero
  of them at or under `/api/v1/search` for any method**, zero parametric routes
  matching it, and zero catch-alls under `/api/v1/`; a **live dispatch** of
  `GET|HEAD /api/v1/search` through that pair returns **404**, while
  `GET /api/v1/media/search` returns **401** (route present, auth-gated).
  A route table is not the whole surface, so the four pre-router fast paths in
  `Server\Workerman\HttpHandler` were probed too — `serveStatic` (returns null
  for every `/api/` path), `serveArtwork`, `serveUserAvatar`, `serveMediaStream`
  — each with a firing positive control, and `/api/v1/search` misses all four.
  The literal appears **zero** times anywhere in phlix-server (including
  `vendor/` and the built SPA bundles) and in `phlix-mobile-client`,
  `phlix-contracts`, `phlix-docs` and `phlix-hub/web-ui`; its one occurrence in
  `phlix-ui` is an arbitrary placeholder path in a `fetchImpl`-mocked unit test
  of the generic query-param appender, not a caller. **Search itself is
  unaffected** — the real endpoints are `GET /api/v1/media/search` and
  `GET /api/v1/media/search/by-marker`, already inside the surviving
  `/api/v1/media` prefix, and `SearchPage.vue` has always called the former.
  Both are now pinned as still-forwarded so the over-removal direction is red
  too. Net effect is attack-surface reduction only: the prefix delivered no
  feature but pre-authorised any future server route landing inside it.

- **Five dead prefixes removed from the relay-proxy browse allowlist (S107
  follow-up).** `ServerProxyController::BROWSE_SCOPE_ALLOWLIST` carried
  `/api/v1/images`, `/api/v1/opds`, `/api/v1/genres`, `/api/v1/studios` and
  `/api/v1/people` under BOTH read keys, and **none of the five matches any
  phlix-server route.** Established by execution, not by grep: booting both
  production registrars (`Application::loadRoutes()` and
  `WebPortalRouter::registerRoutes()` — the exact pair
  `RelayRequestDispatcher::dispatch()` consults for a relayed request) and
  dumping `Router::getRoutes()` yields 379 routes, zero of them under any of the
  five; no client in `phlix-ui`, `phlix-mobile-client`, `phlix-contracts` or
  `phlix-docs` calls any of them either. Three have a real upstream twin at a
  *different* path — posters at `GET /api/v1/artwork/{id}` (a pre-router
  `HttpHandler` fast path the relay dispatcher never reaches), OPDS at the
  root-mounted `GET /opds/v1.2[/…]` (spec-mandated, never under `/api/v1`), and
  genre facets already inside the surviving `/api/v1/media` prefix via
  `GET /api/v1/media/facets`. Each twin stays deliberately OUT of scope and is
  pinned so, because exposing it is a product decision that must re-run the S107
  write-route enumeration first. Net effect is attack-surface reduction only: a
  prefix matching no upstream route delivers no feature, but does pre-authorise
  any *future* server route that lands inside it — bypassing the enumeration.
  The allowlist is now pinned WHOLE against the real constant
  (`test_browse_scope_allowlist_matches_the_pinned_upstream_backed_set`), so any
  re-add or widening is red. Behaviour for every live path is unchanged.

- **The music browse scope's write-refusal is now pinned END-TO-END for `POST`
  (S100 coverage gap).** `deniedMusicScopeProvider` pinned `PUT`, `DELETE` and
  `PATCH` on ordinary music read paths through `proxy()`, but `POST` appeared only
  on `/api/v1/music/scan` — where `SCOPE_DENY_PATTERNS` refuses it before either
  scope map is consulted. So a widening of the **POST** scope (the verb every real
  phlix-server write uses) was pinned only by the reflection-level gate matrix.
  Found by mutation: adding `#^/api/v1/music(/.*)?$#` to the `POST` key of
  `BROWSE_SCOPE_PATTERNS` reddened exactly ONE test and no end-to-end one. Two rows
  added (`POST /api/v1/music` and `POST /api/v1/music/artists`); the same mutation
  now reddens three, as does the prefix-shaped variant. Test-only — the gate itself
  is unchanged and was verified byte-identical (md5) after every mutation.

- **Relay-proxy traversal guard is now decode-safe (S100 follow-up).**
  `ServerProxyController::hasTraversalSegment()` previously scanned the raw path
  plus exactly ONE `rawurldecode()`, so a double-encoded traversal
  (`/api/v1/music/%252e%252e%252fadmin%252fusers`), the path-parameter trick
  (`/api/v1/music/..;/admin/users`) and a NUL-byte variant
  (`/api/v1/music/artists/%00../admin`) were all forwarded to the paired server —
  harmless only because phlix-server never decodes `Request::$path` and anchors
  every route, i.e. because of a peer repo's incidental behaviour. The guard now
  decodes to a fixed point (bounded, 5 passes; a path still changing at the cap is
  rejected) and applies every check — encoded separators `%2f`/`%5c`, literal `\`,
  NUL/control bytes, and `.`/`..` segments split on `;` as well as `/` — to the
  raw path and each intermediate decoding. Legitimate percent-encoding still
  passes (`/api/v1/music/artists/Pink%20Floyd` — artist and album ids are NAMES),
  which is why the guard decodes rather than rejecting every `%`.
  - **Known limitation, deliberate and documented.** Because an encoded separator
    is refused outright, an artist/album/track whose NAME contains `/` or `\` is
    unreachable over the relay — a library containing **AC/DC** (also `N/A`,
    `+/-`, `AC\DC`) shows an EMPTY artist page through the hub, because the SPA
    swallows the 403 into an empty list. This is **not** relay-specific: the name
    is equally unreachable direct, since phlix-server does not decode route
    parameters either. The correct fix is upstream — key music by id and pass the
    name as a query parameter — and is tracked as its own step; the separator
    check must NOT be weakened to accommodate it. Likewise an artist/album named
    exactly `.` or `..` is unreachable by design (a dot is unreserved, so it
    arrives as a real dot-segment). Names that merely CONTAIN dots are unaffected
    (`...`, `S.C.I.E.N.C.E.`, `... And Justice For All`, `Vol. 1`). All of these
    bounds are pinned by tests so they stay deliberate.

- **`SCOPE_DENY_PATTERNS`: the relay proxy no longer depends on phlix-server's
  route table to refuse a scan trigger.** `/api/v1/music/scan` (and any sub-path)
  is now denied for EVERY method before either scope map is consulted, so
  `GET`/`HEAD /api/v1/music/scan` are refused by the hub's own gate instead of
  404-ing server-side purely because that route happens to be registered
  POST-only.
  - The deny list is matched against **every spelling** of the path, not just the
    literal one: each pattern is tested against the raw path AND each successive
    percent-decoding, with `;` treated as a segment terminator, a trailing
    `.`/space stripped from **every segment** and duplicate `/` collapsed. Without
    that, `//scan`, `///scan`, `scan;x`, `scan;`, `scan.`, `scan%20`, `scan%2e`,
    `%73can`, `s%63an`, `sca%6e`, `%53%43%41%4e` and `%2573can` were all still
    forwarded — 404-ing only because phlix-server happens not to decode
    `Request::$path`, not to collapse duplicate slashes and not to strip path
    parameters, i.e. on the very incidental peer behaviour this pin exists to stop
    relying on. All twelve are now regression-tested end to end.
  - The trim is applied **per segment, not to the path tail**. A tail-only trim was
    evaded by a *composition* of two rules the pin already claimed: a trailing
    dot/space on the `scan` segment is no longer trailing on the path as soon as
    anything follows it, so `scan.` was denied while `scan./`, `scan.;`, `scan.;x`,
    `scan%20/` and `scan./status` were forwarded — 210 of the 1,464 suffixes of
    length ≤3 over `{. ␠ ; / x %20 %2e %2E %3b %25 status}`. Now 0 of 1,464 (and 0
    of a wider 6,139-path sweep), with no new refusal on a legitimate name; the
    five representatives are pinned end to end.
  - Scope of the guarantee, stated precisely — this is the exact bound. The pin is
    authoritative for four transformations and for **any composition of them, in
    any order**: (1) percent-decoding up to `MAX_TRAVERSAL_DECODE_PASSES` passes (a
    form still decoding at the cap is refused outright by the traversal guard);
    (2) `;` as a segment terminator, which subsumes path-parameter stripping;
    (3) trailing `.`/space trimmed from every segment; (4) duplicate `/` collapsed.
    It does not model IIS-style overlong-UTF-8 (`%c0%ae`), `%uXXXX` or
    fullwidth-`．` folding, because neither PHP, Workerman nor phlix-server
    performs any of them, so such a form can never become `scan` downstream
    either; nor `+`→space, which is `urldecode()` rather than `rawurldecode()` and
    is applied to a path by no component in the chain (verified by grep against
    phlix-server's `Router`/`Request`/`WebPortalRouter`/`Application`). If a peer
    ever gains one of those, this matcher must be widened in the same commit.
    Encoded/literal separators need no handling here — they are rejected earlier by
    the traversal guard.
  - Normalisation is **deny-match only** and provably cannot widen scope: both
    allow layers read the raw path, the forwarded path is byte-identical to the one
    received, and the two call sites of the decode/normalise helpers can only
    return "deny". `/api/v1/music/albums/Etc.` still reaches the server with its
    dot intact.
  - The **same defect still exists** for `POST /api/v1/libraries/{id}/scan`,
    `/rescan` and `/theme-media/scan`, which sit inside the allowlisted
    `GET /api/v1/libraries` browse prefix and 404 only because the server
    registered them POST-only. That is deliberately left to a follow-up step that
    sweeps every phlix-server write route living under an allowlisted read prefix,
    rather than a spot fix. Relay traffic cannot pass the server's
    `AdminMiddleware` regardless, so the exposure is availability/consistency, not
    privilege escalation.

### Fixed

- **CI reported success for tests it never ran: all 31 real-database tests were
  permanently skipped (S173).** `.github/workflows/ci.yml` had no `services:`
  block, no MySQL and no `HUB_TEST_DB_*`, and every test under
  `tests/Integration/` gates on those variables — so all 31 of them called
  `markTestSkipped()` on every run since the workflow was written, identically on
  master and on branches. Auth, login rate-limiting, the migration chain and the
  relay throttle all had real-DB tests that had **never executed in CI**. ⚠ A
  skipped test is not a neutral absence: PHPUnit exits `0` with *"OK, but some
  tests were skipped!"*, so the signal that nothing was verified looked exactly
  like success.
  - The PHPUnit job now provisions a `mysql:8.0` service, applies the whole
    `migrations/` chain to it with `scripts/run-migrations.php` (a genuine gate —
    the runner rethrows any statement error and the script exits 1), supplies
    `HUB_TEST_DB_*`, and writes a JUnit report.
  - **New `scripts/assert-integration-tests-ran.php`** fails the build when any
    test was skipped, and when fewer than 31 real-database test cases executed —
    the second half because "0 skipped" is also satisfiable by *deleting* the
    integration tests. `tests/Unit/Support/IntegrationDbCiWiringTest.php` pins the
    wiring itself, so removing the service, a `HUB_TEST_DB_*` variable,
    `--log-junit` or the gate step turns the unit suite red on any box.
  - Measured: with the service in place the suite reports **0 skipped** and 31
    real-database tests executed; with the database configuration removed PHPUnit
    still exits 0 with `Skipped: 31` and the new gate turns that green-with-skips
    run **red**.
  - **`tests/Integration/Hub/MyServersFlowTest.php` had rotted into a
    guaranteed-error state** while it was being skipped: it passed `null` for
    `AuthManager`'s now-required `RateLimiterInterface` (6/6 tests raised
    `TypeError`), inserted UNIX timestamps into the DATETIME `servers.last_seen_at`
    / `created_at` (`SQLSTATE[22007] 1292`), omitted the `NOT NULL`
    `public_key_jwk`, and asserted a compact-JSON substring against a
    `JSON_PRETTY_PRINT` body. Repaired against the live schema and the production
    writer; it now passes for the first time.

- **A Swoole/Xdebug shutdown SIGSEGV on master was hidden by
  `shell_exec(… 2>/dev/null)` (S179).** `tests/Unit/Common/Database/Fixtures/transaction_lock_smoke.php`
  and `pool_harness.php` run concurrent Swoole coroutines and exit **139
  (SIGSEGV)** under CI's `coverage: xdebug` shape — PHP's request shutdown calls
  `zend_observer_fcall_end_all()`, which hands Xdebug frames from coroutine stacks
  Swoole has already freed. Both were launched with `shell_exec('… 2>/dev/null')`,
  which returns stdout and **discards the exit status**, and the fixtures print
  their markers *before* shutdown — so the assertions read good output from a
  process that then crashed, and the tests passed.
  - The fixtures now end with
    `SwooleShutdownIsolation::terminateWithoutRequestShutdown()` (an uncatchable
    SIGKILL after flushing), so request shutdown never runs in a process that used
    coroutines, and the new `SwooleFixtureProcess` launcher **asserts** the child
    died of exactly that signal. A child that exits normally, exits non-zero, dies
    of another signal (e.g. SIGSEGV) or overruns its budget now fails the test — on
    pcov as well as Xdebug, so the guarantee is enforced on developer boxes where
    the crash itself cannot manifest. `2>/dev/null` is gone: stderr is captured and
    reported.

- **Per-user relay THROTTLE reverted to 3 Mbps on the 1st of every month (S42
  review, MEDIUM; S41-rooted).** The admin-configured throttle was stored on the
  per-calendar-month usage rollup `relay_user_quotas` (PK `(user_id,
  period_start)`) and read for the CURRENT month only. On the 1st of each month no
  row exists yet for the new period, so `getUserThrottleBps()` fell back to the
  3 Mbps default — silently reverting users set to Unlimited (`0`) or a high cap.
  S42's live enforcement turned that latent revert into real monthly throttling.
  A per-user admin SETTING must be durable, not usage-period-scoped.
  - **New migration `043_relay_user_settings.sql`** adds a dedicated durable store
    `relay_user_settings` (`user_id CHAR(36)` PK, `throttle_bps BIGINT UNSIGNED
    NOT NULL DEFAULT 3000000`, `created_at`/`updated_at`) keyed by `user_id`
    ALONE — no period dimension. It **data-migrates** each user's most-recent
    NON-default `throttle_bps` out of `relay_user_quotas` so no existing admin
    setting is lost (a stored `0` = Unlimited is non-default and is carried
    across). The `relay_user_quotas.throttle_bps` column is left in place but is
    no longer read for throttle.
  - **`RelaySessionManager::setUserThrottle()` / `getUserThrottleBps()`** now
    upsert/read the durable `relay_user_settings` store keyed by `user_id` with NO
    period scoping, so the value is stable across calendar-month rollovers. The
    monthly BYTE-CAP quota and the concurrent-stream cap stay period-scoped on
    `relay_user_quotas` and are untouched. The admin endpoint
    (`PUT /api/v1/admin/users/{id}/throttle`) round-trips through these unchanged.

### Changed

- **The phpcs ruleset no longer suppresses warnings, and the gate now fails the
  build if anyone re-adds the suppression (S333).** `phpcs.xml.dist`'s
  `<arg value="np"/>` (phpcs `-n` + `-p`) was inert while CI passed an explicit
  `src/` path; S299 made it LIVE by invoking
  `phpcs --standard=<repoRoot>/phpcs.xml.dist`, hiding **6 warnings across 5
  files under `scripts/`** (measured: 0 errors / 6 warnings with
  `--warning-severity=1`; warnings are gate failures per S109). The flag is gone
  and the six are fixed — `add-headers.php`, `assert-coverage-report.php`,
  `assert-required-extensions.php` refactored to the estate's closure
  convention; `security-audit-check.php` waived by name with a written reason
  and expiry condition; two long lines wrapped. The gate fails the build if any
  `<arg value>` re-adds the `n` flag — asserted on parsed ruleset content, never
  phpcs's exit code (test-only `--ruleset=FILE` override) — pinned by
  `testTheRulesetHasNoWarningSuppressionFlag` and
  `testTheGateFailsWhenWarningSuppressionIsReAdded`. Measured after: 456 files,
  0 errors / 0 warnings, A/B with `--warning-severity=1` also 0 / 0.

## [0.5.0] - 2026-07-20

Remediation of the Phase 6 / Phase 10 settings work, which shipped a silent
production regression, a restart endpoint that could never succeed, and
fourteen settings keys that did nothing.

### Fixed

- **`HUB_JWT_ACCESS_TTL` / `HUB_JWT_REFRESH_TTL` were being ignored in production.**
  Phase 6 renamed `config/auth.php`'s `access_ttl` / `refresh_ttl` to
  `access_token_ttl` / `refresh_token_ttl` so an orphaned allow-list key would
  resolve. The only consumer,
  `AuthServicesProvider::register()`, still read the old names, and its
  `intOr()` helper falls back to a hardcoded literal when a key is missing — so
  both env vars silently reverted to 3600 / 604800 on the next deploy with no
  error anywhere. The config keys are restored; the *allow-list* key is what was
  wrong and is now `auth.access_ttl` / `auth.refresh_ttl`.
  Regression tests assert the CONSEQUENCE end-to-end through the real
  `config/auth.php`: a minted access/refresh token's `exp - iat` must equal the
  env-supplied TTL (`AuthServicesProviderTest`). A test asserting only that a
  config key exists would not have caught this.
- **`POST /api/v1/admin/restart` always returned HTTP 500 `pid_file_not_found`.**
  `config/server.php` declared the pid file at `/var/run/phlix/hub.pid` while
  `start.php` wrote `<install>/var/hub.pid`, and `scripts/install.sh` never set
  `HUB_PID_FILE` nor created `/var/run/phlix`. `config/server.php` is now the
  single source of truth: `start.php` assigns `Worker::$pidFile` (and
  `$statusFile`) *from* it, and the container hands the same value to
  `HubRestartController`. The default resolves inside the install's `var/`
  directory, which is a systemd `ReadWritePath`.
- **The restart endpoint signalled before flushing its response.** Per
  plan_settings.md §3.35 the JSON ack is now built and returned first, and the
  reload is deferred onto a *one-shot* `Workerman\Timer` (`repeat = false`) that
  fires after the response has been written. A `posix_kill($pid, 0)` liveness
  probe still runs inline, so a stale pid file yields a real error instead of an
  ack whose deferred signal silently fails.

### Changed

- **The restart signal is now SIGUSR2 (graceful), not SIGUSR1.** Workerman
  treats both as "reload", but only SIGUSR2 is graceful: `Worker.php:1390` sets
  `$gracefulStop = ($signal === SIGUSR2)` and `Worker.php:2010` arms a SIGKILL
  timer only when that flag is false. SIGUSR1 therefore hard-killed workers
  after `$stopTimeout`, cutting live relay tunnels and in-flight HLS proxying
  mid-stream. `HubRestartController`, `scripts/install.sh`'s `ExecReload`, and
  the docblocks now all send and document SIGUSR2.
- **`HubSettingsRepository::ALLOWED_KEYS` reduced from 14 keys to 3, each with a
  cited runtime consumer.** Every retained key is read *live* via
  `getEffective()` at use time, so an admin edit applies with no restart:
  - `server.enrollment_ttl` — `EnrollmentJwtService::createEnrollmentJwt()`
    resolves the effective value on every mint (claim, claim-poll and renew
    paths); previously the TTL was a hardcoded 7-day default parameter.
  - `auth.access_ttl`, `auth.refresh_ttl` — `JwtHandler::getAccessTtl()` /
    `getRefreshTtl()` resolve the effective value per token mint through a
    resolver installed by `AuthServicesProvider`, so both the `exp` claim and
    the `expires_in` field honour an override. Failure to reach the store
    degrades to the config default rather than failing the login.
  Removed: `server.relay_ping_interval`, `server.max_servers_per_user` and
  `logger.channels` (all resolved to `null` — no such config path existed);
  `server.heartbeat_interval`, `server.enrollment_renewal_threshold`,
  `logger.level` and `logger.audit_enabled` (config entries invented by Phase 6
  that no line of `src/` reads); and `server.public_domain`, `server.domain`,
  `server.tls_enabled` and `server.subdomain_auto_claim`, which are on the
  DO-NOT-EXPOSE list — the first two are baked into already-issued enrollment
  JWTs and the JWKS URL, and the latter two drive ACME/TLS provisioning.
  `server.max_servers_per_user` in particular advertised a `default: 10` cap
  that was enforced nowhere; it is removed rather than left as a user-visible
  lie. A new `HubSettingsRepository::DENIED_KEYS` list plus
  `HubSettingsAllowListTest` assert — against the *real* `config/` directory —
  that no allow-listed key resolves to `null`, that declared types match the
  resolved defaults, and that no DO-NOT-EXPOSE path can be re-added.
- **`PUT /api/v1/admin/settings` now returns the server's validation-error
  shape.** It accumulates `{success:false, error:'Validation failed',
  errors:{key: message}}` across *all* submitted keys instead of returning a
  single `invalid_key` / `invalid_type` code and bailing on the first failure.
  The shared `@phlix/ui` admin Settings page reads `e.body.errors` to paint
  inline per-field errors (`SettingsPage.vue:288-291`); on the hub that key was
  never present, so admins got a generic toast and no highlighted field. The
  success response also gained the server's `message` field. The GET `meta`
  block already matched the server field-for-field and is unchanged.

### Reverted config additions

`config/server.php` lost the `heartbeat_interval`,
`enrollment_renewal_threshold`, `subdomain_auto_claim`, `tls_enabled` and
`domain` entries, and `config/logger.php` lost its top-level `level` and
`audit_enabled` entries. All seven were added by Phase 6 purely so an
allow-list key would resolve; nothing read them. `config/logger.php`'s
per-handler `level` keys (the ones `StructuredLogger` actually reads) are
untouched.

### Known gaps (NOT fixed here)

- The hub Settings page still renders **zero fields** in production. The
  vendored `detain/phlix-shared` v0.23.0 ships `hub-settings.schema.json` with
  `"properties": {}`, and `SettingsPage.vue` derives its tabs and field list
  exclusively from the `meta` block. Three tests in `HubSettingsControllerTest`
  are RED for exactly this reason. The fix is to tag `phlix-shared` and
  re-vendor; both are tracked outside this repo.
- The allow-list is still a hardcoded const rather than being derived from the
  schema the way `phlix-server`'s `loadAllowedKeysFromSchema()` does, so
  allow-list ↔ schema drift is *detected* (`testEveryAllowedKeyHasRenderableSchemaMeta`)
  but not *prevented*.
- Neither the hub nor the server validates schema `minimum` / `maximum` /
  `enum` on PUT; those constraints remain client-side only.
- The twelve net-new hub toggles from plan_settings.md §10 Phase 6
  (`registration_open`, `maintenance_mode`, `auto_approve`,
  `federation.enabled`, `public_server_listing`, invite expiry, quotas, …) are
  still unimplemented, as is the §9 `PageHint` pass on MyServers / Federation /
  ManageShares.

## [0.4.0] - 2026-07-20

### Hub Restart Endpoint (Phase 10)
- **`HubRestartController`** added: `POST /api/v1/admin/restart` signals the hub master process via the pid_file (`config/server.php: pid_file`), mirroring the phlix-server restart surface so `@phlix/ui` admin Settings can trigger a hub restart when settings require it.
  **Correction (0.5.0):** as shipped this endpoint could never succeed — the configured pid_file path was not the path `start.php` wrote — and it sent the non-graceful SIGUSR1. Both are fixed in 0.5.0.
- **`HubRestartControllerTest`** added (5 test cases covering missing/empty/invalid pid_file, signal failure, signal success). These passed only because they injected a temp pid path, so they did not catch the misconfigured default.

## [Unreleased]

> **Disambiguation (docs hygiene, 2026-11-10).** This mid-history heading is a stale
> duplicate of the live `## [Unreleased]` at the top of the file — the Phase 6 / Web UI
> block below it is pre-0.5.0 snapshot content that was never re-headed, and the released
> chain below additionally skips a `[0.3.0]` heading. The content stands verbatim; see
> the CHANGELOG-hygiene errata entry under the live `[Unreleased]`.

### Hub Settings (Phase 6)

> **Correction (0.5.0).** The original entries here were inaccurate and have
> been rewritten to match the code. For the record, they claimed: (a) "12 new
> hub settings keys" — the allow-list actually went from 8 to 14 keys, of which
> 3 resolved to `null` and none had a runtime consumer; (b) that the GET `meta`
> block carries "schema, settings version, hub version" — it carries per-key
> `label`/`helpText`/`helpLinks`/`tier`/`group`/`enum`/`enumLabels`/
> `optionHelp`/`minimum`/`maximum`/`default`/`secret`/`restart`; and (c) that
> `hub-settings.schema.json` was populated with `server.name`,
> `server.description`, `server.logo_url`, `server.contact_email`,
> `server.base_url`, `server.cors_allowed_origins`, `auth.jwt_ttl`,
> `auth.mfa_enabled`, `logger.format` and `logger.output` — **none of those keys
> exist**, and that file lives in `phlix-shared`, not this repo.

- **`HubSettingsRepository::ALLOWED_KEYS`** grew from 8 to 14 dotted keys.
  Superseded by 0.5.0, which cut it to 3 keys that each have a cited runtime
  consumer.
- **`HubSettingsController`** now emits a per-key `meta` block in the GET
  response, projected from the vendored `hub-settings.schema.json`
  (`label`, `helpText`, `helpLinks`, `tier`, `group`, `enum`, `enumLabels`,
  `optionHelp`, `minimum`, `maximum`, `default`, `secret`, `restart`). This
  matches `phlix-server`'s `AdminSettingsController` field for field. The block
  is empty in production until a `phlix-shared` release ships a populated
  schema.

### Web UI
- **Legacy Smarty UI retired — the `/app` Vue SPA is the ONLY hub web UI; `smarty/smarty` removed.**
  Every legacy server-rendered (Smarty) route now issues a **302 redirect** to its `/app` equivalent
  (registered in `src/Application.php`): `/` → `/app/servers`; `/login` → `/app/login`; `/signup` →
  `/app/signup`; `/my-servers` → `/app/servers`; `/servers/{id}` → `/app/servers/{id}`; `/invite-links`
  → `/app/invite-links`; `/settings` → `/app/admin/settings`; `/audit-logs` → `/app/admin/audit-logs`;
  `/logs` → `/app/admin/logs`; `/federation` → `/app/federation`; `/federation/shares` →
  `/app/federation/shares`; `/requests` → `/app/requests`; `/admin/requests` → `/app/admin/requests`; and
  the public `GET /invite/{token}` → `/app/invite/{token}` acceptance page. Deleted: `PageRenderer`,
  `PageController`, `CsrfMiddleware`, every `public/templates/**/*.tpl`, and the legacy `public/assets/js/*.js`
  + `public/assets/css/app.css`. The `smarty/smarty` composer dependency was **removed entirely** — the hub
  has no newsletter (or any other) email, so nothing on the hub renders Smarty anymore. This supersedes the
  earlier "Smarty retirement pending owner verification" note.
- **WS-D — owner/user surfaces migrated to the `/app` Vue SPA.**
  The hub's owner/user surfaces — **My Servers**, **Server Detail**, **Federation**, **Federation Shares**,
  **Shares**, **Shared With Me**, **Invite Links**, and **Requests** (plus the admin request-approval queue) —
  are served by the shared `@phlix/ui` Vue SPA at `/app/*`, alongside the existing admin console at
  `/app/admin/*`. Route + nav registration lives in `web-ui/src/main.ts`.
- **WS-D — public invite acceptance route `/app/invite/:token` (fixes the previously-broken `/invite/{token}` 404).**
  The public `GET /invite/{token}` link now redirects to the SPA `AcceptInvitePage` (`meta.public`, so an
  unauthenticated invitee reaches it without the auth guard). Not logged in → Log In / Sign Up buttons that
  carry a safe `?redirect=/app/invite/<token>` hop back here; logged in → an **Accept Invite** button calling
  `POST /api/v1/me/invite-links/{token}/redeem`, then a **View Shared Libraries** link to `/app/shared-with-me`.
  This restores parity with the retired Smarty `accept-invite` flow, whose PHP redirect had no matching Vue route.
- **WS-D — safe post-auth redirect.** `LoginForm`/`SignupForm` now honour a validated internal `?redirect`
  query (via the shared `@phlix/ui` `safeRedirect` guard, which only accepts same-origin `/app/` paths), so
  logging in / signing up from the invite page returns the user to accept the invite. Vitest specs cover all
  of the above pages.

### Tests
- **HB-0.3 HEAD-over-relay anti-stall hardening** (`tests/Unit/Relay/RelayProxyManagerTest.php`,
  `tests/Unit/Http/Controllers/ServerProxyControllerTest.php`). Added coverage proving a HEAD probe
  over the relay completes PROMPTLY. A server `withFile()` HEAD emits a head frame (carrying
  Content-Length) followed by a zero-body END with no body frames; the buffered path now has explicit
  tests that it assembles and returns on END — carrying status + Content-Length + range support with
  an empty body — rather than stalling on a body frame that never arrives (which would surface as a
  504). Also added a HEAD-then-ranged-GET ordering test (HEAD returns headers/Content-Length, the
  ranged GET returns the requested bytes). The earlier HEAD test supplied a pre-assembled buffered
  reply and so did not exercise the head+END-only assembly; these do. No production logic changed.

### Docs
- **HB-0.3**: fixed docblock rot on `ServerProxyController::isStreamingPath()` — it now states that
  only **GET** streams and HEAD is deliberately routed through the buffered path (it previously said
  "GET/HEAD").
- **HB-0.1**: documented the reap-window/ping-interval coupling on
  `IdleReaper::DEFAULT_STALE_THRESHOLD_SECONDS` — the stale window (default 90s) MUST stay strictly
  greater than the server's relay ping interval (`PHLIX_RELAY_PING_INTERVAL`, default 30s) or a
  healthy-but-quiet tunnel is false-reaped. The server sends a HEARTBEAT every ping interval and
  echoes hub pings, and only inbound frames refresh `lastFrameAt`, so the margin keeps live tunnels
  alive.

### Added
- **Tunnel data-plane backpressure (HB-1.2)** (`src/Relay/Tunnel.php`, `src/Relay/ClientConnection.php`).
  When `send()` returns `false` because the socket send buffer is full, the tunnel now applies
  real backpressure: it pauses reads on the opposite connection (`pauseRecv()`) and resumes them
  when the `onBufferDrain` event fires. A 30-second timeout closes the tunnel if buffer drain
  never arrives. No data frames are silently dropped — the tunnel treats frame loss as a fatal
  protocol error rather than recoverable overload.
- **Invite links: `POST /api/v1/me/invite-links/{token}/redeem` — accept an invite link and create a library share**
  (`src/Http/Controllers/InviteLinkController.php`, `src/Application.php`). An authenticated user can
  redeem a valid, unexpired invite link token and receive a library share grant for the invited
  library and permission level. Double-redeem (exhausted or expired token) is rejected with 410.
  The endpoint is auth-gated via `AuthMiddleware` and delegates to the existing
  `InviteLinkHandler::redeemInviteLink()` handler.
- **Per-surface rate limiting on the hub's abuse-prone entry points (HB-4.6)**
  (`src/Common/RateLimit/RateLimitProfiles.php` (new),
  `src/Common/Container/Providers/CommonServicesProvider.php`, `config/server.php`,
  `src/Http/Controllers/ServerProxyController.php`, `src/Hub/HeartbeatHandler.php`,
  `src/Http/Controllers/HubJwksController.php`, `src/Relay/RelayWorker.php`,
  `src/Relay/ClientRelayWorker.php`, `src/Application.php`, `src/Auth/RateLimitException.php`).
  Each surface now gets its OWN in-memory `RateLimiter` instance (a single login-grade
  5/900 limiter was wrong for everything but login). A new `rate_limit` section in
  `config/server.php` sets each surface's `{max, window}` plus a shared key-count `cap`,
  all env-overridable via `PHLIX_HUB_RATELIMIT_*`. Per-worker defaults:
  - `login` — **5 / 900s**, keyed by identity (unchanged).
  - `proxy` — **600 / 60s**, keyed `proxy:{userId}` and hit only AFTER the 401 auth gate
    (generous so normal HLS/DASH segment bursts never trip; unauth floods take the cheap
    401 with no bucket write).
  - `heartbeat` — **30 / 60s**, keyed `heartbeat:{serverId}` after the enrollment JWT is
    validated (so an unproven id can't mint a bucket).
  - `jwks` — **120 / 60s**, keyed `jwks:{ip}`.
  - `relay_connect` — **10 / 60s**, keyed `{ip}` on the :8802 server relay-connect handshake.
  - `client_mount` — **30 / 60s**, keyed `{ip}` on the :8803 client-mount handshake (before auth).
  HTTP surfaces that trip return **429 Too Many Requests** with a `Retry-After` header and
  `{"error":"Too Many Requests","code":"rate_limited"}`; the two WebSocket handshakes
  (:8802/:8803) instead reject the connection with close code **1013** (Try Again Later),
  since a post-upgrade socket has no HTTP status/body. **Per-worker caveat:** the :8802 and
  :8803 relay workers are `count=1`, so per-worker == global there; `proxy`/`heartbeat`/`jwks`
  run across `HUB_WORKERS` HTTP workers, so their effective soft-global limit is roughly
  `max × HUB_WORKERS` (a strict global cap would need a shared store — documented future work).
- **Login rate limit is now shared & DB-backed (HB-4.6 "Option B")**
  (`src/Common/RateLimit/DbRateLimiter.php` (new),
  `src/Common/Container/Providers/CommonServicesProvider.php`,
  migration `040_login_rate_limit.sql` + `login_rate_limit` table). An on-box check found the
  `login` 5/900 bucket was enforced PER-WORKER in-memory like every other surface, so with
  `HUB_WORKERS=4` the real brute-force budget was ~`5 × HUB_WORKERS` / 900 (≈20/900, the first 429
  landing around attempt ~9 instead of ~5) — a genuine weakening on the one surface where it
  matters. A new `DbRateLimiter` (a shared, cross-worker `RateLimiterInterface` backed by the
  `login_rate_limit` table — one row per opaque bucket key, atomic
  `INSERT … ON DUPLICATE KEY UPDATE` increment, read-only `peek()` on the hot path, and a bounded
  TTL sweep) now backs **only** the `login` profile: its `RateLimitProfiles::LOGIN` binding is
  repointed to it, so ALL HTTP workers share one counter per key and the 5/900 login budget is
  genuinely global (actually 5/900). The other five surfaces
  (proxy/heartbeat/jwks/relay_connect/client_mount) intentionally stay on the worker-local
  in-memory `RateLimiter` — a documented, accepted soft-global tradeoff (`max × HUB_WORKERS`), not
  a bug. Requires migration `040_login_rate_limit`. No threshold changed (still 5/900, still
  env-overridable via `PHLIX_HUB_RATELIMIT_LOGIN_MAX` / `_LOGIN_WINDOW`).
- **Per-user relay bandwidth accounting + quotas + concurrent-stream cap (HB-3.4)**
  (`src/Hub/RelaySessionManager.php`, `src/Http/ConnectionResponseSink.php`,
  `src/Http/Controllers/ServerProxyController.php`,
  `src/Http/Controllers/UserQuotaController.php` (new),
  `src/Common/Container/Providers/HubServicesProvider.php`, `src/Application.php`,
  migration `038_relay_user_quotas_concurrency.sql`). The relay proxy now meters the REAL
  streamed bytes off the on-the-wire counter in `ConnectionResponseSink` (recorded in a
  `finally` on every stream exit — completion, browser-gone, or mid-stream error), and
  `checkUserQuota()` enforces BOTH the download (`quota_bytes_in`) and upload
  (`quota_bytes_out`) caps (the download cap was previously never checked). A new
  operator-configurable per-user concurrent-stream cap (`relay_user_quotas.max_concurrent_streams`,
  migration 038; `0` = unlimited) is enforced at proxy admission — over the cap returns
  **503** `stream.limit` and never occupies a slot; slots are released in the producer
  `finally` (leak-free). New HTTP endpoints expose the controls:
  - `GET /api/v1/me/bandwidth` — a user reads their own current-period usage + caps (auth only).
  - `GET /api/v1/admin/users/{id}/bandwidth` — admin reads any user's usage + caps.
  - `PUT /api/v1/admin/users/{id}/quota` — admin sets a user's download/upload byte caps +
    concurrent-stream cap (validated: non-negative ints, byte caps ≤ 1 PiB, streams ≤ 1000,
    `0` = unlimited; audited via `AuditLogger::logAdminAction('user.quota.set', …)`).
  These are hub-local admin/self endpoints (behind `AuthMiddleware` / `AdminMiddleware`), NOT
  on the relay-proxy allowlist. **Caveat:** the concurrent-stream counter is in-memory
  per-HTTP-worker, so the cap is enforced per worker (soft-global ≈ `max × HUB_WORKERS`); a
  strict global cap needs a shared store (future work).
- **Relay observability metrics (HB-4.1)**
  (`src/Stats/Metrics/MetricsCollector.php`, `src/Stats/Metrics/MetricsRegistry.php`,
  `src/Stats/Metrics/MetricsFlushService.php`, `src/Relay/RelayProxyManager.php`,
  `src/Common/Container/Providers/HubServicesProvider.php`). The shared per-worker
  `MetricsCollector` is now injected into `RelayProxyManager` (it was previously never
  wired, so all relay metrics were inert). `MetricsFlushService` drains and UPSERTs them
  into the migration-036 `metrics_rollup` columns: `relay_pending_requests` (gauge),
  `relay_reply_drops`, `relay_error_503`/`relay_error_504` (counters — the `no_tunnel`
  fast-fail now also counts a 503), `relay_decode_buffer_bytes` (gauge), and the
  `relay_latency_h_le_10..h_gt_5000` histogram. Latency records a first-byte (TTFB)
  observation on the first response frame and a total (send→END) observation at completion,
  for BOTH buffered and streaming responses.
- **`relay_cancels` metric — count of HTTP_CANCEL frames the hub emits to a server (HB-4.9)**
  (`src/Stats/Metrics/MetricsRegistry.php`, `src/Stats/Metrics/MetricsCollector.php`,
  `src/Relay/RelayProxyManager.php`, `src/Stats/Metrics/MetricsFlushService.php`,
  migration `039_relay_cancel_metric.sql`). When a client abandons an in-flight proxied
  request the hub sends the server an `HTTP_CANCEL` (0x12) frame to stop in-flight work;
  each such cancel is now counted at the real `cancelRequest()` site and persisted to a new
  `metrics_rollup.relay_cancels` column (migration 039). The `HTTP_CANCEL = 0x12` wire
  contract is documented in `phlix-shared`'s `RelayFrameType` (hub→server only, advisory,
  no response); the server-side stop-work half is tracked as SV-4.2 in `phlix-server`.

### Changed
- **WS-D: D-HUB SPA migration — phase 2 (WS-D)** (`src/Application.php`). Six Smarty-rendered
  routes (`/requests`, `/admin/requests`, `/invite-links`, `/servers/{id}`, `/federation/shares`,
  `/invite/{token}`) now redirect to the Vue SPA (`/app/…`) instead of rendering their
  Smarty templates. Only `/shared-with-me` was migrated in phase 1. The original Smarty pages
  remain on disk as a deprecated fallback; they will be removed in a future release.
- **Migration ledger: detect & safely re-apply an edited already-applied migration (checksum divergence, HB-4.11)**
  (`src/Common/Database/MigrationRunner.php`, migration `041_migrations_checksum.sql`). The
  `MigrationRunner` ledger was **name-only**: once a `migrations/*.sql` file was recorded as applied,
  the runner skipped it forever on filename alone — so hand-editing an already-applied migration file
  (a "rewrite-class" migration) was silently invisible and never re-ran. The runner now also tracks a
  **comment-normalized md5 checksum** of each file's SQL. A new `checksum CHAR(32) NULL` column is added
  to the existing `migrations` tracking table (migration `041_migrations_checksum.sql`, a plain
  MySQL-8-safe `ALTER TABLE … ADD COLUMN` — no MariaDB-only `IF NOT EXISTS`). Per-file behaviour on
  `php bin/phlix migrate` / `scripts/run-migrations.php`:
  - **recorded + checksum matches** → skipped without executing (unchanged behaviour);
  - **recorded + checksum diverged** (the file's SQL was edited since it was applied) → logs a
    **WARNING** via `error_log()` (visible in the deploy output / CLI stderr), **re-applies** the file,
    and **refreshes** the stored checksum;
  - **un-recorded** → applied and recorded with its checksum.
  The checksum strips full-line `--`/`#` comments and per-line trailing whitespace before hashing, so
  header/doc-only edits do **not** spuriously trigger a replay — only a real SQL-token change diverges.
  **Backfill safety:** the ~40 pre-existing migration rows land with `checksum IS NULL` the moment the
  column is added. A NULL recorded checksum means "recorded, no baseline yet" — it is **backfilled** from
  the current on-disk file's checksum **without re-executing** the migration, and is **never** treated as
  diverged, so day-one there is **no mass re-apply** of the existing ledger. Only a subsequent edit against
  that now-populated baseline triggers a real divergence re-apply. Ported from phlix-server's SV-4.9 twin,
  adapted to hub conventions: named `:param` (colon-free) bind keys per the `bindMore()` rule, and
  column-absent (pre-041) reads/writes degrade gracefully to name-only.
- **Relay proxy: dropped base64 encoding from the internal channel-broker body path (HB-1.1)**
  (`src/Relay/RelayProxyManager.php`, `src/Relay/RelayProxyBridge.php`,
  `src/Http/Controllers/ServerProxyController.php`). The relay's internal hub-to-hub
  channel broker now passes raw binary body fragments directly instead of base64-encoding
  them. This removes the 33% byte inflation and two CPU encoding/decoding passes per
  fragment on every relayed response, reducing loopback bandwidth and CPU overhead on
   the hub worker.
- **Relay proxy: `onReply()` now uses non-blocking delivery, preventing Head-Of-Line
  blocking on slow consumers (HB-1.3)**
  (`src/Relay/RelayProxyBridge.php`).
  `onReply()` is the **single shared subscriber** for every in-flight request on this
  HTTP worker, so its push must never block. The delivery strategy is now two-phase:
  first it attempts a non-blocking push (timeout 0) directly into the consumer's
  channel; if the channel is temporarily full (consumer draining slowly) and a
  coroutine context is available, it spawns a dedicated fiber to perform the bounded
  push — the stuck consumer blocks only its own fiber, not the shared subscriber. When
  no coroutine context exists (e.g. a `pcntl` signal handler), the reply is dropped
  immediately to avoid blocking. Previously a single slow consumer could add up to
  45 seconds of latency to every unrelated concurrent request on the same worker.
- **Hot-path queries: lean `getOwnerAndStatus()` replaces heavier `getServerInfo()` + `findById()` on relay and auth paths (HB-1.4)**
  (`src/Hub/ServerInfoHandler.php`, `src/Http/Middleware/AuthMiddleware.php`,
  `src/Auth/UserRepository.php`, `src/Relay/ClientRelayWorker.php`,
  `src/Http/Controllers/ServerProxyController.php`). The relay and auth hot paths
  no longer load a full `ServerInfo` with all columns or a full `User` record when
  only ownership and online status are needed:
  - `ServerInfoHandler::getOwnerAndStatus(serverId)` queries only `id`, `user_id`,
    and `status` plus an `EXISTS(SELECT 1 FROM relay_sessions …)` check — no
    `COUNT(*)` subquery, no joining the `user` table.
  - `AuthMiddleware` replaced its `UserRepository::findById()` call with a new
    `userExists(userId)` that only checks `SELECT 1 FROM users WHERE id = ?` with
    a 5-second TTL cache — the user record itself is never needed on these paths.
  - `getServerInfo()` is retained for the dashboard and server-detail views where
    the full object is genuinely required.
  This reduces per-request DB payload on every heartbeat, client-mount, and
  proxied request where ownership is checked.
- **web-ui: bumped `@phlix/ui` pin from `v0.73.1` to `v0.74.0`** (F2) and rebuilt the
  committed `public/assets/app/**` bundle. Brings the stream-quality/ABR player UI
  (Track E: hls.js level API, `QualityMenu`, Auto/pinned-rung selection, visual + a11y
  baselines) to the hub's inline browse-via-relay SPA. No hub-side code change; content
  hashes in the rebuilt bundle churn on every rebuild (Vite/Rollup non-determinism,
  not a regression) — verified via smoke-import against the installed `@phlix/ui`
  package instead of raw diffing (`createPhlixApp`/`Player`/`QualityMenu` resolve to
  real exports, `package.json` `main`/`module`/`types` targets all exist).
- **Relay proxy: large HLS/DASH/direct-play response bodies now stream through the hub
  instead of being fully buffered first (D3, streaming half — closes out Track D
  alongside D1/D2)** (`src/Http/Controllers/ServerProxyController.php`,
  `src/Http/Response.php`, `src/Application.php`, `src/Relay/RelayProxyBridge.php`,
  `src/Relay/RelayProxyManager.php`; **new** `src/Relay/RelayResponseSink.php`,
  `src/Http/ConnectionResponseSink.php`). Previously the browse-proxy buffered every
  response body at **two** hops: the relay worker reassembled every `HTTP_RESPONSE`
  BODY frame into one blob before publishing it on `END`, and the HTTP worker then
  base64-decoded that whole blob before forwarding it to the browser. For a multi-MB
  HLS/DASH segment (× concurrent viewers, all funnelled through the single relay
  worker) that was a real resident-memory spike, and it defeated S3's origin-side
  streaming work (`phlix-server` #431, `TranscodeFileServer::serveJobFile()` via
  Workerman `withFile()`). The proxy now reuses the **existing** chunked
  `RelayHttpResponseCodec` HEAD/BODY/END frame protocol end-to-end so nothing buffers a
  whole body anywhere:
  - `ServerProxyController` classifies GET/HEAD under `/hls`, `/dash`, `/media` (a
    **path-based** heuristic — the hub can't know a body's size before the first frame
    arrives, and these are exactly the byte-serving route families) as streaming;
    JSON browse, `/api/v1/transcode/{jobId}/status` polling, and the transcode-start
    `POST` are unaffected and stay on the original buffered
    `bridge->request()`/`buildResponse()` path, byte-for-byte unchanged.
  - A streaming request returns a deferred producer
    (`Response::stream()`/`$streamProducer`) instead of a built body; `Application`'s
    message dispatch invokes it with the live browser `TcpConnection` — connection
    ownership stays in the worker layer, the controller never touches the socket.
  - `RelayProxyManager` publishes each `HTTP_RESPONSE` frame individually
    (`{phase:'head'}` once, `{phase:'body'}` per fragment with **no accumulation**,
    `{phase:'end'}`) instead of reassembling a whole body; `RelayProxyBridge::stream()`
    consumes the phased channel and drives the new **`RelayResponseSink`** contract
    (`head()`/`write()`/`end()`/`abort()`) — a transport-agnostic sink interface so the
    relay/bridge layer knows nothing about HTTP wire framing.
  - **`ConnectionResponseSink`** (the concrete sink) writes each fragment straight to
    the socket: fixed-length framing that preserves the origin's real
    `Content-Length`/`Content-Range`/`206` verbatim when the server sent a
    `Content-Length` (every HLS/DASH segment and every direct-play `withFile()`
    response does, post-S3) — so `<video>` Range seeking keeps working straight
    through the hub — or chunked transfer-encoding when the length is unknown.
    Hop-by-hop headers (`connection`/`keep-alive`/`transfer-encoding`) are dropped;
    header names/values are CRLF-checked against header-injection.
  - **Back-pressure is end-to-end, not unbounded:** the sink installs
    `onBufferFull`/`onBufferDrain` on the browser connection (the producing coroutine
    parks on a resume channel until the socket send buffer drains), and the
    relay→HTTP transport channel is capacity-bounded (32 fragments, ≈2 MB), so a
    stalled consumer stops draining the channel and blocks the upstream push.
  - **Timeout semantics changed from total-transfer to time-to-first-byte-then-
    inactivity.** The prior 60s timeout (`RelayProxyProtocol::STREAMING_TIMEOUT_SECONDS`,
    shipped in the D3 timeout-align half, hub v0.2.0) was a total-transfer cap —
    correct only because the old model delivered a reply once, on `END`. A true stream
    now awaits only the head frame under that same per-path timeout
    (`replyTimeoutForPath()` — 60s for `/hls`/`/dash`, 30s for `/media`), then re-arms an
    **inactivity** timer (`RelayProxyManager::touchStreamTimer()`, throttled to ≤1/s) on
    every subsequent frame — so a steadily-flowing body streams past the old fixed
    ceiling and only a genuine mid-transfer stall trips it, bounded by an absolute
    900s (`MAX_STREAM_DURATION_SECONDS`) safety ceiling. This also fixes a **latent**
    bug folded in from the same change: `/media/{id}/stream` (large, un-ranged
    direct-play through the hub) previously truncated at a 30-second **total**-transfer
    timeout; it is now first-byte + inactivity, and direct-play's first byte is
    effectively instant (server `withFile()`), so the truncation is gone.
  - **`RelayResponseSink::abort()` — a real wire-corruption bug this contract exists to
    prevent.** Caught during review (round 2): without it, a mid-stream exception
    occurring *after* the response head was already written to the browser connection
    could fall through to the ordinary error path and write a **second**, fully
    buffered error response onto the same connection — corrupting HTTP framing for
    that request. Every sink implementation now exposes `abort()` (force-close the
    connection, detach back-pressure hooks, MUST NOT throw even if the underlying
    close throws) and callers track `$headSent` to route a post-head failure through
    `abort()` instead of a second buffered write; `Application::onMessage` also carries
    a defense-in-depth backstop for this case. `RelayProxyManager::onTimeout()`/
    `failServer()` end an already-started stream (publish `{phase:'end'}`) rather than
    substituting a fresh 504/503 body once the head is on the wire, for the same
    reason.
  - Reviewed across four independent rounds — round 1 found 1 MAJOR (a channel
    resource leak) + 2 MINOR + 2 INFO findings (all fixed); round 2 (the deeper
    re-review) found the `abort()` wire-corruption bug above plus a test-fidelity gap
    and an INFO follow-up marker (all fixed); rounds 3–4 found one documentation-only
    MINOR finding, then **`NO FINDINGS`**. TestEngineer's fresh coverage pass closed 4
    genuine gaps in the new code (`ConnectionResponseSink::abort()` was previously
    exercised only through a fake sink; the `touchStreamTimer()` re-arm branch and the
    `onTimeout()` started-stream branch were previously untested) — final per-file
    coverage: `ConnectionResponseSink.php` 98.9%, `RelayProxyBridge.php` 94.4%,
    `RelayProxyManager.php` 79.7% (raised, not regressed — a large pre-existing
    untested block predates this change), `ServerProxyController.php` 97.4%.
  - **This closes out Track D's D1–D3s scope** (streaming GET/HEAD allowlisting,
    transcode-start POST, and now true streaming pass-through with the timeout fix).
    A separate D4-style version bump (`src/Version.php` + this CHANGELOG's version
    heading) follows once this lands on `master`.
  - **Known caveat: `psalm` is un-runnable on the development box used for every
    review/test round** — it requires PHP ≥8.3.16 and the box runs PHP 8.3.6. All
    other local gates (`phpstan` L9 no-baseline, `phpcs` PSR-12, full `phpunit`,
    `composer validate --strict`) are green. This is a PHP-version gate, not a code
    finding — `psalm` must be confirmed clean on CI / the live box (PHP 8.5.4) before
    this change is considered fully verified.
  - See the "Hub relay: streaming pass-through (D1–D3s)" section of
    [`phlix-docs` — Stream Quality / ABR](https://detain.github.io/phlix-docs/developers/stream-quality-abr)
    for the full architecture write-up.
- **Per-channel round-robin fairness on the tunnel data plane (HB-3.3)**
  (`src/Relay/Tunnel.php`). The flat body FIFO was replaced with per-channel body queues
  keyed by `RelayFrame::channelId()`; `flushBodyQueue` now drains round-robin (one frame per
  channel per pass) so a bulk transfer can no longer starve a concurrent browse request.
  Strict intra-channel FIFO is preserved (HEAD/BODY/END of one request never reorder).
- **`client_relay_tokens` retention sweep now prunes expired-never-revoked rows (HB-4.2)**
  (`src/Hub/ClientRelayTokenService.php`, `src/Relay/IdleReaper.php`). The prune predicate
  was `expires_at < NOW()-1d AND revoked_at IS NOT NULL`, so short-TTL tokens that expired
  but were never explicitly revoked (the common case) were never deleted and the table grew.
  Changed to OR semantics — a row is pruned once it is expired-past-the-grace-window **or**
  revoked.
- **Metrics DB retention prune gated to a single worker (HB-4.5)**
  (`src/Stats/Metrics/MetricsFlushService.php`). `flush()` took a `bool $shouldPrune` flag;
  only the `count=1` relay worker passes `true`, so the retention DELETEs run once per tick
  instead of from every HTTP/relay/client-relay worker (~4× churn). Per-worker in-RAM
  connection eviction stays unconditional (each worker owns a distinct registry).
- **Stream-timer sweep now measures inactivity, not time-since-start (HB-4.8)**
  (`src/Relay/RelayProxyManager.php`). The sweep keyed inactivity off the fixed `sent_at`,
  which terminated ACTIVE streams once they ran past the per-path timeout (~30s direct-play,
  ~60s HLS/DASH). Added a `lastActivityAt` refreshed on every HEAD/BODY/END frame; the sweep
  now tests `now - lastActivityAt >= timeout` and keeps the absolute 900s
  (`MAX_STREAM_DURATION_SECONDS`) ceiling as a runaway backstop.
- **Ed25519 previous-key purge wired into the maintenance reap (HB-4.7)**
  (`src/Hub/Ed25519KeyManager.php`, `src/Relay/IdleReaper.php`). The zero-caller
  `purgeExpiredPreviousKey()` is now invoked from the maintenance-worker reap so a rotated,
  expired previous signing key is cleaned up in the background.

## [0.2.0] — 2026-07-07

### Fixed
- **Relay proxy: HLS/DASH playback reads through the hub no longer 504 a slow-but-successful
  first on-demand segment** (`src/Http/Controllers/ServerProxyController.php`,
  `src/Relay/RelayProxyProtocol.php`, `src/Relay/RelayProxyBridge.php`,
  `src/Relay/RelayProxyManager.php`). GET/HEAD requests under the `/hls` and `/dash`
  prefixes — the multi-variant master and per-variant playlists *and* their segments,
  matched by path prefix rather than filename — now await a wider, path-scoped reply
  timeout, the new `RelayProxyProtocol::STREAMING_TIMEOUT_SECONDS` (60s), instead of the
  flat `DEFAULT_TIMEOUT_SECONDS` (30s) every proxied read previously shared. 60s clears the
  paired server's own on-demand segment-encode first-byte ceiling — the new
  `RelayProxyProtocol::SEGMENT_ENCODE_CEILING_SECONDS`, mirroring phlix-server
  `TranscodeManager::SEGMENT_MAX_WAIT_MS` (30_000ms) — plus margin for moving the segment
  body across the tunnel, while staying under the hls.js client's own `maxLoadTimeMs`
  (120_000ms) fragment abandon-and-retry threshold: a cold HEVC transcode's
  slow-but-successful first segment, fetched through a paired hub, is no longer
  prematurely cut off with a 504 while the server is still successfully producing it. The
  new `ServerProxyController::replyTimeoutForPath()` classifies the timeout by an
  exact-or-`/`-subpath match — the same rule `BROWSE_SCOPE_ALLOWLIST` uses, so a sibling
  like `/hlsX` is never mis-classified — and the chosen value is threaded all the way
  through: `RelayProxyBridge::request()` now forwards it as a `timeout` field on the
  published request envelope, and the relay worker's own completion `Timer`
  (`RelayProxyManager::asTimeout()`) uses that same value. Previously only the HTTP
  worker's own channel wait respected a per-request timeout; the relay worker that
  actually owns the tunnel still timed every request out at its injected default, undoing
  any widening on the controller side. An absent or non-positive `timeout` field falls
  back to the worker's configured default, so older callers are unaffected. Every other
  proxied path — JSON browse, `/media/{id}/stream` direct-play,
  `/api/v1/transcode/{jobId}/status` polling, and the transcode-start POST — is untouched
  and keeps the 30s default. **Buffer-free streaming of large segment/manifest bodies
  through the hub (so the relay stops fully buffering a response before forwarding it) is
  a separate, still-pending step** — this change only widens how long the hub is willing
  to wait for that still-fully-buffered response to complete.

### Added
- **Relay proxy: a signed-in owner can now START an on-demand transcode on a paired server
  through the hub relay, not just poll one already running**
  (`src/Http/Controllers/ServerProxyController.php`). `POST /api/v1/media/{id}/transcode` is
  the proxy's first (and only) permitted write — matched by a new, fully-anchored pattern
  layer, `BROWSE_SCOPE_PATTERNS['POST'] = '#^/api/v1/media/[^/]+/transcode$#'`, checked
  *after* the existing GET/HEAD prefix allowlist. It is a separate mechanism from
  `BROWSE_SCOPE_ALLOWLIST` because the media id sits in the *middle* of the path, which a
  prefix match can't express. The request's query string (so `?profile=` reaches the
  server's quality selector) and headers such as `X-Phlix-Device-Type` forward unchanged, as
  for any other proxied request. Every other mutating route — the item's
  `favorite`/`rating`/`like`/`watched`/`unwatched`/`poster`/`match/apply` siblings, and the
  admin `POST /api/v1/admin/media/merge` — still fails closed with 403 `proxy.scope_denied`;
  the existing ownership (404 `server.not_found` → 403 `server.not_owned`), relay-online (503
  `server.relay_unavailable`/`server.offline`), and path-traversal (`hasTraversalSegment()`)
  gates all run unchanged before the widened scope check. Buffer-free streaming of large
  proxied responses (segments/manifests) is still a separate, later step.

### Added
- **Relay proxy: browse-scope allowlist now passes through read-only streaming playback of a
  paired server's media, not just JSON browse** (`src/Http/Controllers/ServerProxyController.php`).
  `BROWSE_SCOPE_ALLOWLIST` gains four GET/HEAD path prefixes alongside the existing JSON-browse set:
  `/hls` (the multi-variant master playlist, per-variant `media_v{V}.m3u8` playlists, and `seg-*.ts`
  segments), `/dash` (the MPD manifest and its segments), `/media` (the direct-play byte stream —
  the only route registered under bare `/media/` at all; the admin merge endpoint lives at a
  different prefix, `POST /api/v1/admin/media/merge`, and stays unreachable either way), and
  `/api/v1/transcode` (job-status polling at `/api/v1/transcode/{jobId}/status`). A signed-in owner
  can now play a paired server's media through the hub relay, not just browse its catalog. The
  existing ownership (404 `server.not_found` → 403 `server.not_owned`), relay-online (503
  `server.relay_unavailable`/`server.offline`), and path-traversal (`hasTraversalSegment()`) gates
  all run unchanged before the widened allowlist is consulted, and — **at the time this landed** —
  every mutating method, including transcode-start, still failed closed with 403
  `proxy.scope_denied`. **Update (D2, see the newer Added entry above):** transcode-**start**
  (`POST /api/v1/media/{id}/transcode` only) is now the proxy's one narrowly-scoped exception and
  is forwarded; every other mutating method/path is unaffected and still fails closed.
  Buffer-free streaming of large response bodies through the hub is still a separate follow-on step.

### Fixed
- **Heartbeat/claim/auth 500s: the maintenance reapers now run inside a worker's event loop (cid≥0), not the master's signal scheduler**
  (`src/Common/Container/Providers/HubServicesProvider.php`, `src/Relay/RelayWorker.php`). Root-cause
  fix for the production incident (`PDOException: There is already an active transaction` +
  `SQLSTATE[HY000] 2014 … unbuffered queries active`, ~90×/day since 2026-06-22) that the dedicated
  `'txn'` connection only mitigated for the transactional handlers. The idle-tunnel reaper, server
  offline/heartbeat-retention reaper, tunnel heartbeat, and federation-session reaper were armed in
  `HubServicesProvider::boot()`, which runs in the **master** before `Worker::runAll()`. There
  `Workerman\Timer::add` has no event loop yet and falls back to the pcntl signal (`SIGALRM`)
  scheduler, so each callback fired with **no Swoole coroutine context** (`cid<0`). At `cid<0`
  `PhlixMySQLConnection::query()` takes its direct passthrough and **bypasses the per-connection
  coroutine mutex**, so a reaper query barged onto the shared socket mid-flight while a request
  coroutine held a transaction → error 2014 → corrupted transaction → the next `beginTrans()`
  throwing "already active transaction". The four timers now arm via
  `HubServicesProvider::startMaintenanceTimers()`, called once from `RelayWorker::onWorkerStart()`
  — inside the running worker's event loop (`cid≥0`, so every reaper query is mutex-serialised) and
  in the single `count=1` relay worker that already owns the `TunnelManager` they scan (so each
  reaper runs exactly once hub-wide, no longer once per HTTP worker). `boot()` retains only the true
  master-pre-fork concerns (creating the `FederationWorker`, the leaf→master federation WS connect).
  Each timer is guarded independently so one unavailable service never blocks the others.
- **Relay: a re-handshake on an active tunnel no longer spams uncaught `InvalidFrameTypeException`s**
  (`src/Relay/Tunnel.php`). When a server re-sends its JSON `HELLO`/`HELLO_ACK` on an
  already-ACTIVE tunnel (a reconnect race, or a framing desync), the binary `FrameDecoder`
  reads the 5th byte of `{"type"` — `'p'` — as frame type `0x70` and threw
  `InvalidFrameTypeException`. That propagated **uncaught** out of the Workerman message
  callback (a full stack trace per bad frame) and left the tunnel wedged in a desynced state,
  re-throwing on every subsequent frame. `onServerMessage()` now catches it, logs one
  warning, and closes the tunnel cleanly so the server reconnects and re-handshakes from a
  known-good state.
- **Relay logs: no more false "A possible infinite logging loop was detected and aborted"**
  (`src/Common/Logger/StructuredLogger.php`). Monolog's loop guard keys recursion depth on the
  current PHP `Fiber`, but Swoole coroutines are not Fibers — so under `SWOOLE_HOOK_ALL` a
  handler's file write yields the coroutine mid-`addRecord`, a concurrent coroutine re-enters
  the shared singleton logger, and the shared depth counter trips the guard into a false
  positive that **drops the record**. No handler or processor emits its own log (so there is no
  real cycle), so the guard is now disabled via `Logger::useLoggingLoopDetection(false)`.
- **Metrics: hub no longer fatals at boot with "MetricsRepositoryInterface … not instantiable"**
  (`src/Common/Container/Providers/MetricsServicesProvider.php`). The S4 metrics provider registered
  the concrete `MetricsRepository` but never bound the read-side `MetricsRepositoryInterface`, while
  the admin `MetricsController` type-hints the interface and `Application::registerMetricsRoutes()`
  resolves the controller **eagerly at boot** — so PHP-DI tried to instantiate the interface and
  killed the process (`status=255/EXCEPTION`). The provider now aliases
  `MetricsRepositoryInterface::class => get(MetricsRepository::class)` (reusing the shared singleton).
  Also conforms `migrations/033_metrics_schema.sql` to the migration-file conventions (lowercase
  `-- migration:` header; registered in `MigrationFileTest`; the telemetry rollup tables use natural
  composite keys, so the `id CHAR(36)` rule now applies only to tables that declare an `id` column).

### Security
- **systemd unit hardened to phlix-server parity (and then some)** (`scripts/install.sh`,
  `start.php`). The hub unit previously ran with almost no sandboxing. It now applies the
  same protections as the media server — `ProtectSystem=strict`, `ProtectHome=true`,
  `NoNewPrivileges`, `PrivateTmp`, `RestrictNamespaces`, `LockPersonality`, `RemoveIPC`,
  a restrictive `ReadWritePaths` (`.logs/`, `var/`, `config/` only), plus `ExecReload`/
  `ExecStop`, start-rate limiting, and journal logging — and goes further with
  `ProtectKernelTunables/Modules`, `ProtectControlGroups`, `ProtectHostname`,
  `ProtectClock`, `RestrictSUIDSGID`, and `RestrictRealtime`. Unlike the server, the
  **install root stays read-only**: `start.php` now pins Workerman's pid/status files into
  `var/` (their defaults land in the read-only root, and `saveMasterPid()` throws if it
  can't write). Deliberately omits `MemoryDenyWriteExecute`/`PrivateDevices`/
  `SystemCallFilter` (would break PHP JIT/opcache or Swoole's io_uring). Verified in a
  `systemd-run` sandbox on the target host: writes to the three ReadWritePaths succeed, a
  write to the install root is denied, and Swoole's HOME-based lock dir is writable.

### Fixed
- **systemd: set `HOME` to a writable path so Swoole's RemoteObject lock can't fail**
  (`scripts/install.sh`). The hub service user is created with
  `useradd --system --no-create-home`, so its `$HOME` is `/` (unwritable). When a
  coroutine runs a hooked stream op (e.g. an outbound HTTPS fetch), Swoole's
  `RemoteObject` bridge writes a lock to `$HOME/.swoole/remote-object-server.lock` and
  throws `failed to open lock file[…]` → the request 500s. The unit now sets
  `Environment="HOME=${INSTALL_PATH}/var"` (a service-user-owned dir, created up front),
  so the lock lands somewhere writable. Mirrors the phlix-server fix.
- **Relay proxy: clearer "relay tunnel unavailable" error when Browse is used on an
  online-but-untunnelled server** (`src/Http/Controllers/ServerProxyController.php`).
  A server's `status` (set to `online` by heartbeats in `HeartbeatHandler`) and its
  `relayActive` flag (derived from an open `relay_sessions` row, created only when the
  reverse tunnel connects+authenticates on `:8802`) are set by **independent** paths and
  can legitimately disagree: a server can heartbeat fine yet have no relay tunnel. The
  hub "My Servers" SPA previously gated Browse on `status` alone, so it enabled Browse on
  such a server and the proxy then returned a bare `503 server.offline` ("No active relay
  tunnel"). The proxy now distinguishes the two cases: when `status='online'` but the
  tunnel is absent it returns `503 server.relay_unavailable` with an actionable message
  ("This server is online but its secure relay tunnel isn't connected…"); when the server
  is genuinely down it keeps `503 server.offline` ("Server is offline."). The security
  invariant is unchanged — the proxy still refuses to forward when there is no open relay
  tunnel (the tunnel is the trust boundary). No relay-session lifecycle bug was found:
  `relayActive` faithfully reflects tunnel presence; the fix is the clearer contract plus
  SPA gating on `relayActive` (handled in `web-ui`). The `GET /api/v1/me/servers` list
  payload already exposes both `status` and `relayActive` (`ServerInfoDto::toPayload()`),
  so the SPA can gate the Browse button on `relayActive`.

### Added
- **Metrics: the client-facing relay worker (`:8803`) now produces live-connection
  telemetry** (`src/Relay/ClientRelayWorker.php`). Completes the S4 producer wiring
  begun for HTTP requests + relay **server** tunnels (`RelayWorker`, `:8802`).
  `ClientRelayWorker` gained an `onWorkerStart` that resolves this worker's
  `MetricsCollector` + `MetricsFlushService` and arms the flush timer plus a
  live-connection **touch** timer. Each authenticated client mount now opens a
  `metrics_connections` row (`kind='stream'`, attributed to the owning user,
  correlated by `server_id`), its cumulative `bytesRead`/`bytesWritten` are pushed
  into the registry between flushes, and a **final touch** is left on close (NOT an
  immediate delete) so the next flush persists real totals before the TTL prunes the
  idle row. Live connections are tracked in a per-worker map keyed by a stable
  per-connection UUID because `spl_object_id()` is reused after a connection is
  destroyed and is unsafe as the registry key. To attribute the row,
  `ClientRelayWorker::validateClientAuth()` now returns the resolved owner `user_id`
  (or `null` on failure) instead of a bare `bool`. The hub relay is the **fallback**
  playback path (primary is direct signed URLs), so these connections are relatively
  rare; the wiring is guarded end-to-end, so with metrics disabled the connection
  hooks are pure no-ops.
- **`web-ui`: bumped `@phlix/ui` `v0.56.0` → `v0.57.0` and rebuilt the committed SPA
  bundle (`public/assets/app/`) (Wave 1 bump).** Keeps the hub's shared SPA in lockstep
  with the media server. Picks up the per-user favorites wiring (`MediaCard` favorite
  button, Browse "Favorites" row, Browse/Detail persistence + hydrate), the multi-level
  **Love** control (`LoveButton.vue` 4-state component on cards + detail), and the player
  favorite/Love controls. `package.json`/`package-lock.json` pin the new `v0.57.0` git
  tag; the Vite bundle was regenerated. No hub PHP changed.

  **Known limitation — favorite/Love writes degrade through the relay proxy** (tracked
  as [#122](https://github.com/detain/phlix-hub/issues/122)): the hub's media relay proxy
  allowlists **`GET`/`HEAD` only**, so when a server is browsed *through the hub*, the
  favorites/Love **writes** do not persist — `POST .../favorite` returns
  `403 proxy.scope_denied` and `PUT .../like` + `DELETE .../favorite` are not routed.
  These controls work normally over a **direct** session to the server. A future fix is a
  separate POST-capable command path reusing the per-user relay token (not a browse-scope
  allowlist widening). A later, unrelated step (D2) added exactly one narrow exception to
  the browse-scope gate — a transcode-start `POST` — which does not touch favorites/Love/rating.

### Known issues
- **Relay proxy is `GET`/`HEAD`-only for media-state writes — favorite/Love writes do not
  persist over the hub relay** ([#122](https://github.com/detain/phlix-hub/issues/122)). See
  the v0.57.0 bump note above. Direct sessions are unaffected. (Since D2, the proxy's only
  non-GET/HEAD route is that single, unrelated transcode-start `POST` — see the newer Added
  entry above.)

- **`web-ui`: bumped `@phlix/ui` `v0.55.0` → `v0.56.0` and rebuilt the committed SPA
  bundle (`public/assets/app/`) (Wave 0 bump).** Keeps the hub's shared SPA in lockstep
  with the media server. Picks up the shared admin **Duplicates** page and the
  **Metadata** settings tab's per-media-type source-priority editor (server-only admin
  surfaces — they have no effect on the hub itself, which has no library/scan subsystem,
  but the bump keeps both consumers on one `@phlix/ui` version). `package.json`/
  `package-lock.json` pin the new git tag; the Vite bundle was regenerated. No hub PHP
  changed.
- **HTTP-over-relay proxy: `GET|POST /api/v1/servers/{id}/proxy/{path:.*}`.** Lets a
  browser on the hub fetch a paired media server's API over the existing reverse
  tunnel (Phase 1 of hub inline media browsing). The endpoint authenticates the
  user, verifies they own the server, and confirms a live relay session, then
  round-trips the request to the server and returns its response. Pieces:
  - `Relay\RelayProxyBridge` (HTTP-worker side) publishes the request over a
    `workerman/channel` broker and awaits the reply on a per-worker event,
    blocking only the request's coroutine.
  - `Relay\RelayProxyManager` (relay-ws-worker side) owns the tunnels: it sends an
    `HTTP_REQUEST` frame, reassembles the streamed `HTTP_RESPONSE` chunks
    (`HEAD → BODY* → END`), and publishes the response back. Per-request timeout
    → 504; tunnel drop → 503.
  - `Relay\RelayProxyProtocol` constants; channel broker started in
    `Application::boot()`; `RelayWorker` joins the broker + wires the proxy on
    `onWorkerStart`.
  - `Http\Controllers\ServerProxyController` (owner-gated; 401/404/403/503/504).
  - Consumes `detain/phlix-shared` ^0.10.0 (`HTTP_REQUEST`/`HTTP_RESPONSE` types).
- **`workerman/channel`** dependency for cross-process (HTTP-worker ↔ relay-worker)
  request/response delivery.

### Security
- **Invite-link redemption is now atomic single-use (B5).** `Hub\InviteLinkHandler::redeemInviteLink()`
  previously read `use_count`, decided the invite was still valid, then issued a SEPARATE
  unconditional `UPDATE … use_count + 1` — a check-then-act race in which two concurrent
  redemptions could both pass the read and both increment, redeeming a `max_uses = 1`
  invite twice. The read-decide-then-increment is replaced by ONE conditional UPDATE the
  database evaluates atomically — `UPDATE invite_links SET use_count = use_count + 1 WHERE
  token_hash = :token_hash AND use_count < max_uses AND (expires_at IS NULL OR expires_at >
  :now)` — so of N concurrent redemptions exactly `max_uses - use_count` affect a row and
  the rest affect zero. Zero affected rows is treated as "already used / expired / invalid"
  and rejected with the existing exhausted error (410); the share is granted only on exactly
  one affected row. The invite metadata (owner/server/library/permission) is read from the
  authoritative `invite_links` row so the claim and the resulting share always agree with the
  persisted invite. Multi-use invites still allow up to `max_uses` redemptions; expired,
  not-found, and self-redeem cases keep their existing errors.
- **Client relay mount now requires a per-user, revocable hub relay token (S2, closing half).**
  `Relay\ClientRelayWorker` no longer accepts the media server's long-lived 7-day
  **enrollment JWT** as a client credential. At WS mount (`/client/{server_id}`) it now
  (1) validates the short-lived, revocable, per-user relay token via
  `Hub\ClientRelayTokenService::validate()`, (2) requires the token's bound `server_id`
  to equal the path-derived server, and (3) re-confirms the bound user still **owns** that
  server via `Hub\ServerInfoHandler` — mirroring the HTTP relay proxy's ownership gate in
  `ServerProxyController::proxy()`. A mount that presents only an enrollment JWT, a token
  scoped to a different server, a token for a non-owned server, or a revoked/expired token
  is rejected with WS close code 4401. The legacy `?token=` query-string credential path
  was **removed** (`extractJwt` → `extractClientToken`), so bearer secrets never land in
  access/proxy logs or request histories — the token must be presented via
  `Authorization: Bearer` or the `Sec-WebSocket-Protocol` subprotocol. Builds on S2a (the
  `client_relay_tokens` table, migration 032, and the mint endpoint).
- **All bearer-ish ids are CSPRNG (S4).** Audited every id/secret mint point
  (`grep -rn 'mt_rand\|uniqid(\|rand(\|random_int(' src/`): there are no
  non-crypto RNG usages left in any id/secret path. The claim `id` — the
  unguessable poll secret a headless server uses to fetch its one-time
  enrollment JWT from `GET /api/v1/server-claims/{id}` — is a 128-bit CSPRNG
  RFC-4122 v4 UUID minted via `Common\Support\Ids::uuidV4()` (`random_bytes(16)`),
  as are the server, heartbeat, relay-session, client-mount, federation, invite,
  audit, request, and user ids consolidated under `Ids` in Q1. Added a focused
  regression test (`ClaimRequestHandlerTest::testHandleNewClaimMintsCsprngClaimIds`)
  asserting the persisted claim id is canonical-UUIDv4-shaped and unique across a
  large sample (the observable signature of a CSPRNG mint), plus a shape assertion
  on the single-claim insert path. The remaining `random_int()` callers are the
  display-only claim code and admin reset-password generator — both already CSPRNG.
- **Relay tunnel HELLO now cryptographically validates the `enrollment_jwt`.**
  `Relay\Tunnel` verifies the Ed25519-signed enrollment JWT (via
  `EnrollmentJwtService`) and requires its `server_id` to match before activating
  a tunnel — previously the token was accepted without validation, so any client
  could open a tunnel by guessing a `server_id`.
- **Enrollment-key rotation now keeps a 24h overlap window (S7).** Previously
  `Ed25519KeyManager::rotate()` discarded the old key the instant a new one was
  generated, so every outstanding 7-day enrollment JWT was invalidated at the
  next heartbeat (spurious `ENROLLMENT_TOKEN_EXPIRED`) the moment an operator
  rotated. `rotate()` now retains the PUBLIC half of the outgoing key (kid + raw
  public key) in a `<key>.previous.json` sidecar, stamped with a 24h overlap
  expiry (`Ed25519KeyManager::OVERLAP_TTL_SECONDS`). During the overlap:
  - `EnrollmentJwtService::validateEnrollmentJwt()` accepts a token whose `kid`
    matches **either** the current key **or** the still-valid previous key, and
    verifies the signature against the matched key's public half (it also now
    pins the header `kid` to the resolved kid to block a key-confusion swap).
  - the JWKS at `GET /.well-known/jwks.json` publishes **both** keys, so a
    standards-compliant consumer (the media server) selects the right key by
    `kid` and 7-day JWTs minted before the rotation keep validating until they
    naturally expire.
  After the overlap window lapses the previous key is dropped on next access
  (active-key list, JWKS, and verification all reject it) and the sidecar is
  pruned. Only the public half is retained — the hub never signs with the old
  key after rotating. The never-rotated single-key path is unchanged and writes
  no sidecar. A `Closure(): int` clock is now injectable into `Ed25519KeyManager`
  for deterministic overlap-expiry testing.
- **Relay proxy admission is gated on the live tunnel registry, not the stale
  `relay_active` DB flag (B7).** The `relay_active` column (derived from
  `EXISTS(relay_sessions … closed_at IS NULL)`) can lag the truth after a
  relay-worker crash/restart, where `Hub\RelaySessionManager::closeSession()`
  is never reached and open rows are left behind. Previously
  `ServerProxyController` trusted that stale flag and forwarded, so the request
  hung until it timed out into a slow **504**. Now the in-memory tunnel registry
  owned by the relay worker is the authoritative gate: `Relay\RelayProxyManager`
  cross-checks `TunnelManager::getTunnelForServer()` at admission and, when there
  is no live, ACTIVE tunnel, fails fast with **503** carrying the distinct code
  `server.no_tunnel` (was the ambiguous `server.offline`) instead of forwarding.
  On relay-worker start, `Relay\RelayWorker::onWorkerStart()` now reconciles
  `relay_sessions` via the new
  `RelaySessionManager::closeOrphanedSessions(list<string> $liveServerIds)`:
  every open session whose `server_id` is not backed by a live tunnel is marked
  closed (`close_reason = 'reconciled_on_start'`), so orphaned `relay_active=1`
  rows left by a crash re-converge. The DB flag remains for display only
  (dashboard / server-detail badge).

### Fixed
- **`PhlixMySQLConnection`: hold the per-connection coroutine mutex for the WHOLE explicit transaction (B4).** The query-mutex (below) only made a *single* `query()` atomic w.r.t. other coroutines, so a multi-statement `beginTrans()`…`commitTrans()` — or a `SELECT … FOR UPDATE` immediately followed by an `UPDATE` — released the mutex **between** statements, letting a second coroutine's query interleave onto the shared PDO socket *inside* the first coroutine's open transaction (running its statement in, and even committing/rolling back, the first coroutine's uncommitted work; defeating `FOR UPDATE` row-lock guards). `beginTrans()` now acquires the mutex for the whole transaction and `commitTrans()`/`rollBackTrans()` release it — always, including on exception paths (`try`/`finally`) and idempotently (our `execute()` override's in-query rollback plus the caller's own catch-block rollback release exactly once). The transaction holder is tracked in the existing `queryLockHolder` field, so the holder's own nested `query()` calls run **reentrantly** (no self-deadlock); a different coroutine's `query()`/`beginTrans()` **blocks** until the holder commits or rolls back. CLI paths (coroutine id `< 0`: migrations, cron) still run directly with no Channel. The two read-then-write callers that relied on a bare `SELECT … FOR UPDATE` (`Hub\ClaimRequestHandler::handleClaimCode()` double-claim guard; `Hub\HeartbeatHandler::handle()` existence check → `UPDATE`/`INSERT`) are now wrapped in an explicit `beginTrans()`/`commitTrans()`/`rollBackTrans()` so the row lock actually spans the read and the writes (under autocommit it was released the instant the `SELECT` returned). `Auth\AuthManager::register()` already used explicit transactions and gains the protection automatically.
- **`PhlixMySQLConnection`: type-aware parameter binding for emulated prepares (`LIMIT`/`OFFSET` fix).** Emulated prepares (below) send bound params as strings by default, so `LIMIT :limit`/`OFFSET :offset` became `LIMIT '50'` and MySQL rejected them with a 1064 syntax error (e.g. `HeartbeatHandler` recent-server lookup, any paginated query). `execute()` is now overridden to bind each value with its natural PDO type (`int → PARAM_INT`, `bool → PARAM_BOOL`, `null → PARAM_NULL`, else `PARAM_STR`) — mirroring the parent's prepare/execute + one-shot 2006/2013 reconnect — so integer placeholders stay unquoted. Verified on the live hub: bound + positional + mixed `LIMIT`/`OFFSET` queries succeed and 120 concurrent claim POSTs stay corruption-free.
- **`PhlixMySQLConnection`: force emulated + buffered prepared statements (the actual fix for the pairing/login 500s).** The per-connection mutex (below) serialises `query()` calls, but the hub still 500'd under concurrent requests with `Call to a member function bindParam() on false` / `HY093 Invalid parameter number`. Root cause: the parent connects with **native, unbuffered** prepares, and because mysqlnd's socket is coroutine-hooked under Swoole, each statement keeps per-statement server-side state on that socket which **leaks across coroutine yields** — wedging the shared connection so the next `prepare()` returns `false`. `connect()` now sets `PDO::ATTR_EMULATE_PREPARES = true` (prepare is client-side only, no socket round trip) and `PDO::MYSQL_ATTR_USE_BUFFERED_QUERY = true` (every result row is consumed immediately, so nothing pending survives a yield). Verified on the live hub: **150 concurrent claim POSTs with zero connection corruption** (was ~5-10% before). Parameterisation stays injection-safe (PDO still quotes bound values; charset is utf8mb4).
- **`PhlixMySQLConnection`: serialise queries on a per-connection coroutine mutex (+ default the charset to `utf8mb4`).** Under the Swoole event loop the DI container shares ONE `Workerman\MySQL\Connection` across every per-request coroutine, but it wraps a single PDO socket. With nothing guarding it, a second coroutine could start a query mid-flight on that socket (Swoole's runtime hook yields while a query waits) — corrupting the connection so `prepare()` silently returned `false` and every later query threw `Call to a member function bindParam() on false`, crashing the HTTP worker (500s). This surfaced on the **pairing/claim** flow and the parallel **My Servers / dashboard** widget fetches right after login. `query()` now runs each query under a reentrant per-coroutine `Swoole\Coroutine\Channel` mutex (direct passthrough outside a coroutine, e.g. CLI migrations). Also defaults the connection charset to `utf8mb4` (parent defaults to legacy `utf8`/utf8mb3, which makes MySQL 8 refuse to bind utf8mb3 params into utf8mb4 columns — error 3988 — on writes). Brings the hub's connection subclass to parity with phlix-server's. CI: the Psalm job now loads `ext-swoole` so it can reflect `Swoole\Coroutine\Channel`.

### Changed
- **`web-ui`: bumped `@phlix/ui` `v0.41.0` → `v0.44.0` and rebuilt the committed SPA bundle (`public/assets/app/`).** Keeps the hub's shared SPA in lockstep with the media server. Picks up: random-access (sparse) library-grid paging so the A-Z jump rail loads the titles at the jumped-to letter (v0.42.0); synchronous scroll measurement so the grid window can't freeze under scroll load (v0.43.0); and the player's signed direct-play `stream_url` consumption (v0.44.0 — the client half of the media server's signed-URL gate; harmless for the hub, which doesn't serve media bytes, but keeps both consumers on one `@phlix/ui` version). `package.json`/`package-lock.json` pin the new git tag; the Vite bundle was regenerated. No hub PHP changed.
- **`web-ui`: bumped `@phlix/ui` `v0.39.0` → `v0.41.0` and rebuilt the committed SPA bundle (`public/assets/app/`).** Fixes the **My Servers** and **Federation** pages showing "unauthorized" with a Retry button that never cleared, and makes the **"Add server"** button functional. Root cause: the SPA's default API client used a no-op token store, so those pages never sent the user's Bearer token and the hub's `AuthMiddleware` returned 401. v0.41.0 sends the session token by default; "Add server" now opens a modal that posts a claim code to `POST /api/v1/server-claims/claim`. `package.json`/`package-lock.json` pin the new git tag; the Vite bundle was regenerated. No hub PHP changed.
- **`web-ui`: bumped `@phlix/ui` `v0.30.0` → `v0.36.0` and rebuilt the committed SPA bundle (`public/assets/app/`).** Picks up the shared-UI work served at `/app/*`: full-width layout, clicking a poster opens the info/detail page, the matched/unmatched metadata filter, clickable cast (each cast name opens that title's library filtered to the actor), the listing grid pre-sized to the full result count with on-demand paging, and the A-Z jump rail on long library listings. `package.json`/`package-lock.json` pin the new git tag; the Vite bundle was regenerated. No hub PHP changed.

### Added
- **Shared admin console — `/api/v1/admin/*` API + the hub SPA admin section.** The hub now mounts
  the shared `@phlix/ui` admin console at `/app/admin/*` (Hub Dashboard, Users, Logs, Settings,
  Audit Logs), exposed via a `requiresAdmin` nav entry and gated server-side by
  `[AuthMiddleware, AdminMiddleware]` (401 `auth.required` / 403 `auth.not_admin`). It is backed by a
  new `/api/v1/admin/*` surface the shared admin clients call: `GET /api/v1/admin/logs`(+`/tail`,
  `/tail-all`) and `GET/PUT /api/v1/admin/settings` reuse the existing `LogController` /
  `HubSettingsController` (mirroring the back-compat `/api/v1/me/logs*` and `/api/v1/me/hub-settings`
  routes — `putSettings()` now also returns the re-resolved `{settings, overridden}` so the page
  refreshes its custom-badges); a new `AdminUserController` serves `/api/v1/admin/users`
  (list/create + `{id}` get/update/delete + `set-admin` + `reset-password` + an always-empty
  `{id}/profiles`, since the hub has no profiles table) on top of `UserRepository` (gained
  `findAll`/`update`/`delete`/`countAdmins`); and a new `AdminDashboardController` serves
  `GET /api/v1/admin/dashboard/summary` (server fleet total/online/offline, active relay sessions,
  pending requests, user count) and `GET /api/v1/admin/dashboard/activity?limit=` (recent audit
  events). The hub SPA (`web-ui`) bumped `@phlix/ui` to `v0.19.0` and wires the section via
  `buildHubAdminRoutes()`; the built bundle is committed to `public/assets/app/`. Documented in the
  README and `phlix-docs` (new Hub Admin Console page). (PRs #75–#79.)

- **Hub: server detail page at `/servers/{id}` — server info, active relay session, and heartbeat history (H.3).** New `GET /api/v1/me/servers/{id}` API endpoint (`ServerDetailController`) returns server info (`ServerInfoHandler`), active relay session (`RelaySessionManager::getActiveSession()`), and the last 20 heartbeat rows (`HeartbeatHandler::getHeartbeatHistory()`). Ownership validated (403 if not owner). The SSR shell `home/servers.tpl` is populated client-side by vanilla JS (`servers.js`) — `formatRelativeTime()`, `formatUptime()`, `formatBytes()` helpers — with `credentials: 'include'` and `encodeURIComponent()` on the path param. "View Details" button added to each server card in `server-card.tpl`; "Servers" nav link added to `layouts/base.tpl`. PHPUnit suite: 575 tests unchanged. PHPStan level 9 clean (0 new errors introduced by this step).

- **Hub: library share management UI at `/manage-shares` and `/shared-with-me` — create/revoke shares, inline permission edit (H.2).** New SSR pages (`manage-shares.tpl`, `shared-with-me.tpl`) backed by vanilla JS (`manage-shares.js`, `shared-libraries.js`). The "Share Library" modal lets you select a server, library, collaborator email, permission level, and optional expiry, then create the share via `POST /api/v1/me/shares`. The "Libraries I've Shared" table supports inline permission changes (`PATCH /api/v1/me/shares/{id}`) and one-click revoke (`DELETE /api/v1/me/shares/{id}`). The "Shared With Me" page renders incoming shares as cards with a "Browse Library" link. Navigation items wired into `layouts/base.tpl`. PHPUnit suite: 575 tests unchanged.

- **`webman/console` CLI — `bin/phlix` (step 0.8).** Added `webman/console` and a custom `bin/phlix` entrypoint that registers `Phlix\Hub\Console\Commands\*` instances on a `Webman\Console\Command` application (Symfony Console under the hood). Two commands ship: `migrate` (applies `migrations/*.sql` via the existing `Phlix\Hub\Common\Database\MigrationRunner`, idempotent through its tracking table) and `smoke:jwt` (proves the `JwtHandler` ↔ `Phlix\Shared\Auth\JwtClaims` create/validate round-trip). The CLI is a one-shot process — no Swoole loop — and all database access is lazy, so `php bin/phlix list` works with no database. `MigrationRunner` is no longer `final` so the `migrate` command can inject and unit-test a mocked runner; `scripts/run-migrations.php` is unchanged. Run with `php bin/phlix <command>`.

- **Bare-metal Swoole + php-uv build (step 0.3).** `scripts/install.sh` now compiles the Swoole and php-uv extensions from source during a fresh install (and on the `--update` repair path), giving the step 0.2c coroutine runtime real extensions on Debian/Ubuntu hosts — not just in Docker. The Swoole `./configure` flag set and php-uv `--with-uv` build mirror `phlix-server` exactly. The build is **idempotent**: each step short-circuits via `php -m` when the extension already loads, so re-running the installer never triggers the slow recompile.

- **Workerman disable-function preflight (step 0.3).** A new preflight in `scripts/install.sh` fails loudly and early if `disable_functions` blocks any process-control / posix / socket primitive Workerman needs.

- **Swoole + php-uv loaded in the PHPUnit CI job (step 0.3).** The `phpunit` job in `.github/workflows/ci.yml` now loads both extensions and verifies them with `php -m | grep -iE '^(swoole|uv)$'` before the suite runs.

- **Coroutine runtime enabled (step 0.2c).** `start.php` now sets `Worker::$eventLoopClass = \Workerman\Events\Swoole::class` before any `Worker` is instantiated and calls `Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_ALL)` in the master process, mirroring `phlix-server/start.php`. The block is guarded by `extension_loaded('swoole')` with a `trigger_error(E_USER_WARNING)` fallback so dev hosts without ext-swoole still boot (the loaded-extension assertion lands in CI in step 0.3). Audit of `src/` for `protected|private|public static $`, `global $`, and `$GLOBALS[…]` carrying per-request data found **zero offenders** (output recorded in `/tmp/0.2-hub-static-audit.txt`). Introduced `Phlix\Hub\Http\RequestContext` — a thin typed wrapper around `support\Context` with `setUserId/getUserId/hasUserId/clearUserId` — as the canonical place to publish and read per-request data; mirrors `Phlix\Server\Http\RequestContext`. `AuthMiddleware` now publishes the authenticated user-id into the coroutine-local context on a successful auth and explicitly does NOT publish on any rejection path (missing token, invalid token, unknown user). New `tests/Unit/Coroutine/ContextIsolationTest.php` (10 tests, 100% coverage on `RequestContext.php`) proves per-fiber isolation and exercises the ext-swoole graceful-fallback branch. `AuthMiddlewareTest` extended with `Context::destroy()` setUp + two new tests verifying the publish/no-publish behavior. Documented in `phlix-docs/docs/dev/coroutine-runtime.md`.

### Changed
- **Upgraded to Webman 2.2 / Workerman 5.1.** Added `workerman/webman-framework:~2.2` and pinned `workerman/workerman:~5.1` as a prerequisite for coroutine support (step 0.2). No other changes.
- `Phlix\Hub\Hub\TlsCertificateManager::provisionCertificate()` (and
  the underlying `runAcmeChallenge()` flow) now throws a
  `\RuntimeException` with a stable, machine-grep-able message —
  `'ACME certificate provisioning is not implemented in this build.
  Provision certs out-of-band — see docs/hub-admin/tls.md.'` — instead
  of silently shelling out to `openssl`, generating an account key
  and CSR, and then returning `file_exists(...fullchain.pem)` as if
  it had actually issued anything. Read-side helpers
  (`getCertificatePath`, `getPrivateKeyPath`, `needsRenewal`) still
  tell the truth from on-disk material. New `isProvisioned(string
  $subdomain): bool` helper exposes that truth directly. Shell-safety
  pass: the cert-expiry openssl call is now routed through
  `proc_open` with an argv array (no shell, no `escapeshellcmd`),
  and the temp-file cleanup in CSR generation no longer needs to
  swallow `@unlink` errors because that code path is gone.
  `DnsAliasManager::allocateSubdomain()` catches the new exception
  and logs a warning so subdomain (DNS) allocation still succeeds —
  TLS is now an out-of-band step. `DnsAliasManager::refreshCertificate()`
  lets the exception propagate. `SubdomainController::allocate()` no
  longer invokes cert provisioning at all — DNS allocation succeeds
  unconditionally and the cert paths come back as empty strings until
  material is installed out-of-band, so clients can distinguish "DNS
  wired, TLS pending" from a fully provisioned state. The explicit
  cert-refresh entry point `SubdomainController::refreshCertificate()`
  (not yet routed publicly) catches `\RuntimeException` and returns
  **HTTP 501 Not Implemented** with
  `{"error":"NOT_IMPLEMENTED","code":"tls.acme_not_implemented",...}`
  and a `Link: </docs/hub-admin/tls.md>; rel="help"` header.
  Previously the manager looked complete on paper but in practice
  silently failed every provisioning attempt.
- `Phlix\Hub\Http\Controllers\RelayController::handle()` — the
  post-auth, post-`Upgrade: websocket` HTTP path now returns
  **HTTP 501 Not Implemented** (RFC 9110 §15.6.2) instead of
  HTTP 500. This endpoint is HTTP-only by design: the relay tunnel is
  actually established over the dedicated WebSocket worker (`ws://…:8802`,
  see `RelayWorker`), so the HTTP handler exists only to redirect
  callers there. The body carries a stable machine-readable shape:
  `{"error":"NOT_IMPLEMENTED_VIA_HTTP","code":"relay.ws_http_endpoint",
  "message":"…","ws_endpoint":"ws://…:8802","protocol":"…",
  "docs":"https://detain.github.io/phlix-docs/dev/relay-protocol"}`
  plus `Link: <docs-url>; rel="help"` and `X-WS-Endpoint: ws://…:8802`
  headers. Auth gates (401, 426) are unchanged — only the terminal
  status code and body shape changed. Previously the 500 misled clients
  into retrying as if this were a transient server fault.

### Known Limitations
- **Step C.8 ACME / Let's Encrypt provisioning is not implemented in
  this build.** `TlsCertificateManager::provisionCertificate()` throws
  `\RuntimeException` with the stable message
  `'ACME certificate provisioning is not implemented in this build.
  Provision certs out-of-band — see docs/hub-admin/tls.md.'`, and the
  cert-refresh path of `POST /api/v1/servers/{id}/subdomain` returns
  HTTP 501 `code=tls.acme_not_implemented`. Subdomain allocation (DNS
  record + DB row) still works; operators install TLS material out-of-
  band — see [`docs/hub-admin/tls.md`](docs/hub-admin/tls.md).
- **Hub relay TLS depends on out-of-band certificates.** The relay URL is
  advertised as `https://{subdomain}.{public_domain}`, but automatic
  certificate provisioning is the stubbed ACME flow above — operators must
  install TLS material out-of-band (see `docs/hub-admin/tls.md`) before the
  relay endpoint presents a valid certificate. The relay tunnel itself
  (server-side and client-facing) is implemented; see "Added".

### Fixed
- **Admin console no longer renders for an unvalidated session or a non-admin (`@phlix/ui` → v0.20.0).**
  The shared SPA router guard treated a token's mere *presence* in `localStorage` as "logged in" and applied
  no admin-role check, so after a reload a stale/expired token still rendered every `/app/*` route — including
  the whole `/app/admin/*` console — and the account badge fell back to a generic "A" because the user was
  never rehydrated. (The hub API already returned 401/403 via `[AuthMiddleware, AdminMiddleware]`, so this was
  client-side broken access control, not data exposure.) v0.20.0 validates a restored token once via
  `/auth/me` before the first protected route resolves — clearing it and redirecting to login when invalid —
  and redirects a logged-in non-admin away from the admin section. `web-ui/package.json` pins `#v0.20.0`
  (commit `426e1ba`); the committed `public/assets/app/` bundle is rebuilt; no hub code changed.
- **`scripts/install.sh --update` no longer exits 1 after a successful update.** `do_update()`'s final
  statement was `[ "$prev_commit" = "$new_commit" ] && info "(already up to date)"`; when the commit
  actually changed (a real update — the common case) that test evaluated to 1, and because `do_update`
  runs as a bare statement under `set -euo pipefail`, the non-zero return aborted the script before the
  trailing `exit 0` — so a successful update reported failure to anyone checking `$?` (a no-op update,
  where the commits matched, exited 0 and masked it). The check is now an `if` block followed by an
  explicit `return 0`.
- **Admin dashboard summary 500 + audit-log binding — named query params must be colon-free.**
  `GET /api/v1/admin/dashboard/summary` returned HTTP 500 (`SQLSTATE[HY093] Invalid parameter
  number: parameter was not defined`) because `AdminDashboardController` bound the pending-requests
  counter with a colon-prefixed key (`[':status' => 'pending']`). `workerman/mysql`'s `Connection::bind()`
  prepends the `':'` itself, so a leading colon produces the placeholder `'::status'`, which PDO never
  matches. Corrected to the colon-free form (`['status' => 'pending']`) the rest of the codebase and
  `.claude/rules/database-queries.md` already use. The same latent bug in `AuditLogRepository` (the
  `log()` INSERT and every `find()` filter) is fixed too — DB-backed audit logging and filtered audit
  queries silently failed before this. The misleading `[':id' => $id]` example in
  `PhlixMySQLConnection`'s docblock (which propagated the mistake) is corrected. A new
  `tests/Support/BindingContractConnection` test double replays workerman's real binding rule (throws
  HY093 on a colon-prefixed key) so this class of bug can no longer pass a green test.
- `Phlix\Hub\Http\Controllers\ServerManageController::accessInfo()` now
  populates `relay_url` when the relay tunnel is active and the server has
  been allocated a subdomain (via migration 008's `servers.subdomain`).
  The URL is built as `https://{subdomain}.{public_domain}` using the new
  `public_domain` key in `config/server.php` (default `phlix.media`,
  overridable via the `HUB_PUBLIC_DOMAIN` env var). Previously the field
  was hardcoded to `null`, so the response never exposed the relay URL
  at all. The response shape (`relay_url` key) is unchanged. With the
  client-facing relay worker now implemented (see "Added"), `relay_url`
  is reachable end-to-end once the server's tunnel is active and TLS
  material is installed for the subdomain (cert provisioning is still
  out-of-band — see "Known Limitations").
- `migrations/012_enrolled_at_and_last_frame_at.sql` — creates the
  `servers.enrolled_at` and `relay_sessions.last_frame_at` columns
  that `ClaimRequestHandler` and `RelaySessionManager` write to.
  Without this migration a fresh database could not complete a
  server claim or record relay frame activity. The same migration
  also back-fills `enrolled_at` from `created_at` for any rows that
  already exist. Migration `007_server_claims_and_servers.sql` was
  also updated to (a) drop its forward reference to `enrolled_at`
  in an `AFTER` clause (column position is cosmetic) and (b) use
  `ADD COLUMN IF NOT EXISTS` so a re-run on a partly-patched
  database is a no-op instead of an error.
- `Phlix\Hub\Hub\ServerInfoHandler::getServerInfo()` and `getServersForUser()`
  now populate `ServerInfoDto::relayActive` from the actual database state
  (an `EXISTS` subquery against `relay_sessions` for rows where
  `closed_at IS NULL`). The field was previously hardcoded to `false`,
  so `GET /api/v1/me/servers/{id}/access-info` and the My Servers dashboard
  always reported the relay tunnel as down regardless of its real state.
  The DTO contract is unchanged; only the value source was fixed. NOTE:
  `relayActive=true` means a *server* has an open relay session with the
  hub (the server-side tunnel is up). Clients reach the server through the
  hub via the client-facing relay worker (`ws://…:8803`, see "Added"),
  authenticating with their enrollment JWT.

### Added
- **Client-facing hub relay worker (Section 9) — remote access through the
  hub is now wired end-to-end.** Previously only the *server-side* tunnel
  half existed; the client-facing half is now implemented and unit-tested:
  - `Phlix\Hub\Relay\ClientRelayWorker` (`src/Relay/ClientRelayWorker.php`) —
    a Workerman WebSocket worker on `ws://…:8803` (`ClientRelayWorker::DEFAULT_PORT`,
    overridable via the `client_relay_port` config). Started by
    `Application::run()` alongside the server-side `RelayWorker` (`:8802`).
    It extracts the enrollment JWT from `Authorization: Bearer`,
    `Sec-WebSocket-Protocol: bearer, <jwt>`, or `?token=` (in that order),
    validates it for the requested `server_id` via `EnrollmentJwtService`,
    and on success delegates to `ClientMountController`.
  - `ClientMountController::onWebSocketConnect/onClientMessage/onClientClose`
    now have a real caller (the worker). `acceptClient()` binds the client
    to the matching server `Tunnel` via `TunnelManager`; frames are parsed
    with `FrameDecoder` and routed per channel so a single server tunnel can
    multiplex many concurrent clients. Idle sessions are swept by `IdleReaper`.
  - `ClientMountController::handle()` (the plain-HTTP `GET /client/{server_id}`
    route) is no longer a 401 stub: it returns **426 Upgrade Required** when
    no WebSocket upgrade is requested and **501** (with `X-WS-Endpoint`)
    steering callers to the `ws://…:8803` worker — mirroring `RelayController`'s
    HTTP-endpoint contract.
  - Requires `phlix-shared ^0.5.1` (relay channel-mux). The server side
    (`phlix-server`) rewrote `RelayConsumer` to the same multiplexed tunnel
    protocol with per-channel DATA routing.
  - Tests: `ClientRelayWorkerTest`, `TunnelTest`, `TunnelManagerTest`,
    `RelayWorkerTest` under `tests/Unit/Relay/`.
- **Step D.5 — Invite-Link Sharing**: Single-use invite link sharing for library access.
  - `InviteLink` DTO — represents an invite link with expiry, max uses, and status checks (`isExpired()`, `isExhausted()`, `canUse()`).
  - `InviteLinkHandler` — business logic for creating, redeeming, listing, and revoking invite links.
  - `InviteLinkController` — API controller with endpoints:
    - `POST /api/v1/me/invite-links` — create a new invite link
    - `GET /api/v1/me/invite-links` — list all invite links for the authenticated user
    - `DELETE /api/v1/me/invite-links/{id}` — revoke an invite link
    - `GET /invite/{token}` — public invite acceptance page
  - `migrations/009_invite_links.sql` — creates `invite_links` table with token hash, max uses, and expiry tracking.
  - Smarty templates: `home/invite-link.tpl` (link display card), `home/accept-invite.tpl` (acceptance page).
  - Tests: `InviteLinkTest` (13 tests), `InviteLinkHandlerTest` (7 tests), `InviteLinkControllerTest` (11 tests).
  - `HubServicesProvider` registration for `InviteLinkHandler` and `InviteLinkController`.
  - `docs/hub/invite-links.md` — end-user guide for invite link sharing.
  - `docs/reference/api/hub-invite-links.md` — API reference documentation.

- **Step C.9 — Shared Libraries (Friends/Family)**: Library sharing between Hub users.
  - `LibraryShare` DTO — represents a library share record with permission levels (read/readwrite), expiry, and revocation state.
  - `SharedLibraryDto` DTO — represents a library shared with the current user, including access URLs and permission level.
  - `LibrarySharingHandler` — business logic for share creation, revocation, permission updates, and listing outgoing/incoming shares.
  - `LibraryShareController` — API controller with endpoints:
    - `POST /api/v1/me/shares` — create a new library share
    - `GET /api/v1/me/shares` — list outgoing and incoming shares
    - `DELETE /api/v1/me/shares/{id}` — revoke a share
    - `PATCH /api/v1/me/shares/{id}` — update share permission
  - `migrations/009_library_shares.sql` — creates `library_shares` table with permission levels, expiry, and proper indexes.
  - SSR pages: `GET /shared-with-me` (libraries shared with you), `GET /manage-shares` (libraries you've shared).
  - Smarty templates: `home/shared-with-me.tpl`, `home/manage-shares.tpl`.
  - Tests: `LibraryShareTest` (13 tests), `LibrarySharingHandlerTest` (12 tests), `SharedLibraryDtoTest` (4 tests), `LibraryShareControllerTest` (12 tests).
  - `HubServicesProvider` registration for `LibrarySharingHandler` and `LibraryShareController`.
  - `docs/hub/shared-with-friends.md` — end-user guide for library sharing.

- **Step C.8 — Public Hostname (`*.phlix.media`)**: Subdomain allocation for enrolled servers.
  - `DnsAliasManager` — allocates deterministic 8-char subdomains (sha256 of server_id), stores in `servers.subdomain`, creates DNS records via pluggable `StaticZoneManager`.
  - `TlsCertificateManager` — read-side cert helpers (path/expiry lookups, `isProvisioned()`, `needsRenewal()`) over a configurable certs directory. NOTE: automated ACME issuance is NOT implemented — `provisionCertificate()` throws and operators install certs out-of-band (see [`docs/hub-admin/tls.md`](docs/hub-admin/tls.md)); see the "Changed" / "Known Limitations" sections above.
  - `RelayRouter` — routes inbound requests by Host header to the correct relay session based on subdomain.
  - `SubdomainController` — `POST /api/v1/servers/{id}/subdomain` (allocate/retrieve) and `DELETE /api/v1/servers/{id}/subdomain` (revoke).
  - `StaticZoneManager` — static zone file writer for DNS record management.
  - `migrations/008_subdomain_allocation.sql` — adds `subdomain` column to `servers`, creates `dns_challenges` table for ACME DNS-01.
  - Tests: `DnsAliasManagerTest` (8 tests), `TlsCertificateManagerTest` (6 tests), `RelayRouterTest` (11 tests), `SubdomainControllerTest` (6 tests).
  - `HubServicesProvider` registration for `StaticZoneManager`, `TlsCertificateManager`, `DnsAliasManager`, `RelayRouter`, `SubdomainController`.
  - `config/hub.php` keys: `dns_zone_dir`, `tls_certs_dir`, `acme_email`, `dns_provider`.

- User signup, login, logout, and `/my-servers` dashboard MVP. Routes: `GET /signup`, `POST /signup`, `GET /login`, `POST /login`, `POST /logout`, `GET /my-servers`, plus JSON variants `POST /api/v1/auth/{signup,login,logout,refresh}` and `GET /api/v1/me`.
- **Step C.4 — My Servers dashboard**: `GET /api/v1/me/servers` (JSON list of claimed servers), `DELETE /api/v1/me/servers/{id}` (remove a claimed server), `GET /api/v1/me/servers/{id}/access-info` (best direct/relay URL). SSR pages: `GET /my-servers` (server cards with status badges, last-seen, version, hostnames), `GET /claim-server` (claim-code entry form). Smarty templates: `home/my-servers.tpl`, `home/claim-server.tpl`, `partials/server-card.tpl`. Client-side `my-servers.js` handles remove-with-confirmation. CSS in `app.css` covers server cards, status badges, empty states, claim form.
- JWT auth using the shared `Phlix\Shared\Auth\JwtClaims` shape. `JwtHandler::validateAccessToken()` returns a hydrated `JwtClaims` instance — the cross-repo wire is now live.
- `AuthMiddleware` (Bearer or cookie; redirects to `/login` for HTML, 401 for JSON) and `AdminMiddleware` (gates routes on `users.is_admin`).
- `AuditLogger` writing to a new `audit` log channel (`.logs/audit.log` by default) for signup, login, logout, permission-denied, and generic auth-failure events.
- PSR-14 dispatch for `UserCreated`, `UserLoggedIn`, `UserLoggedOut` events via the shared FQCNs in `Phlix\Shared\Events\Auth\*`.
- First-user auto-promotion to admin during signup (matches phlix-server's bootstrap policy from SESSION_HANDOFF.md decision #7).
- Smarty templates under `public/templates/{layouts,auth,home}/` for the SSR pages.
- `config/auth.php` plus `HUB_JWT_SECRET`, `HUB_JWT_ACCESS_TTL`, `HUB_JWT_REFRESH_TTL` env vars.
- Two new service providers in the container: `AuthServicesProvider`, `HttpServicesProvider`.
- `scripts/smoke-jwt-roundtrip.php` — minimal smoke proving the JwtHandler ↔ JwtClaims round-trip.
- `docs/hub/signup-login.md` — end-user guide for the signup/login flow.
- Expanded `docs/dev/architecture-hub.md` with request lifecycle, auth flow Mermaid diagrams, and the JwtClaims wire description.
- `docs/reference/api/hub-auth.yaml` — OpenAPI 3.0 spec for `/api/v1/auth/*` and `/api/v1/me`.
- Database schema: `users`, `servers`, `server_claims`, `server_heartbeats`, `shared_libraries`, `relay_sessions`, `webhooks` (migrations `001_users.sql` through `005_webhooks.sql`).
- `Phlix\Hub\Common\Database\MigrationRunner` — idempotent runner backed by a `migrations` tracking table; replaces the placeholder migration runner.
- `tests/Common/Database/MigrationRunnerTest.php` — unit coverage for the runner (file discovery, idempotency, statement splitting, error wrapping).
- `tests/Unit/Migrations/MigrationFileTest.php` — static checks on every migration file (header comment, InnoDB + utf8mb4 declaration, balanced parens, `CHAR(36)` PKs).
- `tests/Integration/Migrations/MigrationRunnerIntegrationTest.php` — live-DB integration test driven by `HUB_TEST_DB_*` env vars; skipped automatically when env is missing or the cluster runs Group Replication multi-primary.
- `docs/dev/schema.md` — canonical schema reference with mermaid ER diagram and per-table documentation.
- `migrations/006_server_heartbeats_sent_at.sql` — adds nullable `sent_at DATETIME` column to `server_heartbeats` for clock-skew detection against `received_at`. Persists `HeartbeatDto::$timestamp` ahead of the C.3 heartbeat handler.

### Removed
- `migrations/001_placeholder.sql` — superseded by the real migrations.

### Fixed
- **My Servers "Last seen" stuck on "never".** `ServerInfoHandler`'s two SELECTs
  returned `last_seen_at` as a MySQL DATETIME string, but `rowToDto()` only mapped
  it when numeric, so `lastSeenAt` was always null. The column is now returned as
  `UNIX_TIMESTAMP(s.last_seen_at)` so the existing `is_numeric` → `(int)` path
  populates `lastSeenAt`.
- **My Servers "Libraries" stuck on "--".** The per-server library count cached in
  `server_libraries` was never surfaced. Both `ServerInfoHandler` SELECTs now
  include a `COUNT(*)` subquery over `server_libraries`, and `rowToDto()` maps it
  to the new optional `ServerInfoDto.libraryCount` (phlix-shared 0.10.1).
- **Dashboard "active relays" growing without bound (~9718 with one server).**
  `RelaySessionManager::registerServer()` inserted a new `relay_sessions` row on
  every (re)connect without ever closing the prior open session, and
  `closeSession()` is not always reached (worker restart, dropped connection), so
  open rows accumulated. `registerServer()` now supersedes any prior open session
  for the server before inserting (`close_reason = 'superseded'`), and a new
  `RelaySessionManager::reapStaleSessions()` closes open sessions with no recent
  frame activity (`close_reason = 'stale'`), wired into `IdleReaper::tick()` (runs
  every 60s on the single relay worker), so the count converges on the number of
  connected servers.

### Changed
- Bumped `detain/phlix-shared` constraint to `^0.10.1` (adds optional
  `ServerInfoDto.libraryCount`).

## [0.1.0] — 2026-05-17

### Added
- Initial scaffolding: Workerman 5 HTTP application, PSR-11 container (PHP-DI 7), structured logger (Monolog 3), `/health` endpoint.
- Composer dependency on `detain/phlix-shared:^0.2` consumed via Composer VCS repository (Packagist publication deferred to v1.0).
- 5-check CI workflow (composer-validate, phpcs PSR-12, phpstan 2.x level 9, psalm v5, security audit) + phpunit.
- `migrations/` directory with placeholder; real schema lands in B.6.
- `docs/reference/env-vars.md` listing every `HUB_*` env var.
- `docs/dev/architecture-hub.md` placeholder pointing at the cross-repo design docs in `detain/phlix`.

### Notes
- DB schema and migrations land in B.6. Signup/login MVP lands in B.7.
