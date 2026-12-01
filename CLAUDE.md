# CLAUDE.md — phlix-hub

Multi-server cloud directory + reverse-tunnel relay for Phlix media servers. This repo is **not** the media server — keep scanning/transcoding/FFmpeg/HLS/DLNA out. PHP 8.3 on Workerman 5.1 + Swoole coroutines.

## Commands

```bash
composer install                              # deps
php start.php start                           # HTTP :8800 + relay :8802/:8803 + SyncPlay :8804 + federation :8805
php bin/phlix migrate                         # apply migrations/*.sql
php bin/phlix smoke:jwt                        # JwtHandler<->JwtClaims roundtrip
php bin/phlix oauth:client:register             # OAuth client admin (also oauth:client:list / oauth:client:disable)
./vendor/bin/phpunit                           # tests — PHPUnit 12.5 (see composer.json); testsuites Unit, Integration, E2E
./vendor/bin/phpstan analyze --no-progress     # level 9, no baseline
./vendor/bin/psalm --no-progress               # psalm.xml: src+scripts @ errorLevel 1, no baseline (S444)
./vendor/bin/psalm --no-progress --config=psalm-tests.xml  # psalm-tests.xml: tests/ @ measured errorLevel 5
php scripts/assert-phpcs-corpus.php            # S299: PSR-12 over src+scripts+tests, with an asserted file count
```

SPA: `cd web-ui && NPM_CONFIG_USERCONFIG=/dev/null npm ci && npm run build` → emits to `public/assets/app/` (read via `src/Http/ViteAssets.php`).

Container + provisioning (outside Workerman):

```bash
./scripts/docker-boot-smoke.sh phlix-hub-boot:local   # builds the image, boots it vs throwaway MySQL, probes /health + relay binds (the CI docker gate; no compose file exists)
bash scripts/install.sh                        # provision PHP deps + system prerequisites
php scripts/run-migrations.php                 # standalone CLI migration runner
```

CI mirrors the local gates:

```bash
ls .github/workflows/                          # CI: ci.yml runs TWELVE jobs (enumerated under "CI gates" below) + docker.yml container gates
php scripts/assert-required-extensions.php     # S258: every security-path extension is loaded
php scripts/assert-coverage-report.php coverage.xml   # S316: the coverage artifact measured something
php scripts/assert-mcp-e2e-ran.php junit-mcp.xml      # S329: the real MCP client SSE cases actually ran
npx --yes @redocly/cli lint openapi.yaml       # HTTP surface description (config in redocly.yaml)
```

## CI gates

`.github/workflows/ci.yml` is the SSOT and runs **twelve jobs** (an earlier brief called this "six gates"; that list was never the real contract): `composer-validate` (`composer validate --strict --no-check-publish` + a tracked-private-key scan) · `openapi` (`npx --yes @redocly/cli@2.30.5 lint openapi.yaml`) · `snapshot-currency` (`php scripts/check-route-snapshot-currency.php ../phlix-server` — S332/S492 drift tripwire on the vendored server route manifest) · `phpcs` (S258 extension assert + `php scripts/assert-phpcs-corpus.php`, S299) · `phpstan` (`./vendor/bin/phpstan analyze --no-progress`) · `psalm` (`psalm.xml` + `psalm-tests.xml`, S444) · `phpunit` (`scripts/parallel/run-parallel-tests.php` over Unit+Integration, `assert-integration-tests-ran.php`, S316 coverage assert) · `composer-audit` (`php scripts/security-audit-check.php`) · `mcp-e2e` (`--testsuite E2E` + `php scripts/assert-mcp-e2e-ran.php junit-mcp.xml`, S329) · `cross-repo-paths` (`php scripts/assert-cross-repo-hub-paths.php ../phlix-server`, S204) · `ui-pin-skew` (`php scripts/report-ui-pin-skew.php` against live consumer pins + tag ladders, S181 — CI-only: it fetches the other repos) · `spa-bundle` (S253 — a fresh `web-ui` build must byte-match the committed `public/assets/app/`). `docker.yml` adds the container gates (`docker-boot-gate`, `docker-build`).

## Architecture

**Entry**: `start.php` (sets Swoole event loop) → `src/Application.php` (`boot()` registers routes + workers). **Container**: PHP-DI 7 `src/Common/Container/ContainerFactory.php` — register via `ServiceProviderInterface`, never `set()`.

