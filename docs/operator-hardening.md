# Operator hardening checklist

Source of this checklist: S-hub-edge-34 / finding phlix-hub-edge-043.

A hub install ships every knob in this file at its **friendliest** default:
bound to all interfaces, speaking plaintext `ws://`, and with self-service
signups open until someone closes them. Each default is individually
defensible for first boot. Stacked silently, they are a public, unencrypted,
stranger-joinable control plane. This page is the deliberate pass you make
once the box is yours.

Every install also gets **one consolidated boot line** while any knob below
still sits at its open default:

```
[phlix-hub] BOOT-POSTURE: bound to 0.0.0.0: HUB_HOST, …; plaintext ws:// on …; signups OPEN …
```

It is emitted once, in the master process, by `src/Runtime/BootPosture.php`
— advisory only: it enforces nothing, and the per-listener mandates below
still do all the actual refusing. Grep for `BOOT-POSTURE` in
`journalctl -u phlix-hub`. **When the line is gone, you are hardened** (every
item has been closed, so there is nothing to say).

All commands below assume the production unit from the README: env lives in
`/etc/phlix-hub.env` (mode 600, `EnvironmentFile=`), and
`sudo systemctl restart phlix-hub` re-reads it.

## 1. Public binds (0.0.0.0)

Four listeners each default to all interfaces. Narrow them to what actually
needs to be reachable; the reverse proxy (haproxy) fronts the public door, so
the backends usually want loopback or a private VLAN address.

| Knob (env) | Covers | Default |
|---|---|---|
| `HUB_HOST` | HTTP front door — the single listener, on `HUB_PORT` default `:8800` | `0.0.0.0` |
| `HUB_RELAY_BIND` | relay worker `:8802` | `0.0.0.0` |
| `HUB_FEDERATION_BIND` | federation `:8805` | `0.0.0.0` |
| `HUB_WS_BIND` | client-relay `:8803` + syncplay `:8804` | `0.0.0.0` |

```bash
# Behind haproxy on the same box:
printf '%s\n' 'HUB_HOST=127.0.0.1' 'HUB_RELAY_BIND=127.0.0.1' 'HUB_WS_BIND=127.0.0.1' \
  | sudo tee -a /etc/phlix-hub.env
sudo systemctl restart phlix-hub
```

- [ ] All four binds narrowed to loopback/private, **or** you have positively
      identified every interface you are exposing.

## 2. The four WS surfaces: TLS trios and `require_tls` mandates

Each WS listener shares one shape: an opt-in `*_tls` trio (flag + cert + key)
and a `*_require_tls` mandate. Flag off + mandate off = **warn-only
plaintext** (a loud per-listener boot advisory, unchanged bind). Mandate on +
flag off = the listener **refuses to bind plaintext** — fail-closed.

| Surface | TLS trio (env) | Mandate (env) |
|---|---|---|
| relay `:8802` | `HUB_RELAY_TLS` / `HUB_RELAY_TLS_CERT` / `HUB_RELAY_TLS_KEY` | `HUB_RELAY_REQUIRE_TLS` |
| client-relay `:8803` | `HUB_CLIENT_RELAY_TLS` / `HUB_CLIENT_RELAY_TLS_CERT` / `HUB_CLIENT_RELAY_TLS_KEY` | `HUB_CLIENT_RELAY_REQUIRE_TLS` |
| syncplay `:8804` | `HUB_SYNCPLAY_TLS` / `HUB_SYNCPLAY_TLS_CERT` / `HUB_SYNCPLAY_TLS_KEY` | `HUB_SYNCPLAY_REQUIRE_TLS` |
| federation `:8805` | `HUB_FEDERATION_TLS` / `HUB_FEDERATION_TLS_CERT` / `HUB_FEDERATION_TLS_KEY` | `HUB_FEDERATION_REQUIRE_TLS` |

Two companions the mandate list is incomplete without:

- **The other side of the tunnel.** `HUB_RELAY_REQUIRE_TLS` is the hub-side
  mirror of the *server-side* `PHLIX_RELAY_REQUIRE_TLS` (phlix-server
  `config/relay.php`, fail-closed there per R17-01/M21). Arm the mandate on
  both ends together or the tunnels you did not arm simply stop answering.
  The federation mandate is likewise dial-side: the hub's own leaf dials honor
  the same `HUB_FEDERATION_*` names (S-tunnel-08), so an arming that forgets
  the peer's listener turns one healthy link into a refused one.
