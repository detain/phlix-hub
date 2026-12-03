# Admin mounts and the `/me` carve-out (law)

S-hub-edge-23 (finding phlix-hub-edge-027). The hub's canonical mount for
admin-only HTTP APIs is `/api/v1/admin/*`. Four admin surfaces instead live
under `/api/v1/me/*` — admin routes wearing a member prefix. This page is the
adjudication: the mounts **stay**, and the law below makes "why does an admin
API sit under `/me`" answerable without reading the middleware chains.

## The carve-out family

Every route here is gated `AuthMiddleware + AdminMiddleware` — the exact chain
the `/api/v1/admin/*` routes run. The hub's standard `auth.not_admin` 403 frame
answers a member caller on all of them.

| Carve-out surface | Controller | Canonical `/api/v1/admin/*` twin |
|---|---|---|
| `GET/PUT /api/v1/me/hub-settings` | `HubSettingsController` | `/api/v1/admin/settings` (mirror of the same controller) |
| `GET /api/v1/me/audit-logs` | `AuditLogController` | none — `/app/admin/audit-logs` is the SPA page, not JSON |
| `GET /api/v1/me/logs{,/tail,/tail-all}` | `LogController` | `/api/v1/admin/logs{,/tail,/tail-all}` (mirror) |
| `/api/v1/me/federation/*` (13 templates, 17 routes) | `FederationController` | none |

Two laws, both pinned rather than prose:

1. **The `/me/` prefix carries no authorization meaning.** These are admin
   routes. `tests/Unit/Http/RouteRegistration/RouteManifest.php` pins each one
   as `GATE_ADMIN` (the hand-written golden, S174), `RegistrarAuthGateTest`
   dispatches the real 401/403 arms, and `openapi.yaml`'s
   `x-phlix-middleware` is bijection-pinned to the router's actual chain by
   `OpenApiSpecMatchesRouterTest` (S66). New readers: trust the gate, not the
   prefix — `/api/v1/me/*` is member scope EXCEPT for the four surfaces in the
   table above.
2. **Mirrors are additive and originals never move silently.** The shared
   `@phlix/ui` admin console calls the canonical paths
   (`AdminSettingsApi` → `/api/v1/admin/settings`, `AdminLogsApi` →
   `/api/v1/admin/logs*`); the hub serves them by mounting the SAME
   controller under both paths (`registerAdminSettingsRoutes()`,
   `registerAdminLogRoutes()` in `src/Application.php`). The `/me/*`
   originals stay live — no redirect, no deprecation window — so every
   consumer that cites a historical path keeps working (zero-404 rule).

## Why the federation and audit-log originals cannot simply move

The committed hub SPA bundle under `public/assets/app/` fetches the carve-out
literals at runtime, compiled in:

- `assets/index-*.js` contains 13 `/api/v1/me/federation` fetch literals which
  cover all 17 routes (parameterized paths concatenate onto the prefixed
  forms — the vendored `@phlix/ui` `FederationPage` / `FederationSharesPage`
  call them, and they have no `/admin` twin);
- `assets/AuditLogsPage-*.js` fetches `/api/v1/me/audit-logs`.

The `spa-bundle` CI job (S253, `.github/workflows/ci.yml`) rebuilds the bundle
from `web-ui/` and byte-matches it against the committed tree, and the
`web-ui/` sources of those pages are `@phlix/ui` files owned by the ui
repository. A hub-side path edit would therefore either redden the S253 gate
or ship a hub whose own federation page 404s — which is exactly why
S-hub-edge-23 takes the document-the-carve-out arm over the relocate arm.
(For settings and logs the bundle already speaks the canonical paths — the
mirrors above absorbed those fetches.)

## What a relocation must carry (preconditions for a future move arm)

Relocating any remaining carve-out surface to `/api/v1/admin/*` is a four-part
atomic change, not a path edit:

1. `src/Application.php` — the registrar moves (or a mirror is added first);
2. `openapi.yaml` — the path bijection (S66) must land in the same commit;
3. `tests/Unit/Http/RouteRegistration/RouteManifest.php` — the hand-written
   golden (S174) reddens on any production path removal;
4. the committed bundle — `@phlix/ui` must learn the new paths first, then a
   rebuilt `public/assets/app/` (and `web-ui/` re-vendor) ships in the same
   wave, with old-path continuity (live alias or an ordered ship where the
   bundle lands before the router drops the original).

That chain crosses the ui/hub repo boundary and the SPA ownership wave, so it
is a coordinated release move, not a per-step decision. Until one lands, the
table above is the API contract.

## New surfaces

Every NEW admin-only route mounts under `/api/v1/admin/*`. The carve-out is
frozen at the four surfaces in the table — do not extend it, and do not read
`/me` as "member-scoped" while auditing gates. The registrar docblocks in
`src/Application.php` (`registerLogRoutes()`, `registerFederationRoutes()`)
carry the same law at the mount sites.
