# OAuth client administration (procedure)

S-hub-once-17. Before this surface existed, the only way to provision an
OAuth 2.0 client on the hub was the shell: `bin/phlix
oauth:client:{list,register,disable}`. The admin HTTP surface below is the
same three verbs lifted onto `/api/v1/admin/oauth-clients*` so an operator
can onboard a client (an Alexa skill, a future MCP client) from the admin
console without logging into the machine.

Both surfaces are live and remain intentionally equivalent — the CLI is not
deprecated and not reworded; the HTTP surface adopts its laws. This page is
the parity table that makes "which one do I use, and what differs" answerable
without reading either implementation.

## The HTTP surface

All three routes are gated `AuthMiddleware` + `AdminMiddleware` — an
authenticated hub **admin** session, exactly like the other
`/api/v1/admin/*` APIs. The hub admin SPA and `curl` with an admin bearer
token both work; a non-admin gets the hub's standard
`auth.not_admin` 403 frame.

| Verb + path | CLI twin | Body / params |
|---|---|---|
| `GET /api/v1/admin/oauth-clients` | `oauth:client:list` | — |
| `POST /api/v1/admin/oauth-clients` | `oauth:client:register` | `client_id`, `name`, `redirect_uris[]`, `allowed_scopes[]`, optional `confidential` (bool), optional `client_secret` (string) |
| `POST /api/v1/admin/oauth-clients/{id}/disable` | `oauth:client:disable` | `{id}` is the public `client_id`, not the row UUID |

Example — register a confidential client and capture the one-time secret:

```
curl -s -X POST https://hub.example/api/v1/admin/oauth-clients \
  -H "Authorization: Bearer $ADMIN_TOKEN" -H 'Content-Type: application/json' \
  -d '{"client_id":"super-tv","name":"Super TV App",
       "redirect_uris":["com.example.tv://oauth"],
       "allowed_scopes":["phlix:profile:read"],
       "confidential":true}'
```

The `201` body carries `client_secret` (64 hex chars — 32 bytes of entropy,
the same figure the CLI generates) and a `secret_note`. That response is the
secret's only appearance anywhere: the database stores only its SHA-256
hash, the listing never selects the hash, the audit record stores label and
confidentiality only, and a secret the CALLER supplied is never echoed back
at all. Copy it from the response now or re-register to rotate.

## Shared laws (both surfaces)

- **Unknown scopes are refused loudly.** The vocabulary is
  `OAuthScopes::all()`; a typo is answered as a validation failure naming the
  unknown entries and the known set, never silently dropped into a narrower
  ceiling.
- **Non-empty ceilings.** At least one redirect URI and at least one scope
  are required — an empty allow-list would authorise everything, and neither
  surface lets that exist.
- **Re-registering replaces.** Same `client_id` → same row updated, disabled
  rows re-enabled. This is the update path; there is deliberately no separate
  PUT.
- **Disable stops new grants only.** Tokens already issued stay valid until
  expiry; the split S92 drew between `disable()` and
  `OAuthTokenService::revokeForClient()` is kept intact on both surfaces.
- **Redirect URIs are exact matches.** No prefix or "same origin is close
  enough" relaxation on either surface.

## The three documented divergences

1. **Secret supply forms.** The CLI's `--secret=-` / bare `--secret` prompt
   legs exist to keep secrets out of argv and are terminal-only. HTTP has one
   supply form — the `client_secret` field — plus generation. An explicit
   empty `"client_secret": ""` is refused (same law as the CLI's empty
   `--secret=`), not treated as "omit it".
2. **Revocation.** `oauth:client:disable --revoke-tokens` has no HTTP twin;
   cutting live sessions deliberately stays a shell-side explicit action.
   The disable response says `tokens_revoked: false` so the absence is
   stated, not implied.
3. **Unknown ids.** `oauth:client:disable` on a never-provisioned id prints
   "was resolvable: no" and exits 0; the HTTP route answers `404`
   (`not_found`) because an API caller needs a status to branch on.
   Disabling an existing-but-already-disabled row is 200 on both surfaces.

## Why this was CLI-only before (and what changed)

The registration command's header argued the case: a secret printed once to a
trusted terminal does not travel; a deployment-time decision should not be
one click away in a live admin console; the routes are hand-maintained
against `openapi.yaml`, and adding one keeps the S66 bijection honest (it
does — `OpenApiSpecMatchesRouterTest` and `RegistrarAuthGateTest` pin these
three routes and their gate). The plan ratified the counter-argument: the
gate is the same admin gate the console already uses to create users and
mint MCP tokens, the owner runs the hub, and shell-only onboarding excludes
operators who manage the box through the portal. The secret-once law is the
load-bearing invariant; above it is enforced by *never* storing or re-echoing
plaintext, and every arm is pinned in
`tests/Unit/Http/Controllers/AdminOAuthClientControllerTest.php`.

## Wiring note

`AdminOAuthClientController` resolves through PHP-DI **autowiring**, the only
hub controller without an explicit `HubServicesProvider` binding. That is
safe precisely because both constructor arguments are required, typed,
already-bound services; the S269 class of bug (a silently-null collaborator)
bites *optional* parameters, which `autowire()` skips. If the constructor
gains an optional or scalar parameter, it must gain an explicit provider
binding in the same commit.
