# Upstream-gated changes — phlix-hub

> **What this file is.** The register of fixes and features that belong to a vendored
> upstream dependency (so far: `@phlix/ui`) rather than to hub code. The surfaces they
> cite live in `web-ui/node_modules/` — read-only vendored copies whose hand-editing is
> forbidden (the same rule `docs/ui-asset-rebuild.md` enforces for `public/assets/app/`:
> the bundle and its inputs change only through an upstream release + re-pin + rebuild).
> Each row records the upstream issue we filed, why the change cannot happen in this
> repo, and the hub-side ceremony that lands when the upstream release arrives. This is
> *not* a hub TODO list — every row here is, by construction, not hub work.

## Register

### 1. TMDB title-search picker in the request form

- **Finding:** `phlix-hub-once-004` (high) — recorded by review; hub execution step `S-hub-once-19`.
- **Upstream issue:** [detain/phlix-ui#431](https://github.com/detain/phlix-ui/issues/431) —
  *RequestsPage: offer a TMDB title-search picker (request form demands a raw numeric TMDB ID)*.
- **Surface (upstream):** `src/pages/RequestsPage.vue`, the request-submission form
  (~:380-385): a bare `Input type=number` for the TMDB ID ("e.g. 550").
- **Why it is blocked on upstream:** `POST /api/v1/me/requests` validates `tmdb_id`
  as a positive integer and answers `400 invalid_tmdb_id` otherwise
  (`src/Http/Controllers/RequestController.php:96-100`), so the picker fix must ship in
  `@phlix/ui`; editing the vendored copy in `web-ui/node_modules/` is not allowed and
  would be discarded by the next `npm ci` anyway. The TMDB search capability exists
  server-side (`phlix-server` `src/Media/Metadata/TmdbProvider.php` `search()` /
  `searchTv()`) but no HTTP route currently surfaces it for a title picker — the issue
  spells that out for the host-side follow-on.
- **Hub ceremony when unblocked:** in one change, re-pin `web-ui/package.json` to the
  new `@phlix/ui` release **tag-form** (the CI ui-pin-skew / S181 job reddens any
  consumer push while a newer-latest tag exists, and pins must be tag-form), rebuild the
  committed `/app` SPA bundle per `docs/ui-asset-rebuild.md`, and verify the skew job is
  green. Order it after the in-flight steps that own `web-ui/` +
  `public/assets/app/` rebuild surfaces so one lane owns those surfaces at a time.
- **State:** upstream issue filed (2026-12-01); hub doc note present (this file).
  Nothing else is observable hub-side until upstream releases.

## Duties

- Re-check open rows periodically (`gh issue view <n> -R detain/phlix-ui`); when an
  issue gains a release, schedule the hub ceremony above as its own step and remove the
  row's "blocked" state — keeping the row until the re-pin commit lands, then deleting it.
- New rows: one section per upstream issue, same field list, oldest first.