**HTTP** (`src/Http/`): `Request.php` · `Response.php` · `BodylessResponse.php` · `Router.php` (regex `{id}` params) · `ConnectionResponseSink.php` (chunked relay→HTTP streaming with the per-user throttle) · controllers in `Http/Controllers/` · middleware `AuthMiddleware`/`AdminMiddleware`/`EnrollmentJwtMiddleware`/`HubProtocolMiddleware`/`OAuthResourceMiddleware`/`AlexaSignatureMiddleware`. Per-request user id travels on `Request::$userId` (hydrated by the auth middlewares) — no cross-request state.

**Domain** (`src/Hub/`): claim/enroll/heartbeat/relay/sharing handlers + `EnrollmentJwtService` (Ed25519), `Ed25519KeyManager`, `RelaySessionManager` (per-user `throttle_bps`), `DnsAliasManager`, `TlsCertificateManager`, DTOs (`LibraryShare`, `InviteLink`, `SharedLibraryDto`). **Relay** (`src/Relay/`): `RelayWorker` (:8802 servers) · `ClientRelayWorker` (:8803 clients) · `Tunnel`/`TunnelManager` · `RelayProxyManager`/`RelayProxyBridge`/`IdleReaper` · `ClientConnection` · `TokenBucket` (per-user byte-rate throttle) · `Frame{Encoder,Decoder}`. **Federation** (`src/Federation/` + `Relay/FederationWorker` :8805). **SyncPlay** (`src/SyncPlay/`): `SyncPlayRelayWorker` (:8804) · `PendingCommandDispatcher`/`ChannelPendingCommandPusher`/`PendingCommandProtocol`. **Auth** (`src/Auth/`): `AuthManager` · `JwtHandler` (HS256) · `UserRepository` · `RateLimitException` (429).

**MCP** (`src/Mcp/`): `McpController` serves JSON-RPC on `POST /mcp` and SSE on `GET /mcp`; `McpToolRegistry` + `Mcp/Tools/` (`ListServersTool`, `SearchMediaTool`, `PlaybackControlTool`, …); PAT auth via `McpTokenService` (`/api/v1/me/mcp-tokens`, migration `044_mcp_tokens`, sha256 `token_hash`) and `McpScopes`. **OAuth** (`src/OAuth/`): the shared authorization server — `OAuthClientRegistry`, `AuthorizationCodeService`, `Pkce` (**S256 only**), `ConsentScreen`/`ConsentTicketService`, `OAuthTokenService`, `OAuthScopes` (`profile:read` + every `McpScopes` value), migration `045_oauth_authorization_server`; `/oauth/authorize` + `/oauth/token`, resource surface `/oauth/userinfo` behind `OAuthResourceMiddleware`. **Alexa** (`src/Alexa/`): `AlexaSkillController` behind `AlexaSignatureMiddleware` (`ChainVerification`, `CurlCertChainFetcher`), `AlexaMediaGateway`/`AlexaSpeech`/`AlexaPhrases`. **Updates** (`src/Hub/Updates/`): `CoreUpdateCheckWorker`/`CoreUpdateCheckService` (`config/updates.php`). **CLI** (`src/Console/Commands/`) behind `bin/phlix`.

**DB**: `src/Common/Database/` — `PhlixMySQLConnection`, `ConnectionPool`, `PooledMySQLConnection`, `MigrationRunner`. **Rate limiting** (`src/Common/RateLimit/`): per-surface `RateLimiter` + shared DB-backed `DbRateLimiter` (login), `RateLimitProfiles`; IP-keyed surfaces resolve the real client address through `src/Common/Http/TrustedProxyResolver.php` (`TRUSTED_PROXIES`). **Relay metrics** (`src/Stats/Metrics/`): `MetricsRegistry`/`MetricsCollector`/`MetricsFlushService`. Logging: `src/Common/Logger/LoggerFactory::get(LogChannels::*)`. **Web UI**: the `/app` Vue SPA (`@phlix/hub-web-ui` consuming `@phlix/ui`, built to `public/assets/app/`, shell served via `src/Http/ViteAssets.php`) is the **only** UI. The legacy Smarty stack (`src/Common/WebPortal/PageRenderer.php`, `PageController`, `CsrfMiddleware`, `public/templates/`, `public/assets/js|css/`) and the `smarty/smarty` dependency were **removed**; legacy page paths 302-redirect to `/app` in `src/Application.php`.

