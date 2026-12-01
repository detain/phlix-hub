# AGENTS.md — detain/phlix-hub

Agent brief for `phlix-hub`: the multi-server cloud directory + reverse-tunnel relay. It is **not** the media server — keep library scanning, transcoding, FFmpeg, HLS, DLNA, and Live TV out of this repo. PHP 8.3 on Workerman 5.1 + Swoole coroutines.

## Commands

```bash
php start.php start            # HTTP :8800, relay :8802 (servers) / :8803 (clients), SyncPlay :8804, federation :8805
php bin/phlix migrate          # apply migrations/*.sql via MigrationRunner
php bin/phlix oauth:client:register            # OAuth client admin (also oauth:client:list / oauth:client:disable)
./vendor/bin/phpunit           # PHPUnit 12.5 (see composer.json) — testsuites Unit, Integration, E2E
./vendor/bin/phpstan analyze --no-progress   # level 9, no baseline
./vendor/bin/psalm --no-progress             # psalm.xml: src+scripts @ errorLevel 1 (no baseline)
./vendor/bin/psalm --no-progress --config=psalm-tests.xml  # psalm-tests.xml: tests/ @ measured errorLevel 5 (S444 split)
php scripts/assert-phpcs-corpus.php            # S299: PSR-12 over src+scripts+tests, with an asserted file count
composer validate --strict
php scripts/security-audit-check.php          # S246: audits runtime AND require-dev, prints the corpus
cd web-ui && NPM_CONFIG_USERCONFIG=/dev/null npm ci && npm run build   # Vite SPA -> public/assets/app/ (matches SPA Bundle CI gate)
```

Container, provisioning, and CI:

```bash
./scripts/docker-boot-smoke.sh phlix-hub-boot:local   # builds the image, boots it vs throwaway MySQL, probes /health + relay binds (the CI docker gate; no compose file exists)
bash scripts/install.sh            # provision PHP deps + system prerequisites
php scripts/run-migrations.php     # standalone CLI migration runner
ls .github/workflows/              # CI: ci.yml runs TWELVE jobs (enumerated under "CI gates" below) + docker.yml container gates
php scripts/assert-required-extensions.php            # S258: every security-path extension is loaded
php scripts/assert-coverage-report.php coverage.xml   # S316: the coverage artifact measured something
php scripts/assert-mcp-e2e-ran.php junit-mcp.xml      # S329: the real MCP client SSE cases actually ran
npx --yes @redocly/cli lint openapi.yaml              # HTTP surface description (config in redocly.yaml)
```

## CI gates

`.github/workflows/ci.yml` is the SSOT and runs **twelve jobs** (an earlier brief called this "six gates"; that list was never the real contract): `composer-validate` (`composer validate --strict --no-check-publish` + a tracked-private-key scan) · `openapi` (`npx --yes @redocly/cli@2.30.5 lint openapi.yaml`) · `snapshot-currency` (`php scripts/check-route-snapshot-currency.php ../phlix-server` — S332/S492 drift tripwire on the vendored server route manifest) · `phpcs` (S258 extension assert + `php scripts/assert-phpcs-corpus.php`, S299) · `phpstan` (`./vendor/bin/phpstan analyze --no-progress`) · `psalm` (`psalm.xml` + `psalm-tests.xml`, S444) · `phpunit` (`scripts/parallel/run-parallel-tests.php` over Unit+Integration, `assert-integration-tests-ran.php`, S316 coverage assert) · `composer-audit` (`php scripts/security-audit-check.php`) · `mcp-e2e` (`--testsuite E2E` + `php scripts/assert-mcp-e2e-ran.php junit-mcp.xml`, S329) · `cross-repo-paths` (`php scripts/assert-cross-repo-hub-paths.php ../phlix-server`, S204) · `ui-pin-skew` (`php scripts/report-ui-pin-skew.php` against live consumer pins + tag ladders, S181 — CI-only: it fetches the other repos) · `spa-bundle` (S253 — a fresh `web-ui` build must byte-match the committed `public/assets/app/`). `docker.yml` adds the container gates (`docker-boot-gate`, `docker-build`).

## Architecture

