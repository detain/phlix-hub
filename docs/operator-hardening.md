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

**Why the binds still default to `0.0.0.0` (S-edge-003 adjudication).** The
WS surfaces were secured by arming the `*_require_tls` mandates (§2), not by
flipping these bind defaults to `127.0.0.1`: an estate-wide bind default
change is an owner call (recorded in `config/server.php`), and an armed
mandate already prevents a public bind from ever serving cleartext WS —
without TLS material the listener refuses the bind outright. What the armed
mandate does **not** cover: plaintext HTTP on the `:8800` front door, and
any surface whose mandate you explicitly opted out of (§2.1) — those bind
cleartext wherever you point them, so narrowing the bind remains your
decision, and the `BOOT-POSTURE` line names every one of them until you
make it. The choice is pinned executably by
`tests/Unit/Config/WsTlsMandateDefaultsTest.php`.

## 2. The four WS surfaces: TLS trios and `require_tls` mandates

Each WS listener shares one shape: an opt-in `*_tls` trio (flag + cert + key)
and a `*_require_tls` mandate. Flag off + mandate off = **warn-only
plaintext** (a loud per-listener boot advisory, unchanged bind). Mandate on +
flag off = the listener **refuses to bind plaintext** — fail-closed. Since
S-tunnel-003 the four mandates **ship ON** (§2.1): a fresh config fail-closes,
and warn-only is now the conscious opt-out rather than the default.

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
      never silently fall back to plaintext. (Armed by default since
      S-tunnel-003 — see §2.1; the checklist item is about the *other* end.)
- [ ] `HUB_BASE_URL=https://…`.

### 2.1 Upgrade runbook: the S-tunnel-003 TLS-default flip

**What flipped.** The shipped default of the four bind mandates moved
`false`→`true`:

| Config key | Env name | Surface | Was | Now |
|---|---|---|---|---|
| `relay_require_tls` | `HUB_RELAY_REQUIRE_TLS` | `:8802` server tunnel | `false` | **`true`** |
| `client_relay_require_tls` | `HUB_CLIENT_RELAY_REQUIRE_TLS` | `:8803` client mount | `false` | **`true`** |
| `syncplay_require_tls` | `HUB_SYNCPLAY_REQUIRE_TLS` | `:8804` SyncPlay relay | `false` | **`true`** |
| `federation_require_tls` | `HUB_FEDERATION_REQUIRE_TLS` | `:8805` hub-to-hub | `false` | **`true`** |

The flip is **both ends of the federation link**: the `:8805` listener refuses
the cleartext bind, and the leaf-side dial
(`FederationPeerManager::requireTlsForDial()`, same env name) refuses to dial
a `ws://` peer. The `*_tls` flags themselves stay opt-in — arming a mandate
without TLS material is the refuse-to-bind case below, not a silent TLS
enablement.

**Behavior on upgrade.**

- *Fresh install / fresh `config/server.php`*: the mandates are ARMED. With
  no `*_tls` trio on a surface, that listener **refuses its plaintext bind**
  instead of starting warn-only: `:8802`/`:8803`/`:8804` throw before the
  socket is constructed (the hub process does not boot), and `:8805`
  federation inbound stays down while the rest of the hub serves. Boot is
  otherwise **silent** — no opt-out line, nothing to read.
- *Existing install that already pins a mandate `false`* (a modified
  `config/server.php` value or an `HUB_*_REQUIRE_TLS=0` line in
  `/etc/phlix-hub.env`): **unaffected behaviorally** — env and file values
  always win over the shipped template, so warn-only plaintext keeps binding.
  For federation both ends honour the pin: the `:8805` listener through its own
  config seam, and the leaf's outbound dial through the value `Application::boot()`
  publishes to `FederationPeerManager` in the master, pre-fork, so the `ws://`
  peer you dialed warn-only before the upgrade still dials warn-only after it.
  `HUB_FEDERATION_REQUIRE_TLS` remains the primary knob — on the untouched
  template the file value IS the env — and at the dial an explicit env pin
  outranks a published file value in either direction.
  What is new is the noise: the decision now announces itself (§below).
- *Existing install that never touched the keys*: this is the fresh case —
  the absent key now resolves `true`. **Plan the restart**: a hub that booted
  cleartext before the upgrade refuses to come back after it until you either
  give the listeners TLS material or consciously pin the opt-out.

**Conscious opt-out (the proxy-fronted shape).** Where HAProxy terminates TLS
upstream, pin the false values explicitly — that is the managed-install
topology the warn-only path exists for:

```bash
printf '%s\n' 'HUB_RELAY_REQUIRE_TLS=0' 'HUB_CLIENT_RELAY_REQUIRE_TLS=0' \
  'HUB_SYNCPLAY_REQUIRE_TLS=0' 'HUB_FEDERATION_REQUIRE_TLS=0' \
  | sudo tee -a /etc/phlix-hub.env
sudo systemctl restart phlix-hub
```

The boot then prints **exactly one dated line** (master process, once — not
per listener, not per worker) naming every disabled setting, its env, and
what plaintext exposes on that surface:

```text
[phlix-hub] [2026-12-30T12:00:00+00:00] TLS-MANDATE-OPT-OUT: client-relay :8803: client_relay_require_tls DISABLED (HUB_CLIENT_RELAY_REQUIRE_TLS=0) — browsers present their client relay bearer token on :8803 and every relayed request/response rides it in the clear; the listener falls back to warn-only plaintext — opt-out is a security decision; re-enable by removing the false pin (docs/operator-hardening.md)
```