- **`HUB_BASE_URL`.** With TLS fronted at haproxy, set the public base to
  `https://` so advertised URLs and the client handoffs match reality.

```bash
# Example: native wss:// on the relay + fail-closed everywhere
printf '%s\n' 'HUB_RELAY_TLS=1' 'HUB_RELAY_TLS_CERT=/etc/ssl/private/hub.pem' \
  'HUB_RELAY_TLS_KEY=/etc/ssl/private/hub.key' 'HUB_RELAY_REQUIRE_TLS=1' \
  | sudo tee -a /etc/phlix-hub.env
sudo systemctl restart phlix-hub   # repeat per surface you front or wrap natively
```

- [ ] Every surface you do **not** front with a TLS proxy has `*_tls` + cert/key.
- [ ] `*_require_tls` armed (both tunnel ends) so a misconfigured restart can
      never silently fall back to plaintext.
- [ ] `HUB_BASE_URL=https://…`.

## 3. Signups: close the first-boot door

`HUB_SIGNUPS_ENABLED` defaults **open**, deliberately: a fresh hub has no
users, and whoever deploys the box should be able to claim it by simply
signing up first (the first `/signup` account is auto-promoted admin). That
was the finding's whole complaint — the door is fine, the silence is not.

Close it **after the first admin account exists**, by any of:

```bash
# Static, for the next restart:
printf '%s\n' 'HUB_SIGNUPS_ENABLED=0' | sudo tee -a /etc/phlix-hub.env
sudo systemctl restart phlix-hub
```

…or live without a restart: flip the `auth.signups_disabled` hub setting (the
DB-backed row in `HubSettingsRepository::ALLOWED_KEYS`) from the admin
settings UI — it overrides the boot env for enforcement, and the next restart
inherits it (config/auth.php header is the authority on precedence).

- [ ] First admin account claimed, **then** signups closed by env **and** the
      settings row (belt: the env alone re-opens on a restored `/etc` file).

## 4. JWT secret(s)

`HUB_JWT_SECRET` (≥32 bytes, mode-600 in `/etc/phlix-hub.env`) is mandatory
in any non-dev boot: dev/local (or the explicit dev flag) falls back to a
random per-process secret **with a loud warning**, and minting a different
secret per worker garbles sessions. Rotation is `HUB_JWT_SECRETS`
(`kid:secret` pairs, S-hub-identity-20).

```bash
umask 077; sudo sh -c "printf 'HUB_JWT_SECRET=%s\n' \"\$(head -c32 /dev/urandom | od -An -tx1 | tr -d ' \n')\" >> /etc/phlix-hub.env"
sudo systemctl restart phlix-hub
```

- [ ] Secret present (boot exits non-zero in production without it — the
      start.php pre-flight kills a SET-but-bad value, while the container
      build refuses a missing one with `MissingJwtSecretException`;
      `install.sh` writes one for you, restored-`/etc` scenarios do not).
- [ ] `HUB_JWT_SECRETS` used for rotations, old kid retired after max TTL.

## 5. Timing & retention knobs (the edge-15/edge-29 pair)

Not security toggles, but part of the same final posture; both default safe
and stay out of the BOOT-POSTURE line:

| Knob (env) | Governs | Default |
|---|---|---|
| `HUB_HTTP_HEADER_TIMEOUT_SECONDS` | per-connection deadline for a complete first request on the HTTP front door (S-hub-edge-15; trickle protection) | `30` |
| `HUB_RELAY_SESSION_RETENTION_DAYS` | pruning age for relay session rows (S-hub-edge-29) | `90` |

```bash
printf '%s\n' 'HUB_HTTP_HEADER_TIMEOUT_SECONDS=15' 'HUB_RELAY_SESSION_RETENTION_DAYS=30' \
  | sudo tee -a /etc/phlix-hub.env
sudo systemctl restart phlix-hub
```

## Reading the posture back

```bash
journalctl -u phlix-hub -b | grep -c BOOT-POSTURE   # 1 = still open items, 0 = hardened
journalctl -u phlix-hub -b | grep BOOT-POSTURE       # the exact still-open list
```

The line is rebuilt from the parsed config at every boot, so it reflects what
the process actually has — not what a stale unit file excerpt implies. Its
`signups` item reads the boot-env flag, so closing signups live via the
`auth.signups_disabled` settings row alone, without the env edit, deliberately
keeps that item listed — enforcement is closed either way, and the line errs
conservative.