**Entry** `start.php` → `src/Application.php` boots routes + Workerman workers. **Container** PHP-DI 7 `src/Common/Container/ContainerFactory.php` — register services via `ServiceProviderInterface`, never `set()`.

- `src/Http/` — `Request.php` · `Response.php` · `BodylessResponse.php` · `Router.php` (regex `{id}` params) · `ConnectionResponseSink.php` (chunked relay→HTTP streaming, per-user throttle) · `Controllers/` · `Middleware/` (`AuthMiddleware`, `AdminMiddleware`, `EnrollmentJwtMiddleware`, `HubProtocolMiddleware`, `OAuthResourceMiddleware`, `AlexaSignatureMiddleware`).
- `src/Hub/` — claim/heartbeat/renew/deregister/sharing handlers, `EnrollmentJwtService`+`Ed25519KeyManager`, `RelaySessionManager` (per-user `throttle_bps`), `DnsAliasManager`, `TlsCertificateManager`, DTOs.
- `src/Relay/` — `RelayWorker` (:8802), `ClientRelayWorker` (:8803), `FederationWorker` (:8805), `Tunnel`/`TunnelManager`, `TokenBucket` (per-user byte-rate throttle), `Frame{Encoder,Decoder}`. `src/SyncPlay/` — `SyncPlayRelayWorker` (:8804) + `PendingCommandDispatcher`/`PendingCommandProtocol`.
- `src/Mcp/` — `McpToolRegistry` + `Tools/` behind `POST /mcp` (JSON-RPC) and `GET /mcp` (SSE), PAT auth via `McpTokenService` (migration `044_mcp_tokens`) and `McpScopes`. `src/OAuth/` — the shared authorization server: `OAuthClientRegistry`, `AuthorizationCodeService`, `Pkce` (**S256 only**), `ConsentTicketService`, `OAuthTokenService`, `OAuthScopes` = `profile:read` + every `McpScopes` value (migration `045_oauth_authorization_server`). `src/Alexa/` — skill envelope, `ChainVerification` signature chain, `AlexaMediaGateway`. `src/Hub/Updates/` — `CoreUpdateCheckWorker` (`config/updates.php`). `src/Console/Commands/` — `bin/phlix` commands.
- `src/Federation/`, `src/Auth/` (`AuthManager`, `JwtHandler` HS256, `UserRepository`), `src/Common/{Database,Http,Logger,RateLimit}/` (`Common/Http/TrustedProxyResolver.php` resolves the real client IP via `TRUSTED_PROXIES` for IP-keyed limiters), `src/Health/`.
- `config/{server,database,logger,auth,updates}.php` · `migrations/` · `openapi.yaml` + `redocly.yaml` (HTTP surface) · `docs/websockets.md` (the `:8802`/`:8803`/`:8804`/`:8805` surfaces) · `web-ui/` (`@phlix/hub-web-ui` consuming `@phlix/ui`, built to `public/assets/app/`) · `tests/` mirror src (`tests/E2E/Mcp/` drives the real `@modelcontextprotocol/sdk` client). **The legacy Smarty page UI was removed** (`smarty/smarty` dropped, no `public/templates/` or `public/assets/js/`); the `/app` Vue SPA is the only UI and legacy page paths 302-redirect to it.
- `docker/` (`docker-entrypoint.sh`, `php.ini` — container image; the image boots the Workerman daemon directly, the old `nginx.conf`/`supervisord.conf` were dead weight and deleted) · `scripts/` (`install.sh` provisioning, `run-migrations.php` standalone migrator, `add-headers.php` file-level `@copyright`/`@license` docblocks, `assert-*.php` CI gates, `mcp-e2e-seed.php`, `docker-boot-smoke.sh`) · `.github/workflows/` (CI gates) · `.opencode/` (`memory`, `skills`, `package.json`) + `.remember/` (cross-session agent context).

## Conventions