(One line folds every disabled surface, `; `-separated; the per-listener
`SECURITY` plaintext advisories M21/SH-064 shipped still ride the relay log
channel as before.) Grep it back:

```bash
journalctl -u phlix-hub -b | grep -c TLS-MANDATE-OPT-OUT   # 1 = opted out (and once), 0 = armed
```

**Re-enable path.** Remove the `=0` pins (delete the lines from
`/etc/phlix-hub.env`, or restore the untouched `config/server.php` defaults)
and restart — the opt-out line disappears and the mandates are armed again.
Give each surface you want up its `*_tls` trio first, or expect the refuse-
to-bind above.

- [ ] Upgrade restart planned: TLS material or explicit `=0` pins on every
      cleartext surface, and the dated `TLS-MANDATE-OPT-OUT` line read once.

## 3. Signups: close the first-boot door

`HUB_SIGNUPS_ENABLED` defaults **open**, deliberately: a fresh hub has no
users, and whoever deploys the box should be able to claim it by simply
signing up first (the first `/signup` account is auto-promoted admin). That
was the finding's whole complaint — the door is fine, the silence is not.

**Since S-hub-edge-35 the door has an expiry, so the silence is gone too.** The
open posture is now a *window*: it closes by itself
`HUB_SIGNUP_WINDOW_SECONDS` (default 72h) after process boot, and past that
instant `POST /api/v1/auth/{register,signup}` answers the same **403**
`auth.signups_disabled` whether or not anyone ever read this page. A hub whose
operator skipped the step below ends up shut, not permanently joinable.

Read the window as a **ceiling, never a floor** — it can close registration
earlier than the env would, and can never re-open what the env or the settings
row closed. To pin the deadline to a calendar moment instead of an interval from
boot, set `HUB_SIGNUP_OPEN_UNTIL` (a unix instant or any date PHP parses). To
remove the box entirely — the pre-35 posture, where only the two dials below
decide — write the word, not a number: `HUB_SIGNUP_OPEN_UNTIL=never`. An
opt-out is a decision, so the `BOOT-POSTURE` line says it out loud on every
start and `/health`'s detail arm publishes `signup_window.timebox: "opted_out"`
for a monitor to alert on; a window that is still open publishes its deadline
and `seconds_remaining`, and an expired one withholds the key.

Close it **after the first admin account exists** — do not wait for the box to
do it for you, because the box closing with nobody claimed leaves you a hub no
one can get into either — by any of:

```bash
# Static, for the next restart:
printf '%s\n' 'HUB_SIGNUPS_ENABLED=0' | sudo tee -a /etc/phlix-hub.env
sudo systemctl restart phlix-hub
```

…or live without a restart: flip the `auth.signups_disabled` hub setting (the
DB-backed row in `HubSettingsRepository::ALLOWED_KEYS`) from the admin
settings UI — it overrides the boot env for enforcement, and the next restart
inherits it (config/auth.php header is the authority on precedence). The
time-box is deliberately **not** a hub-settings row: a network-reachable toggle
that could re-open an expired signup window is a worse door than the one the
window closes.

- [ ] First admin account claimed **inside the window**, **then** signups closed
      by env **and** the settings row (belt: the env alone re-opens on a
      restored `/etc` file, and the window alone locks you out if you never
      claimed anybody).
- [ ] If `HUB_SIGNUP_OPEN_UNTIL=never` was set on purpose, the reason is written
      down somewhere the next operator will read it.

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

## 6. Maintenance worker: bounded re-arm, then a visible death

The reaper/timer subsystem (`phlix-hub-maintenance`) runs as its own worker
child. At child start it builds its container and arms its timers; if that
arm throws, the child now re-tries up to **3 attempts, 2 s apart**, inside
the same process — a DB blip or a half-restored `/etc` during a deploy
clears with no re-fork at all.

A spent budget is **fatal on purpose**: the child logs the give-up and dies
non-zero, Workerman's master logs `worker[phlix-hub-maintenance:…] exit with
status …` and re-forks it, and each new child gets a fresh budget. (Before
this posture the child warned once and idled forever with the reapers dead —
alive to every supervisor, dead to the work.) The visibility net stays too:
`/health` answers 503 once no sweep completes inside 180 s (S312).

Grep the death, not the noise:

```bash
journalctl -u phlix-hub | grep 'Maintenance worker failed to start'   # per-attempt warning
journalctl -u phlix-hub | grep 'arm budget exhausted'                  # the give-up (child dies after this)
journalctl -u phlix-hub | grep 'exit with status'                      # the master's re-fork line
curl -fsS localhost:8800/health | grep -A4 maintenance                 # live sweep status
```

**Recovery command:** the child self-heals by re-fork as soon as the arm
dependency returns; nothing to run. If the give-up keeps repeating, fix the
cause the warning names (usually the DB) and `sudo systemctl restart
phlix-hub` to re-arm the whole set immediately instead of waiting for the
next re-fork cycle.

## Reading the posture back

```bash
journalctl -u phlix-hub -b | grep -c BOOT-POSTURE   # 1 = still open items, 0 = hardened
journalctl -u phlix-hub -b | grep BOOT-POSTURE       # the exact still-open list
journalctl -u phlix-hub -b | grep TLS-MANDATE-OPT-OUT  # the §2.1 opt-out, once per boot
```

The line is rebuilt from the parsed config at every boot, so it reflects what
the process actually has — not what a stale unit file excerpt implies. Its
`signups` item reads the boot-env flag, so closing signups live via the
`auth.signups_disabled` settings row alone, without the env edit, deliberately
keeps that item listed — enforcement is closed either way, and the line errs
conservative.