**Ops & tooling**: `docker/` holds `docker-entrypoint.sh` and `php.ini` for the container image (the image boots the Workerman daemon directly — the old `nginx.conf`/`supervisord.conf` were dead weight and deleted); `scripts/` holds `install.sh` (provisioning), `run-migrations.php` (standalone migrator outside the app loop), `add-headers.php` (idempotent file-level `@copyright`/`@license` docblocks) and the CI gate scripts (`assert-*.php`, `security-audit-check.php`, `docker-boot-smoke.sh`, `mcp-e2e-seed.php`); `.github/workflows/` runs the twelve `ci.yml` gates enumerated under "CI gates" above plus the `docker.yml` container gates. Agent context lives in `.opencode/` (`memory`, `skills`, `package.json`) and `.remember/`.

**Config**: `config/{server,database,logger,auth,updates}.php`. **API description**: `openapi.yaml` (linted with `redocly.yaml`) covers the `:8800` HTTP surface; `docs/websockets.md` covers the `:8802`/`:8803`/`:8804`/`:8805` WebSocket surfaces. **Shared types**: cross-repo DTOs live in the `Phlix\Shared\*` namespace (the shared composer package) — do not duplicate.

## Conventions

- `declare(strict_types=1);` top of every file; PSR-4 `Phlix\Hub\`→`src/`, `Phlix\Hub\Tests\`→`tests/`.
- DB: only `Workerman\MySQL\Connection`, **named `:param` placeholders** (positional `?` breaks `bindMore()`). No PDO/mysqli. See `src/Common/Database/MigrationRunner.php`.
- Controllers return `(new Response())->json([...])` with `error`/`code`; gate on `$request->userId`, 401 `auth.required`.
- IDs: 8-4-4-4-12 hex UUID helper; tables use `CHAR(36)` PK.
- PHPStan 9 + Psalm 1 green, no baselines; PHPDoc on public API.
- Bump `src/Version.php` with the git tag and `CHANGELOG.md`.

@./AGENTS.md

<!-- caliber:managed:pre-commit -->
## Caliber pre-commit sync

**IMPORTANT:** Before every git commit, you MUST ensure Caliber syncs agent configs with the latest code changes.

First, check if the pre-commit hook is already installed:
```bash
grep -q "caliber" .git/hooks/pre-commit 2>/dev/null && echo "hook-active" || echo "no-hook"
```

- If **hook-active**: the hook handles sync automatically — just commit normally. Tell the user: "Caliber will sync your agent configs automatically via the pre-commit hook."
- If **no-hook**: run Caliber manually before committing:
  1. Tell the user: "Caliber: Syncing agent configs with your latest changes..."
  2. Run: `caliber refresh && git add CALIBER_LEARNINGS.md CLAUDE.md .claude/ AGENTS.md .agents/ .opencode/ 2>/dev/null`
  3. After it completes, briefly tell the user what Caliber updated. Then proceed with the commit.

**Valid `caliber refresh` options:** `--quiet` (suppress output) and `--dry-run` (preview without writing). Do not pass any other flags — options like `--auto-approve`, `--debug`, or `--force` do not exist and will cause errors.

**`caliber config`** takes no flags — it runs an interactive provider setup. Do not pass `--provider`, `--api-key`, or `--endpoint`.

If `caliber` is not found, tell the user: "This project uses Caliber for agent config sync. Run /setup-caliber to get set up."
<!-- /caliber:managed:pre-commit -->

<!-- caliber:managed:learnings -->
## Session Learnings

Read `CALIBER_LEARNINGS.md` for patterns and anti-patterns learned from previous sessions.
These are auto-extracted from real tool usage — treat them as project-specific rules.
<!-- /caliber:managed:learnings -->

<!-- caliber:managed:model-config -->
## Model Configuration

Recommended default: `claude-sonnet-4-6` with high effort (stronger reasoning; higher cost and latency than smaller models).
Smaller/faster models trade quality for speed and cost — pick what fits the task.
Pin your choice (`/model` in Claude Code, or `CALIBER_MODEL` when using Caliber with an API provider) so upstream default changes do not silently change behavior.

<!-- /caliber:managed:model-config -->

<!-- caliber:managed:sync -->
## Context Sync

This project uses [Caliber](https://github.com/caliber-ai-org/ai-setup) to keep AI agent configs in sync across Claude Code, Cursor, Copilot, and Codex.
Configs update automatically before each commit via `caliber refresh`.
If the pre-commit hook is not set up, run `/setup-caliber` to configure everything automatically.
<!-- /caliber:managed:sync -->