- `declare(strict_types=1);` everywhere; PSR-4 `Phlix\Hub\`→`src/`, `Phlix\Hub\Tests\`→`tests/`.
- **DB**: only `Workerman\MySQL\Connection` with named `:param` placeholders (positional `?` breaks `bindMore()`); no PDO/mysqli; no string interpolation. Example: `src/Common/Database/MigrationRunner.php`.
- **Logging**: `LoggerFactory::get(LogChannels::*)` (`src/Common/Logger/LogChannels.php`).
- **Controllers**: `final`, return `Response->json([...'error','code'])`, gate on `$request->userId` (401 `auth.required`), map handler exception codes to HTTP.
- **Migrations**: `-- migration: NNN_name` header, `CREATE TABLE IF NOT EXISTS`, `ENGINE=InnoDB` utf8mb4, `CHAR(36)` PK — enforced by `tests/Unit/Migrations/MigrationFileTest.php`. Column/index DDL must be **plain** (`ADD COLUMN …`, `CREATE INDEX …`); **never** write `IF [NOT] EXISTS` on a column/index/key — that is MariaDB-only and the MySQL 8 deploy target rejects it (1064). Idempotency comes from the `MigrationRunner` tracking table (each file applied once), not from `IF NOT EXISTS` guards. Editing an already-applied file changes its stored `checksum` (migration `041_migrations_checksum`) and the runner warns + re-applies it, so keep DDL re-run-safe.
- **Shared types**: cross-repo DTOs live in the `Phlix\Shared\*` namespace (the shared composer package); do not duplicate.
- PHPStan 9 + Psalm 1 green, **no baselines**; PHPDoc on public API.

## Before committing

`composer install` clean → `phpunit` green → `phpstan` green → `phpcs` clean → `psalm` clean → `composer validate --strict` → `php scripts/security-audit-check.php` green → `npx --yes @redocly/cli lint openapi.yaml` clean → `php scripts/check-route-snapshot-currency.php ../phlix-server` and `php scripts/assert-cross-repo-hub-paths.php ../phlix-server` green (each needs a depth-1 clone of phlix-server at `../phlix-server`) → if anything under `web-ui/` changed: rebuild the SPA (`cd web-ui && NPM_CONFIG_USERCONFIG=/dev/null npm ci && npm run build`) and assert `git diff --exit-code -- public/assets/app/` (the S253 gate: the committed bundle must equal a fresh build). Fix code, never add a baseline.

⚠ **Never audit with a development-dependency exclusion.** That flag hid CVE-2026-67434 (HIGH) in `squizlabs/php_codesniffer` from CI for as long as the advisory existed — the job reported SUCCESS against a vulnerable lock. `scripts/security-audit-check.php` audits the whole lock, labels each finding `[require]`/`[require-dev]`, and prints the number of packages it examined. An advisory that genuinely cannot be actioned goes under `config.audit.ignore` in `composer.json` with a written reason, where the gate reports it as IGNORED — there is no baseline file.

## Versioning

SemVer. Bump `Phlix\Hub\Version::VERSION` in lockstep with the git tag and the `CHANGELOG.md` heading. `tests/Unit/VersionLockstepGuardTest.php` pins the `VERSION` constant, the root `VERSION` marker file, and the newest released CHANGELOG heading to one value. Tag ritual (drift measured 2026-12-02): the sole release tag `v1.0.0` (c3450faa-era) carries `Version::VERSION = '0.1.0'` and the 0.2.0/0.4.0/0.5.0 releases were never tagged — cut the tag at the next release in the same ritual as the version+heading bump; reconciling the v1.0.0-vs-0.x series naming stays an owner call, never a fix-lane tag move.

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
  2. Run: `caliber refresh && git add CLAUDE.md .claude/ .cursor/ .cursorrules .github/copilot-instructions.md .github/instructions/ AGENTS.md CALIBER_LEARNINGS.md .agents/ .opencode/ 2>/dev/null`
  3. After it completes, briefly tell the user what Caliber updated. Then proceed with the commit.

**Valid `caliber refresh` options:** `--quiet` (suppress output) and `--dry-run` (preview without writing). Do not pass any other flags — options like `--auto-approve`, `--debug`, or `--force` do not exist and will cause errors.

**`caliber config`** takes no flags — it runs an interactive provider setup. Do not pass `--provider`, `--api-key`, or `--endpoint`.

If `caliber` is not found, read `.agents/skills/setup-caliber/SKILL.md` and follow its instructions to install Caliber.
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
If the pre-commit hook is not set up, read `.agents/skills/setup-caliber/SKILL.md` and follow the setup instructions.
<!-- /caliber:managed:sync -->
