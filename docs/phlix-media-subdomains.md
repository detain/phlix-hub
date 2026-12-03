# The `phlix.media` wildcard-subdomain plane — adjudicated posture

Status: **ADJUDICATED (delete/demote) — landed 2026-12-04 by S-hub-once-11**
(findings phlix-hub-once-022 / -030 / -062; recorded as the owner-level
decision phlix-hub-tunnel-055). Supersedes the "finish-or-remove — decision
owed" annotations that the `RelayRouter` / `SubdomainController` class headers
used to carry.

## What the plane is

The hub can allocate a public alias `«8-hex-label».phlix.media` for an
enrolled server. Allocation and revocation are **live, routed, and consumed**:

- `POST /api/v1/servers/{id}/subdomain` and
  `DELETE /api/v1/servers/{id}/subdomain` (auth-gated, owned-server only) —
  the **sole consumer is `phlix-server`'s `Phlix\Hub\SubdomainClient`**, which
  stores the allocation locally (`hub-subdomain.json`) and revokes on unlink.
- `DnsAliasManager::allocateSubdomain()` writes the DB row (UNIQUE-keyed since
  migration `059_servers_subdomain_unique`) **and** a placeholder `A` record
  (`0.0.0.0`) plus SOA refresh into a static zone file via `StaticZoneManager`.
- `ServerDetailController` renders the allocated FQDN and a read-only
  `tls_status` block (`provisioned`, `cert_path`, `key_path`, `needs_renewal`,
  `expiry_days_remaining`) from `TlsCertificateManager`.

## What "live" does NOT mean (manual DNS + manual TLS)

The hub **does not serve traffic for `«sub».phlix.media`** and **never issues
certificates**. The names are advisory until the operator completes both
out-of-band legs:

1. **DNS.** The zone files under `dns_zone_dir` (env `HUB_DNS_ZONE_DIR`,
   default `/home/phlix/data/dns/zones`) get `0.0.0.0` placeholder A records —
   intentionally inert. Publishing the zone to the authoritative servers for
   `phlix.media` is an operator action (see `scripts/install.sh` notes); the
   record must be re-pointed at the real origin host the alias should reach.
2. **TLS.** Certificates are operator-installed:
   `tls_certs_dir` (env `HUB_TLS_CERTS_DIR`, default `/home/phlix/data/tls`)
   must contain `{sub}.phlix.media/fullchain.pem` + `privkey.pem`. The hub
   only *reads* those files for status surfaces; allocation responses report
   empty `tls_cert_path`/`tls_key_path` until they exist.

`DnsAliasManager::DOMAIN` (`phlix.media`) is a **frozen constant** — the
allocation plane derives its FQDNs from it. The config key `public_domain`
(env `HUB_PUBLIC_DOMAIN`) is a *display-domain* knob only; it no longer feeds
any relay-URL builder.

## What was removed (the dead consuming half)

Nothing in the build ever resolved an incoming request *by* subdomain or
*provisioned* a certificate; the halves below had zero live callers and were
deleted rather than left advertised:

- `Phlix\Hub\Hub\RelayRouter` (whole class: `routeBySubdomain()`,
  `extractSubdomain()`, `getRelaySession()`) + its DI factory.
- `DnsAliasManager::resolve()` and `DnsAliasManager::refreshCertificate()`.
- `TlsCertificateManager::provisionCertificate()` (a documented always-throw
  stub), `getAcmeEmail()`, and the `acme_email` config read — the class is now
  read-side only. No `acme_email` config key exists or is read.
- `SubdomainController::refreshCertificate()` — never routed; its docblock
  advertised `POST …/refresh-cert`, which no router ever registered.
- `GET /api/v1/me/servers/{id}/access-info` (`ServerManageController::
  accessInfo()` + `bestDirectUrl()`/`buildRelayUrl()`), its router
  registration, its `openapi.yaml` path, its `RouteManifest` entry and its
  README route-table row. `buildRelayUrl()` handed out
  `https://{sub}.phlix.media` URLs the hub cannot serve — part of the same lie.

**Wire-contract note:** no error code was added or revived by this removal.
The registry code `tls.acme_not_implemented` stays registered in
`@phlix/contracts` (frozen registry; the hub's openapi error-code *enum* is a
registry mirror and keeps the entry by contract), but the hub no longer
emits it anywhere — its sole emitter was the unrouted 501 handler above.

## Finish-branch law (if the plane is ever completed)

The removed consuming half must **not** be re-wired piecemeal. Per the
origin-containment law in [`websockets.md`](websockets.md) (M2 banner,
S-tunnel-36), completion requires landing **together**:

1. real certificate provisioning (or a validated install pipeline),
2. Host-based routing of `«sub».phlix.media` requests into the relay,
3. origin-splitting response headers so cross-origin alias traffic cannot
   ride the hub's primary-origin surfaces.

An access-info rebuild is admissible only as its own step with a real
`web-ui` consumer (the affordance half that made it dead here).

## Consumer/config cross-reference

| Key (config/server.php) | Env knob | Real consumer |
|---|---|---|
| `dns_zone_dir` | `HUB_DNS_ZONE_DIR` | `StaticZoneManager` (via `HubServicesProvider`) |
| `tls_certs_dir` | `HUB_TLS_CERTS_DIR` | `TlsCertificateManager` read-side |
| `dns_provider` | `HUB_DNS_PROVIDER` | `DnsAliasManager` `$providerType` (log context) |
| `public_domain` | `HUB_PUBLIC_DOMAIN` | display FQDN via `getenv` in `ServerDetailController` |
