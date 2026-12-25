#!/usr/bin/env bash
#
# Phlix Hub one-shot installer for Ubuntu/Debian.
#
# Installs system packages, creates the MySQL database + user, fetches the
# application code, writes the environment file, generates a JWT secret,
# runs database migrations, installs a systemd service, and (optionally)
# sets up an HAProxy reverse proxy with a Let's Encrypt certificate that
# auto-renews monthly.
#
# Usage:
#   sudo bash install.sh [options]
#   curl -fsSL https://raw.githubusercontent.com/detain/phlix-hub/master/scripts/install.sh | sudo bash
#
# Run with --help for the full option list.

set -euo pipefail

# ---------------------------------------------------------------------------
# Defaults (override via flags or interactive prompts)
# ---------------------------------------------------------------------------
REPO_URL="https://github.com/detain/phlix-hub.git"
BRANCH="master"
INSTALL_PATH="/opt/phlix-hub"
# Default to a dedicated system user. Existing installs that were created
# with `www-data` keep running as-is — `--update` reads User= from the
# systemd unit rather than touching it.
SERVICE_USER="phlix-hub"
ENV_FILE="/etc/phlix-hub.env"
SERVICE_FILE="/etc/systemd/system/phlix-hub.service"

DB_HOST="127.0.0.1"
DB_PORT="3306"
DB_NAME="phlix_hub"
DB_USER="phlix_hub"
DB_PASS=""              # generated if empty

HUB_PORT="8800"
RELAY_PORT="8802"
CLIENT_RELAY_PORT="8803"
SYNCPLAY_PORT="8804"   # matches HUB_SYNCPLAY_PORT default in config/server.php
FEDERATION_PORT="8805" # matches HUB_FEDERATION_PORT default in config/server.php
CHANNEL_PORT="2206"    # matches HUB_CHANNEL_PORT default in config/server.php
HUB_WORKERS="4"

DOMAIN=""               # public hostname; enables TLS when set with --admin-email
ADMIN_EMAIL=""          # Let's Encrypt registration email
JWT_SECRET=""           # generated if empty
# Comma-separated reverse-proxy IPs/CIDRs whose X-Forwarded-For / X-Real-IP the
# hub trusts to derive the real client IP for auth rate-limit keys. Empty => emit
# only the commented loopback-only hint (the code's default 127.0.0.0/8,::1/128
# is already correct for the standard HAProxy-over-loopback single-box install).
# Declared here so the fresh-install heredoc's $(...) expansion is safe under
# `set -euo pipefail` even when the operator never sets it.
TRUSTED_PROXIES=""      # set to a NON-loopback proxy CIDR only if such a proxy fronts the hub

WANT_TLS="auto"         # auto|yes|no
SKIP_HAPROXY="no"       # --no-proxy: skip HAProxy install + config entirely
INTERACTIVE="auto"      # auto|yes|no
ASSUME_YES="no"
ACTION="install"        # install|update|uninstall
PURGE="no"              # uninstall: also drop the DB and delete the Let's Encrypt cert
SELF_TEST="no"          # --self-test: run the self-checks (TLS helpers + env posture) and exit

# ---------------------------------------------------------------------------
# Output helpers
# ---------------------------------------------------------------------------
if [ -t 1 ]; then
  C_BOLD=$'\033[1m'; C_GREEN=$'\033[32m'; C_YELLOW=$'\033[33m'; C_RED=$'\033[31m'; C_RESET=$'\033[0m'
else
  C_BOLD=""; C_GREEN=""; C_YELLOW=""; C_RED=""; C_RESET=""
fi
log()  { printf '%s==>%s %s\n' "$C_GREEN$C_BOLD" "$C_RESET" "$*"; }
info() { printf '    %s\n' "$*"; }
warn() { printf '%s[warn]%s %s\n' "$C_YELLOW" "$C_RESET" "$*" >&2; }
die()  { printf '%s[error]%s %s\n' "$C_RED" "$C_RESET" "$*" >&2; exit 1; }

# ---------------------------------------------------------------------------
# HAProxy TLS-bind shape helpers (audit AUDIT-wildcard-cert-rotation.md §3.1)
#
# Defined at the top of the file — and dependency-free — so `--self-test` can
# exercise them on any machine (no root, no haproxy, no network): they are the
# pure decision core of the cert-rotation cure, and this repo has no CI shell
# harness, so the flag below is the testable leg. phlix_haproxy_rebuild in the
# shared-haproxy region consumes them.
#
# LAW being enforced: a fe_https bind must never read a CAT-MERGED COPY of a
# certificate. Merged copies go stale the moment any cert rotates outside this
# host's certbot pipeline, and the next reload then serves expired bytes — the
# §3.1 outage class. HAProxy >= 2.9 references the certbot live/ symlinks
# directly with the split form
#     crt <live/fullchain.pem> key-file <live/privkey.pem>
# and re-reads material at those content-stable paths on every reload. The
# Phlix support matrix (Ubuntu 24.04+ — see README) ships haproxy 2.9.x or
# newer, but the installer apt-installs an unpinned haproxy, so the capability
# is MEASURED here, never assumed. Pre-2.9 hosts keep the historical merged-copy
# shape (best-effort: the deploy hook re-merges on every renewal THIS host's
# certbot performs, but off-pipeline rotations still strand the copy — the warn
# lines say so).
# ---------------------------------------------------------------------------

# Is a version string >= 2.9? '2.9.5'/'2.9'/'2.10.4'/'3.0.3' yes; '2.8.14'/
# '1.8.30'/empty/garbage no. Numeric compare — no lexicographic trap for 2.10.
phlix_haproxy_version_ge_29() {
  local ver="$1" major minor
  case "$ver" in [0-9]*) ;; *) return 1 ;; esac
  major="${ver%%.*}"
  if [ "$ver" = "$major" ]; then
    minor=0
  else
    minor="${ver#*.}"
    minor="${minor%%.*}"
  fi
  case "$major" in ''|*[!0-9]*) return 1 ;; esac
  case "$minor" in ''|*[!0-9]*) return 1 ;; esac
  [ "$major" -gt 2 ] && return 0
  [ "$major" -eq 2 ] && [ "$minor" -ge 9 ] && return 0
  return 1
}

# Print the installed haproxy version number ('2.9.5'), or nothing when the
# binary is absent. Never fails the caller's set -e.
phlix_haproxy_installed_version() {
  command -v haproxy >/dev/null 2>&1 || return 0
  haproxy -v 2>/dev/null \
    | sed -n 's/^HAProxy version \([0-9][0-9.]*\).*/\1/p' \
    | head -n1
  return 0
}

# Does the haproxy on this box support `crt <pem> key-file <pem>` binds?
phlix_haproxy_supports_tls_key_file() {
  local ver
  ver="$(phlix_haproxy_installed_version)"
  [ -n "$ver" ] || return 1
  phlix_haproxy_version_ge_29 "$ver"
}

# Certbot's live/ root. Overridable so the --self-test + rebuild conviction
# harnesses exercise the decision paths against scratch material; on real
# hosts (where nobody exports it) it is exactly /etc/letsencrypt/live.
PHLIX_LE_LIVE_DIR="${PHLIX_LE_LIVE_DIR:-/etc/letsencrypt/live}"

# Pure renderer: print the fe_https `bind :443 ...` lines (4-space indented).
#   $1 shape      live | merged
#   $2 certs_dir  directory holding legacy merge copies
#   $3 extras     yes|no — certs_dir still holds a .pem the dir-bind must serve
#   $4.. domains  annotated tls domains whose live/ material is present
phlix_haproxy_render_https_binds() {
  local shape="$1" certs_dir="$2" extras="$3" dom
  shift 3
  if [ "$shape" = "live" ]; then
    for dom in "$@"; do
      printf '    bind :443 ssl crt "%s/%s/fullchain.pem" key-file "%s/%s/privkey.pem"\n' "$PHLIX_LE_LIVE_DIR" "$dom" "$PHLIX_LE_LIVE_DIR" "$dom"
    done
  fi
  if [ "$shape" = "merged" ] || [ "$extras" = "yes" ]; then
    printf '    bind :443 ssl crt %s/\n' "$certs_dir"
  fi
}

# --self-test plumbing: equality assertions on plain stdout; nonzero exit if
# any FAIL line was emitted.
phlix_selftest_assert() {
  local label="$1" expected="$2" actual="$3"
  if [ "$expected" = "$actual" ]; then
    printf '    ok   %s\n' "$label"
    return 0
  fi
  printf '    FAIL %s\n         expected: %s\n         actual:   %s\n' "$label" "$expected" "$actual" >&2
  return 1
}

phlix_selftest_ge29() {
  local v="$1" want="$2" got="no"
  phlix_haproxy_version_ge_29 "$v" && got="yes"
  phlix_selftest_assert "version_ge_29 '$v' => $want" "$want" "$got"
}

phlix_run_self_tests() {
  local rc=0 out want
  PHLIX_LE_LIVE_DIR="${PHLIX_LE_LIVE_DIR:-/etc/letsencrypt/live}"
  log "Installer self-test (TLS-bind helpers + env-template posture — audit §3.1 decision core)"
  phlix_selftest_ge29 2.9.5 yes || rc=1
  phlix_selftest_ge29 2.9 yes || rc=1
  phlix_selftest_ge29 2.10.4 yes || rc=1
  phlix_selftest_ge29 3.0.3 yes || rc=1
  phlix_selftest_ge29 2.8.14 no || rc=1
  phlix_selftest_ge29 2.2 no || rc=1
  phlix_selftest_ge29 1.8.30 no || rc=1
  phlix_selftest_ge29 2 no || rc=1
  phlix_selftest_ge29 '' no || rc=1
  phlix_selftest_ge29 dev no || rc=1
  phlix_selftest_ge29 300x no || rc=1

  out="$(phlix_haproxy_render_https_binds live /etc/haproxy/certs no hub.example.com)"
  want='    bind :443 ssl crt "/etc/letsencrypt/live/hub.example.com/fullchain.pem" key-file "/etc/letsencrypt/live/hub.example.com/privkey.pem"'
  phlix_selftest_assert 'render live/1 domain/no extras' "$want" "$out" || rc=1

  out="$(phlix_haproxy_render_https_binds live /etc/haproxy/certs yes a.example.com b.example.com)"
  want="$(printf '    bind :443 ssl crt "/etc/letsencrypt/live/a.example.com/fullchain.pem" key-file "/etc/letsencrypt/live/a.example.com/privkey.pem"\n    bind :443 ssl crt "/etc/letsencrypt/live/b.example.com/fullchain.pem" key-file "/etc/letsencrypt/live/b.example.com/privkey.pem"\n    bind :443 ssl crt /etc/haproxy/certs/')"
  phlix_selftest_assert 'render live/2 domains/extras' "$want" "$out" || rc=1

  out="$(phlix_haproxy_render_https_binds merged /etc/haproxy/certs no a.example.com)"
  want='    bind :443 ssl crt /etc/haproxy/certs/'
  phlix_selftest_assert 'render merged ignores domains, dir-bind only' "$want" "$out" || rc=1

  out="$(phlix_haproxy_render_https_binds live /etc/haproxy/certs yes)"
  want='    bind :443 ssl crt /etc/haproxy/certs/'
  phlix_selftest_assert 'render live/no domains/extras => dir-bind only' "$want" "$out" || rc=1

  out="$(phlix_haproxy_render_https_binds live /etc/haproxy/certs no)"
  want=''
  phlix_selftest_assert 'render live/no domains/no extras => empty' "$want" "$out" || rc=1

  # Env-template posture (signup-knob step): the generated env heredoc must
  # emit the signup switch explicitly. Pure text check on this script's own
  # source — no execution, no side effects.
  out="$(awk -v want='cat > "$ENV_FILE" <<EOF' 'index($0, want) == 1 {f = 1; next} f && $0 == "EOF" {f = 0} f && $0 == "HUB_SIGNUPS_ENABLED=true" {found++} END {print found + 0}' "${BASH_SOURCE[0]}")"
  phlix_selftest_assert 'env template emits HUB_SIGNUPS_ENABLED=true' '1' "$out" || rc=1

  # Secret-echo guard: the post-install summary must never print the raw DB
  # password. Needle is built from two fragments so this line itself cannot
  # match it.
  out="$(awk -v p1='Database pass : ${' -v p2='DB_PASS}' 'index($0, p1 p2) {found++} END {print found + 0}' "${BASH_SOURCE[0]}")"
  phlix_selftest_assert 'summary never echoes the raw DB password' '0' "$out" || rc=1

  if command -v haproxy >/dev/null 2>&1; then
    info "(haproxy found: '$(phlix_haproxy_installed_version)'; supports key-file bind: $(phlix_haproxy_supports_tls_key_file && echo yes || echo no))"
  else
    info "(haproxy not installed here — capability probe exercised against fixture strings only)"
  fi

  if [ "$rc" -ne 0 ]; then
    die "Installer self-test FAILED."
  fi
  log "Installer self-test passed."
  return 0
}

# ---------------------------------------------------------------------------
# Usage
# ---------------------------------------------------------------------------
usage() {
  cat <<'EOF'
Phlix Hub installer

Usage:
  sudo bash install.sh [options]

Options:
  --install-path PATH     Where to install the code      (default: /opt/phlix-hub)
  --domain HOST           Public hostname for the hub     (enables TLS with --admin-email)
  --admin-email EMAIL     Email for Let's Encrypt registration
  --db-name NAME          Database name to create         (default: phlix_hub)
  --db-user USER          Database user to create         (default: phlix_hub)
  --db-pass PASS          Database password               (default: random)
  --db-host HOST          Database host                   (default: 127.0.0.1)
  --db-port PORT          Database port                   (default: 3306)
  --jwt-secret SECRET     JWT signing secret              (default: random 32-byte)
  --service-user USER     System user to run as           (default: phlix-hub)
  --workers N             HTTP worker processes           (default: 4)
  --branch NAME           Git branch or tag to install    (default: master)
  --repo URL              Git repository URL              (default: detain/phlix-hub)
  --tls                   Force TLS / HAProxy + certbot setup
  --no-tls                Skip TLS; HAProxy serves plain HTTP on :80
  --no-proxy              Skip HAProxy and certbot entirely (use when you
                          run your own reverse proxy or are co-hosting
                          phlix-server on the same box — see README)
  --update                Update an existing install (reuses env file, pulls
                          new code, runs composer + migrations, restarts service)
  --uninstall             Remove an existing (possibly partial) install
                          (prompts before each destructive step)
  --purge                 With --uninstall, also DROP the database and DELETE
                          the Let's Encrypt certificate (data loss)
  --self-test             Run the installer's self-checks (pure TLS-bind
                          decision helpers + env-template posture; no root,
                          no network, no side effects) and exit
  -y, --non-interactive   Never prompt; use defaults/flags (auto when no TTY)
  --interactive           Force prompts even when piped
  -h, --help              Show this help and exit

Examples:
  # Interactive install
  sudo bash install.sh

  # Fully unattended with TLS
  sudo bash install.sh -y --domain hub.example.com --admin-email me@example.com

  # One-liner (auto non-interactive; add flags for TLS)
  curl -fsSL https://raw.githubusercontent.com/detain/phlix-hub/master/scripts/install.sh | sudo bash

  # Interactive uninstall (keeps DB + cert unless you confirm each)
  sudo bash install.sh --uninstall

  # Fully unattended uninstall, including DB drop and cert deletion
  sudo bash install.sh --uninstall --purge -y

  # Update an existing install to the latest master (preserves env + JWT secret)
  sudo bash install.sh --update -y

  # Update and switch to a different branch / tag
  # Until a valid release tag is cut, master is the only sound value — the
  # only v* tag on origin (v1.0.0) is a stale pre-versioning-scheme relic.
  sudo bash install.sh --update --branch master -y
EOF
}

# ---------------------------------------------------------------------------
# Argument parsing
# ---------------------------------------------------------------------------
while [ $# -gt 0 ]; do
  case "$1" in
    --install-path) INSTALL_PATH="$2"; shift 2;;
    --domain)       DOMAIN="$2"; shift 2;;
    --admin-email)  ADMIN_EMAIL="$2"; shift 2;;
    --db-name)      DB_NAME="$2"; shift 2;;
    --db-user)      DB_USER="$2"; shift 2;;
    --db-pass)      DB_PASS="$2"; shift 2;;
    --db-host)      DB_HOST="$2"; shift 2;;
    --db-port)      DB_PORT="$2"; shift 2;;
    --jwt-secret)   JWT_SECRET="$2"; shift 2;;
    --service-user) SERVICE_USER="$2"; shift 2;;
    --workers)      HUB_WORKERS="$2"; shift 2;;
    --branch)       BRANCH="$2"; shift 2;;
    --repo)         REPO_URL="$2"; shift 2;;
    --tls)          WANT_TLS="yes"; shift;;
    --no-tls)       WANT_TLS="no"; shift;;
    --no-proxy)     SKIP_HAPROXY="yes"; WANT_TLS="no"; shift;;
    --update)       ACTION="update"; shift;;
    --uninstall)    ACTION="uninstall"; shift;;
    --purge)        PURGE="yes"; ACTION="uninstall"; shift;;
    --self-test)    SELF_TEST="yes"; shift;;
    -y|--non-interactive|--yes) INTERACTIVE="no"; ASSUME_YES="yes"; shift;;
    --interactive)  INTERACTIVE="yes"; shift;;
    -h|--help)      usage; exit 0;;
    *) die "Unknown option: $1 (try --help)";;
  esac
done

# --self-test short-circuits before every environment requirement: the pure
# helpers defined near the top of this file are its entire surface. This is the
# conviction seam for the §3.1 bind-shape decision logic (audit §3.1 cure —
# the repo has no CI shell harness, so the flag IS the shell-script test leg).
if [ "$SELF_TEST" = "yes" ]; then
  phlix_run_self_tests
  exit 0
fi

# ---------------------------------------------------------------------------
# Environment checks
# ---------------------------------------------------------------------------
[ "$(id -u)" -eq 0 ] || die "Please run as root (e.g. with sudo)."
command -v apt-get >/dev/null 2>&1 || die "This installer targets Ubuntu/Debian (apt-get not found)."

# Decide interactivity: explicit flag wins, otherwise auto-detect a TTY on stdin.
if [ "$INTERACTIVE" = "auto" ]; then
  if [ -t 0 ]; then INTERACTIVE="yes"; else INTERACTIVE="no"; fi
fi

prompt() {
  # prompt VAR "message" "default"
  local __var="$1" __msg="$2" __def="$3" __ans=""
  if [ "$INTERACTIVE" = "yes" ] && [ -e /dev/tty ]; then
    read -r -p "$__msg [$__def]: " __ans </dev/tty || true
  fi
  printf -v "$__var" '%s' "${__ans:-$__def}"
}

confirm() {
  # confirm "message" -> returns 0 for yes
  [ "$ASSUME_YES" = "yes" ] && return 0
  [ "$INTERACTIVE" = "yes" ] && [ -e /dev/tty ] || return 0
  local __ans=""
  read -r -p "$1 [Y/n]: " __ans </dev/tty || true
  case "${__ans:-y}" in [Nn]*) return 1;; *) return 0;; esac
}

rand_hex() { openssl rand -hex "${1:-32}"; }
rand_pass() { openssl rand -base64 24 | tr -dc 'A-Za-z0-9' | head -c 24; }

# Idempotently ensure an env file contains `KEY=VALUE`. Used by the --update
# path to backfill keys that newer code requires but an older install never
# wrote (e.g. HUB_JWT_SECRET, which the hub now refuses to boot without in
# production). A line is matched on `^KEY=` so a key present but blank
# (`KEY=`) is treated as MISSING and rewritten — an empty required secret is
# as fatal as an absent one.
#
# Usage: phlix_ensure_env_key <env_file> <KEY> <VALUE> [comment]
phlix_ensure_env_key() {
  local file="$1" key="$2" value="$3" comment="${4:-}"
  [ -f "$file" ] || return 0
  # Present AND non-empty? Leave the operator's value untouched.
  if grep -qE "^${key}=.+" "$file" 2>/dev/null; then
    return 0
  fi
  # Drop any blank `KEY=` line so we don't end up with a duplicate.
  if grep -qE "^${key}=" "$file" 2>/dev/null; then
    sed -i "/^${key}=/d" "$file"
  fi
  {
    [ -n "$comment" ] && printf '# %s\n' "$comment"
    printf '%s=%s\n' "$key" "$value"
  } >> "$file"
  info "Backfilled missing $key into $file"
}

# ---------------------------------------------------------------------------
# Swoole + php-uv (compiled from source)
#
# Workerman's coroutine event loop (and the runtime feature-detect added in
# step 0.2) wants the Swoole and php-uv extensions. The Docker images build
# both from source with a specific Swoole ./configure flag set — see the
# phlix-server repo's docker/Dockerfile.base and docker/README.md ("Swoole
# build flags"). On bare metal (apt-based Debian/Ubuntu) we mirror that exact
# build here.
#
# These functions are idempotent: if `php -m` already lists the extension we
# skip the (slow) recompile entirely, so re-running install.sh is a no-op for
# the extensions on a box that already has them.
# ---------------------------------------------------------------------------

# Debian -dev packages mirroring the Alpine set in Dockerfile.base. php-dev
# (version-matched below) provides phpize; the rest are the C library headers
# each Swoole ./configure flag links against.
PHLIX_SWOOLE_BUILD_PKGS="build-essential autoconf pkg-config git \
libssl-dev libcurl4-openssl-dev libuv1-dev libbrotli-dev libzstd-dev libnghttp2-dev \
libpq-dev libsqlite3-dev libc-ares-dev liburing-dev libssh2-1-dev"

# Resolve PHP's conf.d directory (Debian layout: /etc/php/X.Y/<sapi>/conf.d).
# Falls back to the CLI scan dir reported by `php --ini`.
phlix_php_confd_dir() {
  local d
  d="$(php -r 'echo (string) (PHP_CONFIG_FILE_SCAN_DIR ?: "");' 2>/dev/null)"
  if [ -z "$d" ]; then
    d="$(php --ini 2>/dev/null | awk -F': *' '/Scan for additional .ini files in/{print $2; exit}')"
  fi
  printf '%s' "$d"
}

# Install the -dev packages needed to compile Swoole + php-uv. Picks the
# version-matched phpX.Y-dev (for phpize) and falls back to php-dev.
phlix_install_ext_build_deps() {
  local php_mm phpdev_pkg
  php_mm="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null)"
  phpdev_pkg="php-dev"
  if [ -n "$php_mm" ] && apt-cache show "php${php_mm}-dev" >/dev/null 2>&1; then
    phpdev_pkg="php${php_mm}-dev"
  fi
  log "Installing Swoole/UV build dependencies ($phpdev_pkg + C library headers)"
  # Refresh the apt index first: this is only reached when an extension is
  # actually missing (so it never fires on the common already-loaded re-run),
  # and the --update path has no earlier global apt-get update — a stale/empty
  # cache would otherwise 404 the -dev packages on a clean box.
  apt-get update -y >/dev/null
  # shellcheck disable=SC2086
  apt-get install -y $phpdev_pkg $PHLIX_SWOOLE_BUILD_PKGS >/dev/null
}

# Build + install Swoole from source with the canonical flag set, then write
# the conf.d ini. No-op if Swoole is already loaded.
phlix_build_swoole() {
  if php -m 2>/dev/null | grep -qi '^swoole$'; then
    info "Swoole already loaded — skipping build."
    return 0
  fi
  local confd tmp swoole_head
  confd="$(phlix_php_confd_dir)"
  [ -n "$confd" ] || die "Could not determine PHP conf.d directory for Swoole."
  tmp="$(mktemp -d)"
  log "Building Swoole from source (this can take several minutes)"
  # Pinned [HOST-5 Q5 disposition (ii)] to release tag v6.2.4 — the exact
  # build the owner's production hub runs. Build truth (HOST-5 Q1): the host's
  # /root/swoole-src sits at tag v6.2.4 and its HEAD equals the tag's peel —
  # v6.2.4 is a lightweight tag AT c7e514509451beafd4d70ce5b78943d51e76381c
  # (re-verified 2026-11-05 via git ls-remote https://github.com/swoole/swoole-src).
  # This mirrors the phlix-server scripts/install.sh pin idiom (S482) so both
  # recipes drift together; keep this ref in lockstep with the server side
  # (whose docker/Dockerfile.base ARG SWOOLE_REF is the estate build SSOT and
  # whose ThirdPartyClonePinGuardTest holds the recorded SHA for its half —
  # the hub carries no analogue guard test yet, so the law is human: move both
  # pins in the same wave). `--depth=1 --branch <tag>` is safe where S309
  # rejected `--depth=1` + bare SHA: a tag always resolves to its own commit
  # even in a shallow clone. The rev-parse check makes a force-moved tag fail
  # the install LOUD before anything is compiled — if you hit it, re-verify
  # the tag upstream, then re-pin here AND in phlix-server together.
  git clone --depth=1 --branch v6.2.4 https://github.com/swoole/swoole-src.git "$tmp/swoole"
  swoole_head="$(git -C "$tmp/swoole" rev-parse HEAD)"
  test "$swoole_head" = c7e514509451beafd4d70ce5b78943d51e76381c ||
    die "swoole-src tag v6.2.4 resolved to $swoole_head, not the pinned commit c7e514509451beafd4d70ce5b78943d51e76381c — upstream moved the tag; verify it before compiling."
  (
    cd "$tmp/swoole"
    phpize
    # Canonical flag set, byte-parity with phlix-server scripts/install.sh's
    # phlix_build_swoole, which copies it verbatim from phlix-server
    # docker/Dockerfile.base (the source of truth). Do not change them here;
    # change them there and re-sync both recipes, refs included. For the
    # record: --enable-zstd / --enable-brotli have been in this list on BOTH
    # sides since their blocks were written (git blame: 8fc1bfe21 here) —
    # HOST-5's "hub omits them" read was refuted by disk; do not re-"add" them.
    #
    # ONE DELIBERATE DIVERGENCE FROM THE DOCKER IMAGE (S163): Dockerfile.base
    # gates --enable-iouring / --enable-uring-socket behind `ARG
    # SWOOLE_IOURING`, default OFF — Docker's default seccomp profile blocks
    # the io_uring syscalls and every Workerman worker died with
    # "Iouring::Iouring(): ... Operation not permitted" in a refork loop. A
    # HOST install has no such sandbox (the systemd unit even sets
    # LimitMEMLOCK=infinity), so they stay ON here.
    #
    # KERNEL FLOOR — MEASURED (this paragraph supersedes the REFUTED claim
    # once recorded here: "build on any kernel ... older kernels silently
    # fall back to epoll"). NO silent epoll fallback exists once the uring
    # flags are compiled in. The server-side S200 measurement (phlix-server
    # docker/Dockerfile.base note, measured at 6.2.1) found the io_uring path
    # uses ops added in kernel 6.9 and its ctor REJECTS anything older —
    # FATAL at ring init ("The Iouring::ftruncate() requires `6.9` or higher
    # Linux kernel", exit 1). A pre-6.9 host compiling these flags carries
    # that same fatal risk; kernel-gating the host build is a behavior change
    # deliberately not made (flagged as a code question in the
    # server__devops review). Not re-measured at 6.2.4; the floor holds on
    # the observed production host — kernel 7.0, this v6.2.4 build, io_uring
    # + uring_socket active and healthy in production (HOST-5 Q1/Q7).
    ./configure \
      --enable-swoole \
      --enable-sockets \
      --enable-mysqlnd \
      --enable-swoole-curl \
      --enable-cares \
      --enable-swoole-pgsql \
      --with-openssl-dir=/usr \
      --with-nghttp2-dir=/usr \
      --enable-swoole-sqlite \
      --enable-swoole-coro-time \
      --enable-zstd \
      --enable-brotli \
      --enable-iouring \
      --enable-uring-socket \
      --with-swoole-ssh2 \
      --enable-swoole-ftp
    make -j"$(nproc)"
    make install
  )
  echo "extension=swoole.so" > "$confd/zz-swoole.ini"
  rm -rf "$tmp"
  php -m 2>/dev/null | grep -qi '^swoole$' \
    && info "Swoole installed and loaded." \
    || die "Swoole built but is not loading — check $confd/zz-swoole.ini and 'php -m'."
}

# Build + install php-uv from source, then write the conf.d ini. No-op if uv
# is already loaded.
phlix_build_uv() {
  if php -m 2>/dev/null | grep -qi '^uv$'; then
    info "php-uv already loaded — skipping build."
    return 0
  fi
  local confd tmp
  confd="$(phlix_php_confd_dir)"
  [ -n "$confd" ] || die "Could not determine PHP conf.d directory for php-uv."
  tmp="$(mktemp -d)"
  log "Building php-uv from source"
  # Pinned [owner ruling 2026-11-06] to e56d640371a5d99eea2e9437cf4739c82e82d99e
  # ("Add missing header file bump") — upstream master HEAD at pin time AND the
  # commit tagged v0.3.1 (lightweight tag: its ref resolves directly to this
  # same full-40, no peel object), re-verified the same day via
  # `git ls-remote https://github.com/bwoebi/php-uv.git HEAD refs/tags/v0.3.1`.
  # The owner's production host already runs this commit; the repo (fresh
  # install AND CI) must build the same bytes, so the floating `--depth=1` HEAD
  # clone ends here and the server-side S309 durable form takes over: FULL
  # clone (NOT --depth=1 — a shallow clone reaches only the tip, so the fixed
  # SHA would go uncheckoutable the moment upstream moves), detached checkout
  # of the full-40 pin, and a rev-parse self-verify so a bad or force-moved
  # pin fails LOUD before anything is compiled. Upstream since the old 670a609
  # era the server recipe carried: orphan-ADDREF refcount-leak fix (issue
  # #118), three arginfo-error fixes, deleted .dep build cruft, PHP 8.6 build
  # fixes and the 0.3.1 release itself. The phlix-server install.sh / CI /
  # docker/Dockerfile.base PHP_UV_REF pins are the sibling half of this law —
  # like the Swoole pin above, move both repos' pins in the same wave.
  git clone https://github.com/bwoebi/php-uv.git "$tmp/php-uv"
  (
    cd "$tmp/php-uv"
    git checkout --quiet --detach e56d640371a5d99eea2e9437cf4739c82e82d99e
    test "$(git rev-parse HEAD)" = e56d640371a5d99eea2e9437cf4739c82e82d99e ||
      die "php-uv did not detach to the pinned commit e56d640371a5d99eea2e9437cf4739c82e82d99e."
    phpize
    ./configure --with-uv
    make -j"$(nproc)"
    make install
  )
  echo "extension=uv.so" > "$confd/zz-uv.ini"
  rm -rf "$tmp"
  php -m 2>/dev/null | grep -qi '^uv$' \
    && info "php-uv installed and loaded." \
    || die "php-uv built but is not loading — check $confd/zz-uv.ini and 'php -m'."
}

# Idempotent entry point: only installs build deps + compiles when at least
# one extension is missing. Safe to call on every run.
phlix_install_swoole_uv() {
  local need_swoole="no" need_uv="no"
  php -m 2>/dev/null | grep -qi '^swoole$' || need_swoole="yes"
  php -m 2>/dev/null | grep -qi '^uv$'     || need_uv="yes"

  if [ "$need_swoole" = "no" ] && [ "$need_uv" = "no" ]; then
    info "Swoole and php-uv already loaded — nothing to build."
  else
    phlix_install_ext_build_deps
    [ "$need_swoole" = "yes" ] && phlix_build_swoole
    [ "$need_uv" = "yes" ]     && phlix_build_uv
  fi

  # Swoole is built with --enable-swoole-ftp and provides FTP itself, so the
  # standalone php-ftp module is redundant — disable it for all PHP versions
  # and SAPIs. Idempotent; no-op when phpdismod or the module is absent.
  if command -v phpdismod >/dev/null 2>&1; then
    log "Disabling standalone php-ftp module (Swoole provides FTP)"
    phpdismod -v ALL -s ALL ftp >/dev/null 2>&1 || true
  fi
}

# ---------------------------------------------------------------------------
# Xdebug disarmament - production path
# ---------------------------------------------------------------------------

# Owner ruling 2026-11-05 (host evidence .reviews/2026-11-05/HOST-5.md Q6/Q8
# + the HOST-6 re-check): the production path no longer installs or enables
# xdebug. Every observed fault in the swoole-era evidence set was a general
# protection fault INSIDE xdebug.so at coroutine teardown - and the hub runs
# swoole-HOOKED workers (S433 boot line delivers mask 0x42fe, the exact
# regime where the fault lives). The owner disabled xdebug on the live host
# (conf.d enablement removed + restart): 0 xdebug segments across all 38
# processes, 0 faults since - the class is dead. This script previously
# installed php-xdebug and wrote its own conf.d enablement, so it must stop
# re-arming the fault generator on every install/update, and must migrate
# hosts the old recipe already touched.
#
# Law: remove the ENABLEMENT (the conf.d entry that loads the zend extension
# in every worker), never purge the package - installed-but-disarmed is
# inert, and package removal is the operator's call. Fail-soft by design:
# missing tools or permissions warn and continue; an update must never
# abort over a debugger nobody asked for.
phlix_disarm_xdebug() {
  local confd entry armed="no" incomplete="no"
  confd="$(phlix_php_confd_dir)"

  # Detect an enablement we can act on: the apt php-xdebug package links an
  # NN-xdebug.ini into each scanned conf.d, and this script's pre-2026-11
  # recipe wrote zz-xdebug.ini. A loaded-now extension also counts - it may
  # be armed from a version/SAPI dir this run cannot see.
  if [ -n "$confd" ]; then
    for entry in "$confd"/*xdebug*.ini; do
      [ -e "$entry" ] || continue
      armed="yes"
      break
    done
  fi
  if [ "$armed" = "no" ] && php -m 2>/dev/null | grep -qi '^xdebug$'; then
    armed="yes"
  fi
  [ "$armed" = "yes" ] || return 0

  log "Disarming xdebug (coroutine-teardown GPF class - HOST-5 Q8, owner ruling)"
  if command -v phpdismod >/dev/null 2>&1; then
    if phpdismod -v ALL -s ALL xdebug >/dev/null 2>&1; then
      info "phpdismod xdebug completed for all versions/SAPIs."
    else
      warn "phpdismod xdebug exited non-zero (permissions?) - continuing with conf.d sweep."
    fi
  else
    warn "phpdismod not found - removing the visible conf.d enablement directly."
  fi
  # phpdismod manages only mods-available symlinks; the installer-generated
  # zz-xdebug.ini is a plain file it cannot know about. Sweep whatever still
  # exists in the scan dir this run can see.
  if [ -n "$confd" ]; then
    for entry in "$confd"/*xdebug*.ini; do
      [ -e "$entry" ] || continue
      if rm -f "$entry" 2>/dev/null; then
        info "Removed xdebug enablement: $entry"
      else
        incomplete="yes"
        warn "Could not remove $entry - remove it manually, then restart the hub."
      fi
    done
  fi
  if [ "$incomplete" = "yes" ]; then
    warn "NOTICE: xdebug disarm is INCOMPLETE on this host - an enablement could not be removed (see the warnings above). Finish it manually and restart the hub; leaving it armed re-introduces the coroutine-teardown GPF class (HOST-5 Q8)."
    return 0
  fi
  warn "NOTICE: xdebug was armed on this host and is now dis-armed (conf.d enablement removed; the package stays installed - not purged, by design). The production path never re-arms it: with swoole, an active xdebug faults at coroutine teardown with a general protection fault inside xdebug.so - the ONLY demonstrated production fault generator in the whole swoole-era evidence set (HOST-5 Q6/Q8; class verified dead on the live host by HOST-6). If you genuinely need xdebug for LOCAL debugging, re-enable it deliberately (phpenmod xdebug) and restart the services."
}

# Preflight: Workerman needs process-control / posix / socket primitives that
# some hardened php.ini setups disable. Fail loudly (and early) if any are
# listed in disable_functions so the operator gets an actionable message
# instead of a cryptic runtime crash.
phlix_check_disabled_functions() {
  local disabled missing="" fn
  disabled="$(php -r 'echo (string) ini_get("disable_functions");' 2>/dev/null)"
  for fn in pcntl_fork pcntl_wait pcntl_signal pcntl_alarm pcntl_async_signals \
            posix_getpid posix_kill posix_setuid posix_setgid \
            proc_open proc_close proc_get_status proc_terminate \
            exec shell_exec \
            stream_socket_server stream_socket_client stream_socket_accept; do
    case ",${disabled//[[:space:]]/}," in
      *",${fn},"*) missing="${missing:+$missing }$fn" ;;
    esac
  done
  if [ -n "$missing" ]; then
    die "PHP disable_functions blocks functions Workerman requires: ${missing}.
    Remove them from the 'disable_functions' directive in your php.ini
    (and php-fpm pool config if present) before installing Phlix.
    Workerman needs pcntl_*, posix_*, proc_*, exec/shell_exec and
    stream_socket_* to fork workers and manage sockets."
  fi
  info "disable_functions preflight passed (no required functions disabled)."
}

# ---------------------------------------------------------------------------
# Kernel / resource tuning
# ---------------------------------------------------------------------------
# Implements the applicable parts of Workerman's kernel-optimization appendix:
#   https://www.workerman.net/doc/workerman/appendices/kernel-optimization.html
#
# Run on BOTH fresh install and `--update`, so an install that predates this
# function picks the tuning up on the next update. Idempotent by construction:
# we own two drop-in files outright and rewrite them wholesale rather than
# editing /etc/sysctl.conf or /etc/security/limits.conf (shared with the distro
# and with other packages).
#
# The sysctl drop-in is byte-identical to the one phlix-server writes, but each
# installer owns its own filename — the two services are commonly co-located on
# one box, and a shared file would be deleted by whichever uninstall ran first.
#
# NOTE ON nofile: the limits.conf half is PAM-only and therefore does NOT
# affect the daemon — systemd ignores /etc/security/limits.conf entirely. The
# daemon's file-descriptor ceiling comes from LimitNOFILE= in the unit (see the
# unit template in section 6 and the `--update` retrofit in do_update).
PHLIX_SYSCTL_FILE="/etc/sysctl.d/99-phlix-hub-net.conf"
PHLIX_LIMITS_FILE="/etc/security/limits.d/99-phlix-hub.conf"
PHLIX_LOGROTATE_FILE="/etc/logrotate.d/phlix-hub-workerman"

# $1 (optional): the account to grant the PAM nofile limits to. Defaults to
# $SERVICE_USER. do_update passes the User= parsed out of the live unit, which
# can differ (older installs run as www-data) — it is passed as an ARGUMENT
# rather than by reassigning the global, because $SERVICE_USER is also read by
# the chown/permission steps around the call site and moving it there would
# silently re-target them.
phlix_apply_kernel_tuning() {
  local limits_user="${1:-$SERVICE_USER}"

  # Containers (docker/LXC) get a read-only or namespaced /proc/sys. Tuning is
  # the host's job there, so detect and skip rather than failing the install.
  if [ ! -w /proc/sys/net/core/somaxconn ] 2>/dev/null; then
    warn "/proc/sys is not writable (container?) — skipping kernel tuning."
    warn "Apply these on the HOST instead: see $PHLIX_SYSCTL_FILE in the repo docs."
    return 0
  fi

  log "Applying kernel network tuning ($PHLIX_SYSCTL_FILE)"
  mkdir -p "$(dirname "$PHLIX_SYSCTL_FILE")"
  cat > "$PHLIX_SYSCTL_FILE" <<'SYSCTL_EOF'
# Managed by phlix-hub scripts/install.sh — rewritten on every --update.
# Local edits WILL be lost; put operator overrides in a later-sorting file
# (e.g. /etc/sysctl.d/99-zz-local.conf).
#
# Source: https://www.workerman.net/doc/workerman/appendices/kernel-optimization.html
# Only the knobs that actually improve on a modern kernel's defaults are set
# here. The ones from that page we deliberately SKIP are listed at the bottom
# with the reason — please read it before "restoring" any of them.

# Accept-queue cap. The kernel silently clamps EVERY listen() backlog to this
# value, so without it Workerman's large backlog is truncated to the 4096
# default (visible as Send-Q=4096 on the listen sockets in `ss -ltn`).
net.core.somaxconn = 65535

# Half-open (SYN_RECV) queue depth. Absorbs connection bursts and SYN floods
# instead of dropping SYNs. Entries are allocated on demand, so a large cap
# costs nothing at idle.
net.ipv4.tcp_max_syn_backlog = 262144

# Per-CPU ingress queue between the NIC and the protocol stack. The 1000
# default is sized for 1GbE; raise it so bursts are queued, not dropped.
net.core.netdev_max_backlog = 30000

# Ephemeral port range for OUTBOUND sockets.
#
# This WIDENS the range. Count is (high - low + 1), so dropping the floor adds
# ports rather than removing them:
#     kernel default  32768-60999 = 28232 ports
#     this setting    16384-65535 = 49152 ports   (+20920, +74%)
#     Workerman page  10240-65000 = 54761 ports
#
# We stop at 16384 instead of the page's 10240 floor. That trades 5609 ports
# for keeping the whole registered-port band below 16384 free, so an ephemeral
# outbound socket can never squat on a port some other daemon on this box wants
# to bind later. It also keeps every port the hub listens on (2206, 8800,
# 8802-8805) outside the ephemeral range by construction — no
# net.ipv4.ip_local_reserved_ports entry needed. Going below 16384 would
# require one.
net.ipv4.ip_local_port_range = 16384 65535

# ---------------------------------------------------------------------------
# Deliberately NOT set (all four are on the Workerman page). Do not add them:
#
#   fs.file-max = 6815744
#     Modern kernels derive a far larger default from RAM. Writing the page's
#     value LOWERS the system-wide cap by orders of magnitude.
#
#   net.ipv4.tcp_max_tw_buckets = 20000
#     The kernel default is 262144. This is a CAP, not a target: once exceeded
#     the kernel destroys TIME_WAIT sockets early and logs "TCP: time wait
#     bucket table overflow". 20000 would be a 13x downgrade.
#
#   net.ipv4.tcp_tw_recycle = 0
#     REMOVED from Linux in 4.12 (2017). The key does not exist, and listing a
#     nonexistent key makes `sysctl --system` exit non-zero. It is also already
#     off by definition. (The page itself flags this.)
#
#   net.netfilter.nf_conntrack_max = 2621440
#     Only meaningful when a stateful firewall/NAT actually tracks this box's
#     traffic. Each entry pins ~376 B of unswappable kernel memory (~1 GB at
#     2.6M), and raising max WITHOUT also raising nf_conntrack_buckets just
#     lengthens the hash chains. Raise both, together, only if
#     /proc/sys/net/netfilter/nf_conntrack_count approaches nf_conntrack_max.
# ---------------------------------------------------------------------------
SYSCTL_EOF
  chmod 644 "$PHLIX_SYSCTL_FILE"

  # Apply just our file. Tolerate failure: a hardened/containerised kernel may
  # refuse individual keys, and that must not abort an otherwise good install.
  if sysctl -p "$PHLIX_SYSCTL_FILE" >/dev/null 2>&1; then
    info "sysctl applied: somaxconn=$(sysctl -n net.core.somaxconn 2>/dev/null)," \
         "syn_backlog=$(sysctl -n net.ipv4.tcp_max_syn_backlog 2>/dev/null)," \
         "netdev_backlog=$(sysctl -n net.core.netdev_max_backlog 2>/dev/null)"
  else
    warn "sysctl -p $PHLIX_SYSCTL_FILE reported an error — values may not be live."
    warn "Re-check with: sysctl -p $PHLIX_SYSCTL_FILE"
  fi

  # PAM limits: covers LOGIN SHELLS and hand-run CLI scripts. It does NOT cover
  # the systemd service — that is LimitNOFILE= in the unit.
  log "Applying PAM nofile limits ($PHLIX_LIMITS_FILE)"
  mkdir -p "$(dirname "$PHLIX_LIMITS_FILE")"
  cat > "$PHLIX_LIMITS_FILE" <<LIMITS_EOF
# Managed by phlix-hub scripts/install.sh — rewritten on every --update.
#
# PAM-only: applies to login shells and CLI invocations, NOT to the phlix-hub
# systemd unit (systemd never reads limits.conf — the daemon's ceiling is
# LimitNOFILE= in /etc/systemd/system/phlix-hub.service).
#
# Soft is 65536 rather than the hard value: a very large SOFT limit makes any
# tool that still loops 0..RLIMIT_NOFILE to close inherited descriptors crawl.
# Anything that needs more can raise itself to the hard limit with ulimit -n.
root                soft    nofile  65536
root                hard    nofile  1048576
${limits_user}      soft    nofile  65536
${limits_user}      hard    nofile  1048576
LIMITS_EOF
  chmod 644 "$PHLIX_LIMITS_FILE"
  info "PAM nofile: soft 65536 / hard 1048576 for root and '$limits_user'."
}

# Workerman's own log gets the rotation the five Monolog channels do internally.
# start.php pins Worker::$logFile to <install>/.logs/workerman.log and Workerman
# only ever appends — without this drop-in it is the one log file on the box
# that grows without ceiling (a repeating listen error fills it within days).
# Idempotent like the tuning halves: we own the file outright and rewrite it.
phlix_apply_workerman_logrotate() {
  log "Applying workerman.log rotation ($PHLIX_LOGROTATE_FILE)"
  mkdir -p "$(dirname "$PHLIX_LOGROTATE_FILE")"
  cat > "$PHLIX_LOGROTATE_FILE" <<LOGROTATE_EOF
# Managed by phlix-hub scripts/install.sh — rewritten on every --update.
#
# The hub writes six log files; five rotate themselves BY DATE (the Monolog
# channels in config/logger.php keep 30 files each) but have no byte ceiling
# inside a day, and Workerman's own log (start.php pins Worker::$logFile into
# this install's .logs/ directory) appends forever. One glob covers all of
# them (the dated Monolog files app-YYYY-MM-DD.log etc. and workerman.log), so
# worst-case disk is computable: <= (rotate + 1) x maxsize per live file.
# Logrotate's own rotated copies (*.log.N[.gz]) do not match the *.log glob,
# so once Monolog deletes a dated base file (30 days) its rotated copies would
# be ORPHANED, outside every policy, forever. The lastaction below sweeps them:
# a rotated copy is at most rotate(8) x weekly = 56 days old while its base
# lives, so anything older than 60 days is an orphan (or ancient) and is
# deleted. That makes the disk bound strict: live files <= (rotate + 1) x
# maxsize each, orphans live <= 60 days after their last rotation.
#
# copytruncate is MANDATORY, not a preference: the master opens the file once
# and every forked worker inherits that fd, so a rename+create rotation would
# leave the whole daemon appending to the rotated-away inode until restart
# (the live log looks frozen while the .1 file never stops growing).
#
# maxsize, not size: the man page is explicit that `size` is mutually
# exclusive with the time interval — with it, the weekly mark below would be
# dead and a quiet-but-old log would never rotate at all. `maxsize`
# considers BOTH size and age: the file rotates on its weekly mark, and just
# as readily on any logrotate run that finds it past the threshold, bounding
# worst-case growth by the cron cadence.
${INSTALL_PATH}/.logs/*.log {
    weekly
    rotate 8
    maxsize 64M
    missingok
    notifempty
    compress
    delaycompress
    copytruncate
    sharedscripts
    lastaction
        /usr/bin/find ${INSTALL_PATH}/.logs -maxdepth 1 -type f -name '*.log.[0-9]*' -mtime +60 -delete
    endscript
}
LOGROTATE_EOF
  chmod 644 "$PHLIX_LOGROTATE_FILE"
  info ".logs/*.log: weekly / maxsize 64M / rotate 8 / copytruncate; orphaned *.log.N[.gz] older than 60d swept."
}

# MySQL/MariaDB connection-ceiling drop-in. Candidate config dirs, first
# existing wins: Debian/Ubuntu MySQL (mysql.conf.d), Debian/Ubuntu MariaDB
# (mariadb.conf.d), RHEL/Fedora/Arch MariaDB+MySQL (/etc/my.cnf.d), and the
# generic Debian conf.d. The file name sorts last (zz-) so it wins over the
# distro defaults. Idempotent: the file is only rewritten (and the server only
# restarted) when its content actually changes. No known layout: warn loudly
# instead of silently leaving the stock ceiling (the hub also logs an ERROR at
# boot when pool demand meets max_connections).
PHLIX_MYSQL_CEILING_FILE_NAME="zz-phlix-hub.cnf"
PHLIX_MYSQL_CONF_DIRS="/etc/mysql/mysql.conf.d /etc/mysql/mariadb.conf.d /etc/my.cnf.d /etc/mysql/conf.d"
PHLIX_MYSQL_CEILING_CONTENT='[mysqld]
max_connections = 300'

phlix_apply_mysql_ceiling() {
  local dir="" d want have file
  for d in $PHLIX_MYSQL_CONF_DIRS; do
    [ -d "$d" ] && { dir="$d"; break; }
  done
  if [ -z "$dir" ]; then
    warn "No MySQL/MariaDB config directory found (looked in: $PHLIX_MYSQL_CONF_DIRS); max_connections left at the server default. Set max_connections >= 300 yourself if you run several relay workers."
    return 0
  fi
  file="$dir/$PHLIX_MYSQL_CEILING_FILE_NAME"
  want="$PHLIX_MYSQL_CEILING_CONTENT"
  have=""
  [ -f "$file" ] && have="$(cat "$file" 2>/dev/null)"
  if [ "$have" = "$want" ]; then
    info "max_connections drop-in already current ($file); no restart needed."
    return 0
  fi
  printf '%s\n' "$want" > "$file"
  chmod 644 "$file"
  info "Wrote $file (max_connections = 300); restarting the database server."
  systemctl restart mysql >/dev/null 2>&1 \
    || systemctl restart mysqld >/dev/null 2>&1 \
    || systemctl restart mariadb >/dev/null 2>&1 || true
}

# Uninstall half: remove the drop-in from EVERY candidate dir (an install may
# have used any of them). Deliberately no restart — other databases on this
# server may be in use and the raised ceiling is harmless; it lapses at the
# next restart.
phlix_remove_mysql_ceiling() {
  local d f
  for d in $PHLIX_MYSQL_CONF_DIRS; do
    f="$d/$PHLIX_MYSQL_CEILING_FILE_NAME"
    [ -f "$f" ] && { log "Removing database ceiling drop-in $f (takes effect at the next database restart)"; rm -f "$f"; }
  done
}

# Parse the User= line from a systemd unit. Empty when the file is absent
# or the directive is missing.
phlix_systemd_unit_user() {
  [ -f "$1" ] || { printf ''; return; }
  awk -F= '/^User=/{print $2; exit}' "$1" 2>/dev/null
}

# True when the other Phlix service is installed AND its systemd unit's
# User= matches the supplied name. Used by uninstall to refuse to remove a
# shared system user.
phlix_other_service_uses_user() {
  local our_user="$1" other_service="$2"
  local other_user
  other_user="$(phlix_systemd_unit_user "$other_service")"
  [ -n "$other_user" ] && [ "$other_user" = "$our_user" ]
}

# True when a username looks like a dedicated Phlix-created system account
# (vs. a shared OS account like www-data, root, daemon, nobody).
phlix_user_is_dedicated() {
  case "$1" in
    phlix|phlix-hub|phlix-server) return 0 ;;
    *) return 1 ;;
  esac
}

# ---------------------------------------------------------------------------
# TLS private-key group (C7)
#
# The relay worker (SERVICE_USER) must be able to read the relay TLS private
# key, and nobody else may. A dedicated system group owns the key material at
# mode 640; both the installer path and the certbot deploy hook converge on
# this shape, so a renewal can never restore a world-readable key again.
# Existing daemons pick the supplementary group up at their next restart
# (systemd resolves groups when spawning the unit).
# ---------------------------------------------------------------------------
phlix_ensure_tls_group() {
  getent group phlix-tls >/dev/null 2>&1 || groupadd --system phlix-tls

  if id "$SERVICE_USER" >/dev/null 2>&1 \
    && ! id -nG "$SERVICE_USER" 2>/dev/null | grep -qx phlix-tls; then
    usermod -aG phlix-tls "$SERVICE_USER"
  fi
}

# ---------------------------------------------------------------------------
# Let's Encrypt cert permission fix
#
# Let's Encrypt's live/ directory is owned by root with mode 700, making
# certificates unreadable by the phlix-hub service user. This is fine for
# HAProxy (runs as root) but breaks the RelayWorker TLS on port 8802 (runs
# as SERVICE_USER). We fix perms after certbot runs so the relay can read
# the PEM files. Uses chmod because setfacl is not always available.
# ---------------------------------------------------------------------------
phlix_fix_letsencrypt_cert_perms() {
  local env_file="${1:-$ENV_FILE}"
  local relay_tls relay_cert relay_key

  # Read relay TLS config from env file.
  relay_tls="$(grep -m1 -E '^HUB_RELAY_TLS=' "$env_file" 2>/dev/null | cut -d= -f2- || true)"
  relay_cert="$(grep -m1 -E '^HUB_RELAY_TLS_CERT=' "$env_file" 2>/dev/null | cut -d= -f2- || true)"
  relay_key="$(grep -m1 -E '^HUB_RELAY_TLS_KEY=' "$env_file" 2>/dev/null | cut -d= -f2- || true)"

  # Only fix when relay TLS is enabled and certs are under /etc/letsencrypt.
  if [ "$relay_tls" != "true" ]; then
    return 0
  fi

  local cert_dir=""
  case "$relay_cert" in
    /etc/letsencrypt/live/*/fullchain.pem)
      cert_dir="$(dirname "$relay_cert")" ;;
    /etc/letsencrypt/live/*/cert.pem)
      cert_dir="$(dirname "$relay_cert")" ;;
  esac

  if [ -z "$cert_dir" ] || [ ! -d "$cert_dir" ]; then
    return 0
  fi

  # The path structure under /etc/letsencrypt/ is:
  #   live/<domain>/fullchain.pem -> ../../archive/<domain>/fullchainN.pem
  #   archive/<domain>/fullchainN.pem  (actual PEM files)
  #
  # All three levels need to be traversable (+x) by the service user:
  #   /etc/letsencrypt/live/         (drwx------ root - blocks traversal)
  #   /etc/letsencrypt/archive/       (drwx------ root - blocks traversal)
  #   /etc/letsencrypt/live/<domain>/ (drwx------ root - we chmod this)
  #   /etc/letsencrypt/archive/<domain>/ (drwx------ root - blocks traversal)
  # We also need +r on the PEM files themselves.

  local live_parent archive_parent domain_archive
  live_parent="$(dirname "$cert_dir")"          # e.g. /etc/letsencrypt/live
  archive_parent="/etc/letsencrypt/archive"       # parent of all domain archives
  domain_archive="$(readlink -f "$relay_cert")"   # resolve to actual archive file

  # Fix all directory levels: 755 so others (including service user) can traverse.
  chmod 755 "$live_parent"        2>/dev/null || true   # /etc/letsencrypt/live
  chmod 755 "$archive_parent"     2>/dev/null || true   # /etc/letsencrypt/archive
  chmod 755 "$cert_dir"           2>/dev/null || true   # /etc/letsencrypt/live/<domain>
  chmod 755 "$(dirname "$domain_archive")" 2>/dev/null || true  # /etc/letsencrypt/archive/<domain>

  # C7 (review hub__devops2): public cert material may be world-readable —
  # it is public. Private keys never are: the old 644 let any local account
  # (a co-installed phlix-server web user, a cron foothold) copy the hub TLS
  # key. The worker reads the key through group phlix-tls at mode 640.
  if [ -f "$relay_cert" ]; then
    chmod 644 "$relay_cert"
    chmod 644 "$(readlink -f "$relay_cert")" 2>/dev/null || true
  fi
  if [ -n "$relay_key" ] && [ -f "$relay_key" ]; then
    phlix_ensure_tls_group
    # chmod/chgrp dereference the live/ symlink onto the archive target;
    # the readlink leg covers non-symlink key paths.
    chmod 640 "$relay_key" 2>/dev/null || true
    chgrp phlix-tls "$relay_key" 2>/dev/null || true
    chmod 640 "$(readlink -f "$relay_key")" 2>/dev/null || true
    chgrp phlix-tls "$(readlink -f "$relay_key")" 2>/dev/null || true
  fi

  info "Fixed Let's Encrypt cert permissions for relay TLS (cert dir: $cert_dir)"
}

# ---------------------------------------------------------------------------
# Shared HAProxy management
#
# Both phlix-hub and phlix-server can be installed on the same host. Each
# install drops a fragment file into /etc/haproxy/phlix-managed/ and then
# a shared rebuilder assembles /etc/haproxy/haproxy.cfg from every
# fragment it finds. Uninstall removes one fragment and rebuilds — when
# the last fragment is gone, the pre-Phlix backup is restored (or the
# config is removed outright).
# ---------------------------------------------------------------------------
PHLIX_HAPROXY_MGR_DIR="/etc/haproxy/phlix-managed"
PHLIX_HAPROXY_CFG="/etc/haproxy/haproxy.cfg"
PHLIX_HAPROXY_BAK="/etc/haproxy/haproxy.cfg.pre-phlix.bak"
PHLIX_HAPROXY_CERTS_DIR="/etc/haproxy/certs"
PHLIX_HAPROXY_MARKER="# phlix-managed: rebuilt by phlix install scripts — do not edit"

# Consolidate older Phlix backup names into the shared one. Earlier
# revisions of these install scripts wrote `haproxy.cfg.phlix.bak`
# (phlix-hub) and `haproxy.cfg.phlix-server.bak` (phlix-server) — promote
# the first one found.
phlix_haproxy_migrate_backup() {
  if [ ! -f "$PHLIX_HAPROXY_BAK" ]; then
    for old in /etc/haproxy/haproxy.cfg.phlix.bak /etc/haproxy/haproxy.cfg.phlix-server.bak; do
      if [ -f "$old" ]; then
        mv "$old" "$PHLIX_HAPROXY_BAK"
        return 0
      fi
    done
  fi
  rm -f /etc/haproxy/haproxy.cfg.phlix.bak /etc/haproxy/haproxy.cfg.phlix-server.bak 2>/dev/null || true
}

# Extract one section (`fe_http` | `fe_https` | `backends`) from a fragment.
phlix_haproxy_extract_section() {
  awk -v target="$2" '
    /^## section: / { in_sec = ($3 == target) ? 1 : 0; next }
    /^## end$/      { in_sec = 0; next }
    in_sec          { print }
  ' "$1"
}

# Rebuild /etc/haproxy/haproxy.cfg from all *.cfg.fragment files in the
# manager dir. If none remain, restore the pre-Phlix backup or remove the
# file entirely.
phlix_haproxy_rebuild() {
  phlix_haproxy_migrate_backup

  local fragments=()
  if [ -d "$PHLIX_HAPROXY_MGR_DIR" ]; then
    while IFS= read -r -d '' f; do
      fragments+=("$f")
    done < <(find "$PHLIX_HAPROXY_MGR_DIR" -maxdepth 1 -name '*.cfg.fragment' -print0 2>/dev/null | sort -z)
  fi

  if [ ${#fragments[@]} -eq 0 ]; then
    if [ -f "$PHLIX_HAPROXY_BAK" ]; then
      mv "$PHLIX_HAPROXY_BAK" "$PHLIX_HAPROXY_CFG"
      info "Restored pre-Phlix HAProxy configuration."
    elif [ -f "$PHLIX_HAPROXY_CFG" ] \
         && grep -qE 'phlix-managed|^backend be_hub\b|^backend be_client_relay\b|^backend be_phlix_server\b' \
              "$PHLIX_HAPROXY_CFG" 2>/dev/null; then
      rm -f "$PHLIX_HAPROXY_CFG"
      info "Removed Phlix-managed HAProxy configuration (no pre-Phlix config to restore)."
    fi
    rmdir "$PHLIX_HAPROXY_MGR_DIR" 2>/dev/null || true
    return 0
  fi

  # First-time takeover: snapshot any pre-existing config.
  if [ -f "$PHLIX_HAPROXY_CFG" ] && [ ! -f "$PHLIX_HAPROXY_BAK" ] \
     && ! grep -qF "phlix-managed" "$PHLIX_HAPROXY_CFG" 2>/dev/null; then
    cp "$PHLIX_HAPROXY_CFG" "$PHLIX_HAPROXY_BAK"
  fi

  # --- fe_https bind selection (audit AUDIT-wildcard-cert-rotation.md §3.1) --
  # Collect annotated tls domains from EVERY project's fragment: the hub and
  # server installers share the `# Mode    : tls` + `# Domain  : <dom>` header
  # law, so one rebuild cures every annotated domain on the host.
  local tls_domains=() live_domains=() f dom mode
  for f in "${fragments[@]}"; do
    mode="$(sed -n 's/^# Mode[[:space:]]*: *//p' "$f" | head -n1)"
    [ "$mode" = "tls" ] || continue
    dom="$(sed -n 's/^# Domain[[:space:]]*: *//p' "$f" | head -n1)"
    case "$dom" in ''|'<none>') continue ;; esac
    tls_domains+=("$dom")
  done

  # MEASURE (never assume) whether this box's haproxy can bind the split
  # crt/key-file form against the certbot live/ symlinks.
  local shape="merged"
  if [ ${#tls_domains[@]} -gt 0 ] && phlix_haproxy_supports_tls_key_file; then
    shape="live"
  fi

  if [ "$shape" = "live" ]; then
    for dom in "${tls_domains[@]}"; do
      if [ -f "${PHLIX_LE_LIVE_DIR}/${dom}/fullchain.pem" ] \
         && [ -f "${PHLIX_LE_LIVE_DIR}/${dom}/privkey.pem" ]; then
        live_domains+=("$dom")
        # A live-bound domain's merge copy must not linger: it is exactly the
        # §3.1 stale-bytes artifact and would silently resurrect a dir bind on
        # the next pre-2.9-style rebuild.
        if [ -f "$PHLIX_HAPROXY_CERTS_DIR/${dom}.pem" ]; then
          rm -f "$PHLIX_HAPROXY_CERTS_DIR/${dom}.pem"
          info "Removed stale merge copy ${PHLIX_HAPROXY_CERTS_DIR}/${dom}.pem (live/ paths are bound directly)."
        fi
      elif [ -f "$PHLIX_HAPROXY_CERTS_DIR/${dom}.pem" ]; then
        warn "TLS fragment for ${dom} has no ${PHLIX_LE_LIVE_DIR}/${dom} material; the merged copy in ${PHLIX_HAPROXY_CERTS_DIR} stays as best-effort fallback — it goes stale if that cert rotates outside certbot on THIS host (§3.1 class)."
      fi
    done
  fi

  local dir_pems="no"
  if [ -d "$PHLIX_HAPROXY_CERTS_DIR" ] \
     && [ -n "$(find "$PHLIX_HAPROXY_CERTS_DIR" -maxdepth 1 -name '*.pem' -print -quit 2>/dev/null)" ]; then
    dir_pems="yes"
  fi

  # fe_https exists when there is something to bind: live material, or certs
  # in the legacy dir (stray copies, pre-2.9 merges, operator PEMs).
  local emit_https="no" https_binds=""
  if { [ "$shape" = "live" ] && [ ${#live_domains[@]} -gt 0 ]; } \
     || [ "$dir_pems" = "yes" ]; then
    emit_https="yes"
    https_binds="$(phlix_haproxy_render_https_binds "$shape" "$PHLIX_HAPROXY_CERTS_DIR" "$dir_pems" ${live_domains[@]+"${live_domains[@]}"})"
  fi

  {
    printf '%s\n' "$PHLIX_HAPROXY_MARKER"
    cat <<'BASE'
# Per-project sections under /etc/haproxy/phlix-managed/*.cfg.fragment.
# Stop Phlix from managing this file by running --uninstall on every
# installed Phlix project.

global
    log /dev/log local0
    maxconn 4096
    tune.ssl.default-dh-param 2048

defaults
    log     global
    mode    http
    option  httplog
    option  forwardfor
    timeout connect 5s
    timeout client  1h
    timeout server  1h
    timeout tunnel  1h

frontend fe_http
    bind :80
    # ACME HTTP-01 challenges for Phlix-managed certs (audit §3.4): renewals
    # authenticate against the RUNNING proxy from /var/www/phlix-acme (see
    # /etc/cron.d/phlix-hub-certbot), so a renewal is a content swap + reload,
    # never a connection tear. `http-request return file` needs HAProxy >= 2.2;
    # the Phlix support matrix ships >= 2.9 (off-matrix ancient hosts fail the
    # haproxy -c validation at reload — loudly, at install time).
    # The token regex is an anchored SINGLE segment over [A-Za-z0-9._~-]: no
    # slash, no percent — traversal out of the webroot is structurally
    # impossible; anything else under the ACME path gets a plain 404.
    acl is_acme path_beg /.well-known/acme-challenge/
    acl acme_safe path_reg ^/\.well-known/acme-challenge/[A-Za-z0-9._~-]+$
    http-request return file "/var/www/phlix-acme%[path]" status 200 content-type "text/plain" if is_acme acme_safe
    http-request return status 404 content-type "text/plain" string "not an ACME token\n" if is_acme
BASE

    local f section
    for f in "${fragments[@]}"; do
      section="$(phlix_haproxy_extract_section "$f" fe_http)"
      if [ -n "$section" ]; then
        printf '\n    # --- %s ---\n%s\n' "$(basename "$f" .cfg.fragment)" "$section"
      fi
    done

    printf '\n    default_backend be_phlix_default\n'

    if [ "$emit_https" = "yes" ]; then
      # Bind lines come from phlix_haproxy_render_https_binds (shape-selected
      # live/ split binds, legacy dir bind, or both — see §3.1 block above).
      printf '\nfrontend fe_https\n%s\n    http-request set-header X-Forwarded-Proto https\n' "$https_binds"
      for f in "${fragments[@]}"; do
        section="$(phlix_haproxy_extract_section "$f" fe_https)"
        if [ -n "$section" ]; then
          printf '\n    # --- %s ---\n%s\n' "$(basename "$f" .cfg.fragment)" "$section"
        fi
      done

      printf '\n    default_backend be_phlix_default\n'
    fi

    cat <<'DEFAULT_BACKEND'

backend be_phlix_default
    http-request return status 404 content-type "text/plain" string "No Phlix backend matched.\n"
DEFAULT_BACKEND

    for f in "${fragments[@]}"; do
      section="$(phlix_haproxy_extract_section "$f" backends)"
      if [ -n "$section" ]; then
        printf '\n# === %s backends ===\n%s\n' "$(basename "$f" .cfg.fragment)" "$section"
      fi
    done
  } > "$PHLIX_HAPROXY_CFG"
}

# RFC 1123 hostname test (letters, digits, hyphens, dots; optional trailing
# dot; labels cannot start/end with a hyphen). Every value interpolated into
# the managed HAProxy fragment passes this — a newline or space there would
# write operator-unintended config lines into the fronted front-end.
phlix_valid_hostname() {
  local re='^[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?)*\.?$'
  [[ "$1" =~ $re ]]
}

# Write the phlix-hub fragment. Args: <mode tls|http> <domain or empty>
phlix_haproxy_write_fragment_hub() {
  local mode="$1" dom="$2"
  # Choke-point guard (R-HUB-11, review M-HUB-11__r1 m3): ${dom} lands
  # VERBATIM in the `hdr(host) -i ${dom}` acl lines below. The interactive
  # path validates at the prompt; the migrate path feeds this from
  # HUB_PUBLIC_DOMAIN in $ENV_FILE — an operator-editable file — so the
  # writer itself refuses anything that is not a plain hostname. Blank
  # (no-domain) stays legal: it selects the unguarded route variant.
  [ -z "$dom" ] || phlix_valid_hostname "$dom" \
    || die "Refusing to write the HAProxy fragment: '${dom}' is not a valid hostname (letters, digits, hyphens, dots)."
  mkdir -p "$PHLIX_HAPROXY_MGR_DIR"
  local fragment="$PHLIX_HAPROXY_MGR_DIR/phlix-hub.cfg.fragment"
  {
    cat <<EOF
# Phlix Hub HAProxy fragment — managed by phlix-hub install.sh
# Project : phlix-hub
# Mode    : ${mode}
# Domain  : ${dom:-<none>}
# Written : $(date -u +%FT%TZ)

EOF
    if [ "$mode" = "tls" ] && [ -n "$dom" ]; then
      cat <<EOF
## section: fe_http
    acl is_phlix_hub_host hdr(host) -i ${dom}
    redirect scheme https code 301 if is_phlix_hub_host
## end

## section: fe_https
    acl is_phlix_hub_host hdr(host) -i ${dom}
    use_backend be_hub_client_relay if is_phlix_hub_host { path_beg /client/ }
    use_backend be_hub_syncplay if is_phlix_hub_host { path_beg /syncplay/ }
    use_backend be_hub_federation if is_phlix_hub_host { path_beg /relay/federation/ }
    use_backend be_hub if is_phlix_hub_host
## end

EOF
    elif [ -n "$dom" ]; then
      cat <<EOF
## section: fe_http
    acl is_phlix_hub_host hdr(host) -i ${dom}
    use_backend be_hub_client_relay if is_phlix_hub_host { path_beg /client/ }
    use_backend be_hub_syncplay if is_phlix_hub_host { path_beg /syncplay/ }
    use_backend be_hub_federation if is_phlix_hub_host { path_beg /relay/federation/ }
    use_backend be_hub if is_phlix_hub_host
## end

EOF
    else
      cat <<EOF
## section: fe_http
    use_backend be_hub_client_relay if { path_beg /client/ }
    use_backend be_hub_syncplay if { path_beg /syncplay/ }
    use_backend be_hub_federation if { path_beg /relay/federation/ }
    use_backend be_hub
## end

EOF
    fi

    cat <<EOF
## section: backends
backend be_hub
    server hub 127.0.0.1:${HUB_PORT}
backend be_hub_client_relay
    server clientrelay 127.0.0.1:${CLIENT_RELAY_PORT}
backend be_hub_syncplay
    server syncplay 127.0.0.1:${SYNCPLAY_PORT}
backend be_hub_federation
    server federation 127.0.0.1:${FEDERATION_PORT}
## end
EOF
  } > "$fragment"
}

# Seed the ui WebSocket seam env (R-HUB-13, review M-HUB-11__r2 seam-rider):
# SharedUiController reads HUB_WS_URL / HUB_WS_PATH into the shell's
# window.__PHLIX__.wsUrl/wsPath bootstrap, and seam-aware @phlix/ui clients
# then dial the managed /syncplay/ route instead of the legacy direct :8804
# form. A domain-bound managed install HAS that route (the fragment above
# routes it), so the installer now emits the pair automatically — the scheme
# follows the FINAL TLS state (certbot may have failed by call time), which
# is why this runs after the certbot chain, not from the env heredoc.
# Blank-domain managed installs and --no-proxy boxes are never seeded:
# there the installer cannot name an origin clients actually reach, and the
# documented direct-port path (with the hand-set door) stays the law.
# phlix_ensure_env_key leaves an operator's non-empty value untouched. The
# hostname re-check is defense in depth mirroring the fragment writer's
# choke guard; unreachable today (that writer has already died on a bad
# $DOMAIN before this call), a silently skipped seed = legacy behavior.
# Args: <mode tls|http> <domain or empty>
phlix_ensure_syncplay_seam_env_hub() {
  local mode="$1" dom="$2"
  [ -n "$dom" ] || return 0
  phlix_valid_hostname "$dom" || return 0
  local scheme="ws"
  [ "$mode" = "tls" ] && scheme="wss"
  phlix_ensure_env_key "$ENV_FILE" HUB_WS_URL "${scheme}://${dom}" \
    "Explicit WS base origin for the ui seam (window.__PHLIX__.wsUrl); grammar per README env table."
  phlix_ensure_env_key "$ENV_FILE" HUB_WS_PATH "/syncplay" \
    "Socket base path for the ui seam (window.__PHLIX__.wsPath); the managed route this install built."
}

# Validate and reload haproxy (used after every rebuild).
phlix_haproxy_reload() {
  [ "$SKIP_HAPROXY" = "yes" ] && return 0
  command -v haproxy >/dev/null 2>&1 || return 0
  if [ ! -f "$PHLIX_HAPROXY_CFG" ]; then
    # No managed config — make sure haproxy is stopped.
    systemctl stop haproxy >/dev/null 2>&1 || true
    systemctl disable haproxy >/dev/null 2>&1 || true
    return 0
  fi
  if ! haproxy -c -f "$PHLIX_HAPROXY_CFG" >/dev/null 2>&1; then
    haproxy -c -f "$PHLIX_HAPROXY_CFG" || true
    die "HAProxy config validation failed — see message above."
  fi
  systemctl enable haproxy >/dev/null 2>&1 || true
  systemctl reload haproxy >/dev/null 2>&1 || systemctl restart haproxy
}

# Convert an older (pre-fragment) phlix-hub install into the fragment-based
# layout. Idempotent: returns 0 if the fragment already exists or there's no
# Phlix-managed HAProxy state to convert.
phlix_haproxy_migrate_if_needed_hub() {
  [ "$SKIP_HAPROXY" = "yes" ] && return 0
  [ -f "$PHLIX_HAPROXY_MGR_DIR/phlix-hub.cfg.fragment" ] && return 0
  [ -f /etc/haproxy/haproxy.cfg ] || return 0
  # Legacy install marker: the old install.sh hard-coded backend be_hub.
  if ! grep -qE '^backend be_hub\b' /etc/haproxy/haproxy.cfg 2>/dev/null \
     && ! grep -qF "phlix-managed" /etc/haproxy/haproxy.cfg 2>/dev/null; then
    return 0
  fi

  log "Migrating phlix-hub HAProxy config to the fragment-based layout"

  local migrated_domain="" migrated_mode="http"
  if [ -f "$ENV_FILE" ]; then
    migrated_domain="$(grep -m1 -E '^HUB_PUBLIC_DOMAIN=' "$ENV_FILE" 2>/dev/null | cut -d= -f2- || true)"
  fi
  if [ -n "$migrated_domain" ] && [ -f "/etc/haproxy/certs/${migrated_domain}.pem" ]; then
    migrated_mode="tls"
  fi
  info "Detected mode: $migrated_mode (domain: ${migrated_domain:-<none>})"

  phlix_haproxy_write_fragment_hub "$migrated_mode" "$migrated_domain"
  phlix_haproxy_rebuild
  phlix_haproxy_reload
  info "HAProxy migrated. The legacy snapshot was renamed to $PHLIX_HAPROXY_BAK."
}

# ---------------------------------------------------------------------------
# Uninstall
# ---------------------------------------------------------------------------
do_uninstall() {
  log "Phlix Hub uninstaller"

  # Prefer the install path recorded in the systemd unit (the operator may
  # have used a non-default --install-path on the original run). An explicit
  # --install-path flag on this invocation overrides everything.
  local svc_workdir=""
  if [ -f "$SERVICE_FILE" ] && [ "$INSTALL_PATH" = "/opt/phlix-hub" ]; then
    svc_workdir="$(awk -F= '/^WorkingDirectory=/{print $2; exit}' "$SERVICE_FILE" 2>/dev/null || true)"
    [ -n "$svc_workdir" ] && INSTALL_PATH="$svc_workdir"
  fi

  # Pull DB / domain details from the env file when present so we can clean
  # up matching MySQL grants and HAProxy/Let's Encrypt artefacts.
  local env_db_name="" env_db_user="" env_db_host="" env_domain=""
  if [ -f "$ENV_FILE" ]; then
    env_db_name="$(awk -F= '/^HUB_DB_NAME=/{print $2; exit}' "$ENV_FILE")"
    env_db_user="$(awk -F= '/^HUB_DB_USER=/{print $2; exit}' "$ENV_FILE")"
    env_db_host="$(awk -F= '/^HUB_DB_HOST=/{print $2; exit}' "$ENV_FILE")"
    env_domain="$(awk -F= '/^HUB_PUBLIC_DOMAIN=/{print $2; exit}'  "$ENV_FILE")"
  fi
  # Flags win over env values; otherwise use the env value (then defaults).
  local U_DB_NAME="${env_db_name:-$DB_NAME}"
  local U_DB_USER="${env_db_user:-$DB_USER}"
  local U_DB_HOST="${env_db_host:-$DB_HOST}"
  local U_DOMAIN="${DOMAIN:-$env_domain}"

  # Detect artefacts.
  local found=0
  local svc="" envf="" instdir=""
  local hap_fragment="" hap_other_fragments="no" hap_backup="" hapcert=""
  local cron="" hook="" le_dir=""
  [ -f "$SERVICE_FILE" ] && svc="$SERVICE_FILE" && found=1
  [ -f "$ENV_FILE" ]     && envf="$ENV_FILE"   && found=1
  [ -d "$INSTALL_PATH" ] && instdir="$INSTALL_PATH" && found=1
  if [ -f "$PHLIX_HAPROXY_MGR_DIR/phlix-hub.cfg.fragment" ]; then
    hap_fragment="$PHLIX_HAPROXY_MGR_DIR/phlix-hub.cfg.fragment"; found=1
  fi
  # Note whether any *other* Phlix project fragments would remain, so the
  # summary can say "rebuilt" vs "removed entirely".
  if [ -d "$PHLIX_HAPROXY_MGR_DIR" ] \
     && [ -n "$(find "$PHLIX_HAPROXY_MGR_DIR" -maxdepth 1 -name '*.cfg.fragment' \
                  ! -name 'phlix-hub.cfg.fragment' -print -quit 2>/dev/null)" ]; then
    hap_other_fragments="yes"
  fi
  # Pre-Phlix backup (new shared name + legacy hub-specific name).
  for b in "$PHLIX_HAPROXY_BAK" /etc/haproxy/haproxy.cfg.phlix.bak; do
    [ -f "$b" ] && hap_backup="$b" && break
  done
  if [ -n "$U_DOMAIN" ] && [ -f "/etc/haproxy/certs/${U_DOMAIN}.pem" ]; then
    hapcert="/etc/haproxy/certs/${U_DOMAIN}.pem"; found=1
  fi
  [ -f /etc/cron.d/phlix-hub-certbot ] \
      && cron="/etc/cron.d/phlix-hub-certbot" && found=1
  [ -f /etc/letsencrypt/renewal-hooks/deploy/phlix-haproxy.sh ] \
      && hook="/etc/letsencrypt/renewal-hooks/deploy/phlix-haproxy.sh" && found=1
  if [ -n "$U_DOMAIN" ] && [ -d "/etc/letsencrypt/live/${U_DOMAIN}" ]; then
    le_dir="/etc/letsencrypt/live/${U_DOMAIN}"; found=1
  fi

  # Database lookup is best-effort: requires mysql client + running server.
  local has_db="no"
  if [ -n "$U_DB_NAME" ] && command -v mysql >/dev/null 2>&1; then
    if mysql -N -e "SHOW DATABASES LIKE '${U_DB_NAME}';" 2>/dev/null \
         | grep -qx "${U_DB_NAME}"; then
      has_db="yes"; found=1
    fi
  fi

  # Detect the actual service user this install was running as (defaults
  # to the discovered systemd unit's User=, falling back to the current
  # default).
  local svc_user=""
  if [ -n "$svc" ]; then
    svc_user="$(phlix_systemd_unit_user "$svc")"
  fi
  [ -n "$svc_user" ] || svc_user="$SERVICE_USER"
  local svc_user_present="no"
  id -u "$svc_user" >/dev/null 2>&1 && svc_user_present="yes" && found=1

  if [ "$found" -eq 0 ]; then
    info "No Phlix Hub artefacts found — nothing to uninstall."
    return 0
  fi

  echo
  log "Found the following Phlix Hub artefacts:"
  [ -n "$svc" ]                  && info " - systemd service      : $svc"
  [ -n "$envf" ]                 && info " - environment file     : $envf"
  [ -n "$instdir" ]              && info " - install directory    : $instdir"
  if [ "$svc_user_present" = "yes" ]; then
    if phlix_other_service_uses_user "$svc_user" /etc/systemd/system/phlix-server.service; then
      info " - service user         : $svc_user (shared with phlix-server — will NOT be removed)"
    elif ! phlix_user_is_dedicated "$svc_user"; then
      info " - service user         : $svc_user (shared OS account — will NOT be removed)"
    else
      info " - service user         : $svc_user (dedicated; removable with --purge or interactive confirm)"
    fi
  fi
  [ "$has_db" = "yes" ]          && info " - MySQL database       : ${U_DB_NAME} (user '${U_DB_USER}'@'${U_DB_HOST}')"
  if [ -n "$hap_fragment" ]; then
    if [ "$hap_other_fragments" = "yes" ]; then
      info " - HAProxy fragment     : $hap_fragment (will be removed; haproxy.cfg rebuilt for remaining Phlix projects)"
    elif [ -n "$hap_backup" ]; then
      info " - HAProxy fragment     : $hap_fragment (last Phlix fragment; pre-Phlix config restored from $hap_backup)"
    else
      info " - HAProxy fragment     : $hap_fragment (last Phlix fragment; haproxy.cfg removed entirely)"
    fi
  fi
  [ -n "$hapcert" ]              && info " - HAProxy TLS cert     : $hapcert"
  [ -n "$hook" ]                 && info " - Certbot deploy hook  : $hook"
  [ -n "$cron" ]                 && info " - Certbot renewal cron : $cron"
  [ -n "$le_dir" ]               && info " - Let's Encrypt cert   : $le_dir"
  echo

  # Destructive opt-ins (DB drop, cert delete). --purge says yes to both;
  # otherwise we only ask interactively. -y alone keeps the data.
  local drop_db="no"
  if [ "$has_db" = "yes" ]; then
    if [ "$PURGE" = "yes" ]; then
      drop_db="yes"
    elif [ "$ASSUME_YES" != "yes" ] && [ "$INTERACTIVE" = "yes" ] && [ -e /dev/tty ]; then
      confirm "Drop MySQL database '${U_DB_NAME}' and user '${U_DB_USER}'@'${U_DB_HOST}'? (DATA LOSS)" \
        && drop_db="yes"
    fi
  fi

  local revoke_cert="no"
  if [ -n "$le_dir" ]; then
    if [ "$PURGE" = "yes" ]; then
      revoke_cert="yes"
    elif [ "$ASSUME_YES" != "yes" ] && [ "$INTERACTIVE" = "yes" ] && [ -e /dev/tty ]; then
      confirm "Delete Let's Encrypt certificate for '${U_DOMAIN}' via 'certbot delete'?" \
        && revoke_cert="yes"
    fi
  fi

  # Opt-in to system-user removal. Only offered when the user is dedicated
  # (phlix / phlix-hub / phlix-server) AND the other Phlix project isn't
  # also using it.
  local drop_user="no"
  if [ "$svc_user_present" = "yes" ] \
     && phlix_user_is_dedicated "$svc_user" \
     && ! phlix_other_service_uses_user "$svc_user" /etc/systemd/system/phlix-server.service; then
    if [ "$PURGE" = "yes" ]; then
      drop_user="yes"
    elif [ "$ASSUME_YES" != "yes" ] && [ "$INTERACTIVE" = "yes" ] && [ -e /dev/tty ]; then
      confirm "Delete the dedicated system user '$svc_user'?" \
        && drop_user="yes"
    fi
  fi

  [ "$has_db" = "yes" ] && { [ "$drop_db"     = "yes" ] && info "Will DROP database '${U_DB_NAME}' and user '${U_DB_USER}'@'${U_DB_HOST}'." \
                                                       || info "Will KEEP MySQL database and user."; }
  [ -n "$le_dir" ]      && { [ "$revoke_cert" = "yes" ] && info "Will DELETE Let's Encrypt certificate '${U_DOMAIN}'." \
                                                       || info "Will KEEP Let's Encrypt certificate '${U_DOMAIN}'."; }
  if [ "$svc_user_present" = "yes" ] && phlix_user_is_dedicated "$svc_user" \
     && ! phlix_other_service_uses_user "$svc_user" /etc/systemd/system/phlix-server.service; then
    [ "$drop_user" = "yes" ] && info "Will DELETE system user '$svc_user'." \
                             || info "Will KEEP system user '$svc_user'."
  fi
  echo

  # Final gate. Piped/non-interactive runs require explicit -y.
  if [ "$ASSUME_YES" != "yes" ]; then
    if [ "$INTERACTIVE" = "yes" ] && [ -e /dev/tty ]; then
      confirm "Proceed with uninstall?" || die "Aborted by user."
    else
      die "Refusing to uninstall non-interactively without -y."
    fi
  fi

  # ---- Execute ----

  # 1. systemd
  if [ -n "$svc" ]; then
    log "Stopping and removing phlix-hub service"
    systemctl stop phlix-hub      >/dev/null 2>&1 || true
    systemctl disable phlix-hub   >/dev/null 2>&1 || true
    rm -f "$svc"
    systemctl daemon-reload       >/dev/null 2>&1 || true
  fi

  # 2. HAProxy fragment + rebuild. Removing this project's fragment and
  # rebuilding will either drop the phlix-hub frontend/backend (other Phlix
  # projects remain) or restore the pre-Phlix config / delete the file
  # outright (we were the last fragment).
  if [ -n "$hap_fragment" ]; then
    log "Removing HAProxy fragment and rebuilding shared config"
    rm -f "$hap_fragment"
    # Also remove the cert PEM before rebuild so fe_https is dropped if it
    # was the only one.
    [ -n "$hapcert" ] && { log "Removing HAProxy TLS certificate"; rm -f "$hapcert"; }
    phlix_haproxy_rebuild
    phlix_haproxy_reload
  else
    # Cert PEM may still exist even if the fragment didn't (partial install).
    [ -n "$hapcert" ] && { log "Removing HAProxy TLS certificate"; rm -f "$hapcert"; }
  fi

  # 4z. Kernel-tuning drop-ins. Removing the files un-declares the tuning for
  # the next boot, which is the correct uninstall behaviour. We deliberately do
  # NOT restore the previous LIVE sysctl values: we never recorded them, and
  # phlix-server may be co-installed and still relying on the same knobs (it
  # ships its own identically-valued drop-in, so its file survives this).
  for f in "$PHLIX_SYSCTL_FILE" "$PHLIX_LIMITS_FILE" "$PHLIX_LOGROTATE_FILE"; do
    [ -f "$f" ] && { log "Removing tuning drop-in $f"; rm -f "$f"; }
  done

  # 4y. Database connection-ceiling drop-in (HUB-S17).
  phlix_remove_mysql_ceiling

  # 5. Certbot artefacts
  [ -n "$cron" ] && { log "Removing certbot cron entry"; rm -f "$cron"; }
  [ -n "$hook" ] && { log "Removing certbot deploy hook"; rm -f "$hook"; }
  if [ -n "$cron" ] || [ -n "$hook" ]; then
    # §3.5 symmetry: the install masked the distro certbot.timer because Phlix
    # owned renewal. Once the LAST Phlix renewal owner on this box is gone,
    # hand the timer back to its distro default state. (phlix-server writes
    # its own differently-named cron + hook; their presence keeps the timer
    # retired for the surviving owner's benefit.)
    if [ ! -f /etc/cron.d/phlix-hub-certbot ] && [ ! -f /etc/cron.d/phlix-server-certbot ]; then
      systemctl unmask certbot.timer >/dev/null 2>&1 || true
      systemctl preset certbot.timer >/dev/null 2>&1 || true
      info "Restored the distro certbot.timer to its package default (no Phlix renewal owner remains)."
    fi
  fi
  if [ "$revoke_cert" = "yes" ] && command -v certbot >/dev/null 2>&1; then
    log "Deleting Let's Encrypt certificate for ${U_DOMAIN}"
    certbot delete --non-interactive --cert-name "${U_DOMAIN}" >/dev/null 2>&1 \
      || warn "certbot delete failed — remove /etc/letsencrypt/live/${U_DOMAIN}/ manually if needed."
  fi

  # 6. Database
  if [ "$drop_db" = "yes" ]; then
    log "Dropping MySQL database and user"
    if mysql <<SQL >/dev/null 2>&1
DROP DATABASE IF EXISTS \`${U_DB_NAME}\`;
DROP USER IF EXISTS '${U_DB_USER}'@'${U_DB_HOST}';
FLUSH PRIVILEGES;
SQL
    then
      info "Dropped database '${U_DB_NAME}' and user '${U_DB_USER}'@'${U_DB_HOST}'."
    else
      warn "MySQL cleanup failed — drop the database and user manually if needed."
    fi
  fi

  # 7. Install directory (sanity-check the path before rm -rf).
  if [ -n "$instdir" ]; then
    case "$instdir" in
      ""|/|/bin|/boot|/dev|/etc|/home|/lib*|/opt|/proc|/root|/run|/sbin|/srv|/sys|/tmp|/usr|/var)
        warn "Refusing to remove suspicious install path: $instdir"
        ;;
      *)
        log "Removing install directory $instdir"
        rm -rf "$instdir"
        ;;
    esac
  fi

  # 8. Env file (before user removal — chown depends on user existing).
  [ -n "$envf" ] && { log "Removing environment file $envf"; rm -f "$envf"; }

  # 9. System user (after every other artefact is gone).
  if [ "$drop_user" = "yes" ]; then
    log "Removing system user '$svc_user'"
    userdel "$svc_user" >/dev/null 2>&1 \
      || warn "userdel '$svc_user' failed — remove it manually with 'sudo userdel $svc_user'."
  fi

  echo
  log "Phlix Hub uninstallation complete."
  info "System packages (PHP, MySQL, HAProxy, certbot) were left installed."
  info "Remove them with 'sudo apt remove ...' if you no longer need them."
  [ "$has_db" = "yes" ]            && [ "$drop_db"     != "yes" ] \
    && info "MySQL database '${U_DB_NAME}' and user '${U_DB_USER}'@'${U_DB_HOST}' were preserved."
  [ -n "$le_dir" ]                 && [ "$revoke_cert" != "yes" ] \
    && info "Let's Encrypt certificate '${U_DOMAIN}' was preserved at $le_dir."
  [ "$svc_user_present" = "yes" ]  && [ "$drop_user"   != "yes" ] && phlix_user_is_dedicated "$svc_user" \
    && info "System user '$svc_user' was preserved."
}

if [ "$ACTION" = "uninstall" ]; then
  do_uninstall
  exit 0
fi

# ---------------------------------------------------------------------------
# Update
# ---------------------------------------------------------------------------
do_update() {
  log "Phlix Hub updater"

  # Prefer the install path recorded in the systemd unit (unless the user
  # passed --install-path explicitly).
  if [ -f "$SERVICE_FILE" ] && [ "$INSTALL_PATH" = "/opt/phlix-hub" ]; then
    local svc_workdir=""
    svc_workdir="$(awk -F= '/^WorkingDirectory=/{print $2; exit}' "$SERVICE_FILE" 2>/dev/null || true)"
    [ -n "$svc_workdir" ] && INSTALL_PATH="$svc_workdir"
  fi

  # Sanity-check: we need a real install to update.
  [ -f "$ENV_FILE" ]          || die "No env file at $ENV_FILE — run a fresh install first."
  [ -d "$INSTALL_PATH" ]      || die "Install path '$INSTALL_PATH' not found — run a fresh install first."
  [ -d "$INSTALL_PATH/.git" ] || die "Install path '$INSTALL_PATH' is not a git checkout — cannot fast-forward updates."

  # Read existing env so we can run migrations with the right credentials.
  # Use cut -f2- so values containing '=' (unlikely but possible) survive.
  local env_db_name env_db_user env_db_host env_db_port env_db_pass env_hub_port
  env_db_name="$(grep -m1 -E '^HUB_DB_NAME='     "$ENV_FILE" | cut -d= -f2- || true)"
  env_db_user="$(grep -m1 -E '^HUB_DB_USER='     "$ENV_FILE" | cut -d= -f2- || true)"
  env_db_host="$(grep -m1 -E '^HUB_DB_HOST='     "$ENV_FILE" | cut -d= -f2- || true)"
  env_db_port="$(grep -m1 -E '^HUB_DB_PORT='     "$ENV_FILE" | cut -d= -f2- || true)"
  env_db_pass="$(grep -m1 -E '^HUB_DB_PASSWORD=' "$ENV_FILE" | cut -d= -f2- || true)"
  env_hub_port="$(grep -m1 -E '^HUB_PORT='       "$ENV_FILE" | cut -d= -f2- || true)"
  [ -n "$env_db_name" ] || die "HUB_DB_NAME missing from $ENV_FILE — refusing to migrate."

  # The initial install chowns the tree to $SERVICE_USER. Running git as
  # root against a non-root-owned worktree trips CVE-2022-24765 ("dubious
  # ownership"), so detect the owner and run git/composer as that user.
  local repo_owner current_user
  repo_owner="$(stat -c '%U' "$INSTALL_PATH" 2>/dev/null || true)"
  [ -n "$repo_owner" ] || repo_owner="root"
  current_user="$(id -un)"
  local -a as_owner=()
  if [ "$repo_owner" != "$current_user" ]; then
    command -v sudo >/dev/null 2>&1 \
      || die "Install dir owned by '$repo_owner' but sudo is not available."
    as_owner=(sudo -H -u "$repo_owner" --)
  fi

  local prev_commit current_branch
  prev_commit="$("${as_owner[@]}" git -C "$INSTALL_PATH" rev-parse --short HEAD 2>/dev/null || echo unknown)"
  current_branch="$("${as_owner[@]}" git -C "$INSTALL_PATH" rev-parse --abbrev-ref HEAD 2>/dev/null || echo unknown)"

  if [ -n "$("${as_owner[@]}" git -C "$INSTALL_PATH" status --porcelain 2>/dev/null)" ]; then
    warn "Uncommitted local changes in $INSTALL_PATH will be discarded by 'git reset --hard'."
  fi

  echo
  log "Update summary"
  info "Install path : $INSTALL_PATH"
  info "Owned by     : $repo_owner"
  info "Env file     : $ENV_FILE  (JWT secret + DB password preserved)"
  info "Database     : ${env_db_user:-?}@${env_db_host:-?}:${env_db_port:-?}/${env_db_name}"
  info "Branch       : $current_branch  ->  $BRANCH"
  info "Commit       : $prev_commit  ->  (fetching…)"
  info "Repo         : $REPO_URL"
  echo
  confirm "Proceed with update?" || die "Aborted by user."

  # 1. Pull updated code as the install dir owner.
  log "Fetching code"
  "${as_owner[@]}" git -C "$INSTALL_PATH" fetch --depth 1 origin "$BRANCH"
  "${as_owner[@]}" git -C "$INSTALL_PATH" checkout "$BRANCH" >/dev/null 2>&1 \
    || "${as_owner[@]}" git -C "$INSTALL_PATH" checkout -B "$BRANCH" "origin/$BRANCH"
  "${as_owner[@]}" git -C "$INSTALL_PATH" reset --hard "origin/$BRANCH"
  local new_commit
  new_commit="$("${as_owner[@]}" git -C "$INSTALL_PATH" rev-parse --short HEAD 2>/dev/null || echo unknown)"
  info "Code: $prev_commit -> $new_commit"

  # 2. Refresh PHP deps. Composer reads composer.lock, so changes ship with
  # the repo and we don't risk surprise upgrades. Run as root with
  # COMPOSER_ALLOW_SUPERUSER set (matches the initial install path); we
  # restore ownership afterwards so vendor/ ends up owned by $repo_owner.
  log "Updating PHP dependencies"
  ( cd "$INSTALL_PATH" && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction )

  # 2b. Re-assert the Workerman preflight and ensure Swoole + php-uv are
  # present (repairs an install that pre-dates them). Idempotent no-op when
  # both extensions already load.
  log "Checking PHP disable_functions for Workerman compatibility"
  phlix_check_disabled_functions
  log "Ensuring Swoole + php-uv extensions are installed"
  phlix_install_swoole_uv
  # Xdebug is no longer installed or enabled here (coroutine-teardown GPF
  # class, HOST-5 Q8, owner ruling). Dis-migrate hosts the old recipe armed.
  phlix_disarm_xdebug

  # 3. Clear any leftover Smarty compile cache from pre-SPA installs.
  # (The Smarty SSR UI was retired — nothing writes these dirs anymore; the
  #  [ -d ] guard below keeps this a no-op on fresh installs. Vestige only.)
  if [ -d "$INSTALL_PATH/var/smarty" ]; then
    log "Clearing Smarty compile + cache directories"
    rm -rf "$INSTALL_PATH/var/smarty/compile"/* "$INSTALL_PATH/var/smarty/cache"/* 2>/dev/null || true
  fi

  mkdir -p "$INSTALL_PATH/.logs"
  # Restore ownership the install was running with — anything composer or
  # the cache-clear created as root gets chowned back to $repo_owner.
  if [ "$repo_owner" != "root" ] && id -u "$repo_owner" >/dev/null 2>&1; then
    chown -R "$repo_owner:$repo_owner" "$INSTALL_PATH"
  fi

  # 4. Apply pending migrations (idempotent — the runner tracks applied
  # filenames in the `migrations` table).
  log "Running pending migrations"
  HUB_DB_HOST="${env_db_host:-127.0.0.1}" HUB_DB_PORT="${env_db_port:-3306}" \
  HUB_DB_NAME="$env_db_name" HUB_DB_USER="${env_db_user:-phlix_hub}" \
  HUB_DB_PASSWORD="$env_db_pass" \
    php "$INSTALL_PATH/scripts/run-migrations.php"

  # 4b. One-off migration: if this install pre-dates the fragment-based
  # HAProxy layout, convert it now. Idempotent on subsequent updates.
  phlix_haproxy_migrate_if_needed_hub

  # 4c. Fix Let's Encrypt cert perms so the relay worker can read PEM files
  # for wss:// on port 8802 (Let's Encrypt dirs are mode 700 root-only by default).
  # Idempotent: reads HUB_RELAY_TLS from env and only acts when relay TLS is enabled.
  phlix_fix_letsencrypt_cert_perms

  # 5. Migrate the systemd unit if it's pre-`start.php`. Older installs
  # had `ExecStart=… public/index.php start`; the new entry point is
  # start.php at the repo root. We only touch the ExecStart line so any
  # operator customisation elsewhere in the unit is preserved.
  if [ -f "$SERVICE_FILE" ] && grep -q 'public/index\.php start' "$SERVICE_FILE" 2>/dev/null; then
    log "Migrating systemd unit ExecStart to start.php"
    sed -i 's|public/index\.php start|start.php start|' "$SERVICE_FILE"
    systemctl daemon-reload >/dev/null 2>&1 || true
  fi

  # 5a. Retrofit the restart-race port gate (2026-07-10 incident) into units
  # written by older installs: the old master can hold its listen ports for
  # seconds-to-minutes after SIGTERM, the new master then crash-loops on
  # "Address already in use". Insert an ExecStartPre wait (see the unit
  # template below and scripts/wait-for-free-ports.sh for the rationale,
  # incl. why SO_REUSEPORT is NOT a safe alternative) and align the timing
  # knobs with the current template. Idempotent — guarded on the marker.
  if [ -f "$SERVICE_FILE" ] && ! grep -q 'wait-for-free-ports' "$SERVICE_FILE" 2>/dev/null; then
    log "Adding restart-race port gate (ExecStartPre) to systemd unit"
    local gate_hub_port="${env_hub_port:-8800}"
    # Relay/channel ports are the config/server.php defaults the workers
    # fall back to: 8802 servers, 8803 clients, 8804 syncplay, 8805
    # federation, 2206 channel broker. HUB_RELAY_PORT, HUB_CLIENT_RELAY_PORT,
    # HUB_SYNCPLAY_PORT, HUB_FEDERATION_PORT and HUB_CHANNEL_PORT override
    # them at runtime (EnvironmentFile); the gate below burns the installer's
    # values — move a port via env and update it to match.
    sed -i "\\|^ExecStart=|i\\
# Restart-race gate: wait for the OLD master to release its listen ports\\
# before booting (see scripts/wait-for-free-ports.sh + install.sh template).\\
ExecStartPre=/usr/bin/env bash ${INSTALL_PATH}/scripts/wait-for-free-ports.sh -t 90 ${gate_hub_port} ${RELAY_PORT} ${CLIENT_RELAY_PORT} ${SYNCPLAY_PORT} ${FEDERATION_PORT} ${CHANNEL_PORT}" "$SERVICE_FILE"
    # TimeoutStartSec must cover the up-to-90 s gate; RestartSec=3 s retries
    # promptly; StartLimitBurst=10 so slow-release loops (~93 s/attempt)
    # cannot trip start-limit-hit inside StartLimitIntervalSec=500.
    sed -i 's|^TimeoutStartSec=30$|TimeoutStartSec=120|' "$SERVICE_FILE"
    sed -i 's|^RestartSec=5s$|RestartSec=3s|' "$SERVICE_FILE"
    sed -i 's|^StartLimitBurst=5$|StartLimitBurst=10|' "$SERVICE_FILE"
    systemctl daemon-reload >/dev/null 2>&1 || true
  fi

  # 5a-2. Kernel/resource tuning (Workerman kernel-optimization appendix). Two
  # halves, because they use two different mechanisms:
  #
  #   (a) sysctl + PAM limits — rewritten wholesale by phlix_apply_kernel_tuning,
  #       so this is a plain unconditional call.
  #   (b) LimitNOFILE= in the unit — systemd IGNORES /etc/security/limits.conf,
  #       so (a) does nothing for the daemon. Without this line the service
  #       inherits systemd's soft 1024, and the relay surfaces (:8802/:8803)
  #       run on count=1 workers holding one socket per paired server and per
  #       connected client — the hub hits "Too many open files" and stops
  #       accepting tunnels well before any other resource runs out.
  #
  # Retrofit LimitNOFILE only when absent, so an operator who tuned it by hand
  # keeps their value. Anchored on LimitMEMLOCK= when present (both are
  # resource limits and belong together), else inserted before ExecStart=.
  # ExecStartPre= would also match a bare '^ExecStart' prefix, so the fallback
  # anchor is '^ExecStart=' with the '=' — inserting above ExecStartPre would
  # still be valid systemd, but the '=' keeps the placement predictable.
  #
  # Resolve the real service user from the unit: an older install may run as
  # www-data, and the PAM drop-in must name whoever the unit actually uses
  # rather than this script's default. Passed as an argument — NOT by
  # reassigning $SERVICE_USER, which the surrounding chown/permission steps
  # also read.
  local unit_user=""
  unit_user="$(phlix_systemd_unit_user "$SERVICE_FILE")"
  phlix_apply_kernel_tuning "${unit_user:-$SERVICE_USER}"
  phlix_apply_workerman_logrotate

  if [ -f "$SERVICE_FILE" ] && ! grep -q '^LimitNOFILE=' "$SERVICE_FILE" 2>/dev/null; then
    log "Adding LimitNOFILE=1048576 to systemd unit (systemd default soft is 1024)"
    if grep -q '^LimitMEMLOCK=' "$SERVICE_FILE" 2>/dev/null; then
      sed -i "\\|^LimitMEMLOCK=|a\\
\\
# File-descriptor ceiling for the master and every worker it forks. systemd\\
# does NOT read /etc/security/limits.conf, so this line is what the daemon\\
# actually gets (default soft 1024 / hard 524288). The count=1 relay workers\\
# hold one socket per paired server and per connected client.\\
LimitNOFILE=1048576" "$SERVICE_FILE"
    else
      sed -i "\\|^ExecStart=|i\\
# File-descriptor ceiling for the master and every worker it forks. systemd\\
# does NOT read /etc/security/limits.conf, so this line is what the daemon\\
# actually gets (default soft 1024 / hard 524288). The count=1 relay workers\\
# hold one socket per paired server and per connected client.\\
LimitNOFILE=1048576\\
" "$SERVICE_FILE"
    fi
    systemctl daemon-reload >/dev/null 2>&1 || true
  fi

  # 5b. Backfill env keys that newer code requires but an older install never
  # wrote. HUB_JWT_SECRET is a hard boot requirement in production
  # (AuthServicesProvider resolveSecret) — an install that predates it would now
  # refuse to start. Generate a unique secret and append it (idempotent: a real,
  # non-empty HUB_JWT_SECRET is preserved). The env file is owned root:root 0600.
  log "Ensuring required env keys are present"
  phlix_ensure_env_key "$ENV_FILE" HUB_JWT_SECRET "$(rand_hex 32)" \
    "JWT signing secret (REQUIRED) — HS256 access/refresh tokens; must be stable across restarts."

  # Document TRUSTED_PROXIES for existing installs. This key CANNOT be safely
  # backfilled with phlix_ensure_env_key: that appends an UNCOMMENTED KEY=VALUE,
  # and forcing a value here would either duplicate the code's loopback-only
  # default or, worse, guess wrong. Instead append the commented guidance block
  # ONLY when no TRUSTED_PROXIES line (commented or not) exists yet — preserving
  # any value the operator has already set and staying idempotent across repeated
  # `--update` runs.
  if ! grep -qE '^[[:space:]]*#?[[:space:]]*TRUSTED_PROXIES=' "$ENV_FILE" 2>/dev/null; then
    {
      printf '\n# TRUSTED_PROXIES: comma-separated reverse-proxy IPs/CIDRs whose\n'
      printf '# X-Forwarded-For / X-Real-IP are trusted when deriving the real client IP used\n'
      printf '# to key auth rate-limiting. UNSET = loopback-only default (127.0.0.0/8,::1/128),\n'
      printf '# correct for the standard single-box install where HAProxy fronts the hub over\n'
      printf '# 127.0.0.1. Set it to your proxy IP/CIDR ONLY if a NON-loopback proxy/load-\n'
      printf '# balancer fronts this hub, else every client is rate-limited under the proxy\n'
      printf "# single IP. Do NOT add broad RFC1918 ranges on a loopback-proxy box (re-enables\n"
      printf '# X-Forwarded-For spoofing by LAN clients).\n'
      printf '#TRUSTED_PROXIES=127.0.0.0/8,::1/128\n'
    } >> "$ENV_FILE"
    info "Added TRUSTED_PROXIES guidance to $ENV_FILE"
  fi

  chmod 600 "$ENV_FILE" 2>/dev/null || true
  chown root:root "$ENV_FILE" 2>/dev/null || true

  # 6. Restart the service.
  if [ -f "$SERVICE_FILE" ]; then
    log "Restarting phlix-hub service"
    systemctl daemon-reload >/dev/null 2>&1 || true
    systemctl restart phlix-hub
    sleep 2
    if systemctl is-active --quiet phlix-hub; then
      info "phlix-hub service is running."
    else
      warn "phlix-hub did not start cleanly — check 'journalctl -u phlix-hub -e'."
    fi
  else
    warn "No systemd unit at $SERVICE_FILE — start the hub manually."
  fi

  # 6. Health check.
  local hub_port="${env_hub_port:-8800}"
  if curl -fsS --max-time 5 "http://localhost:${hub_port}/health" >/dev/null 2>&1; then
    info "Health check OK: http://localhost:${hub_port}/health"
  else
    warn "Health check did not return success — inspect 'journalctl -u phlix-hub -e'."
  fi

  echo
  log "Phlix Hub update complete."
  info "Branch : $BRANCH"
  info "Commit : $prev_commit -> $new_commit"
  if [ "$prev_commit" = "$new_commit" ]; then
    info "(already up to date)"
  fi

  # do_update runs as a bare statement under `set -euo pipefail` (see the
  # `if [ "$ACTION" = "update" ]` dispatch below), so its return value becomes
  # the script's exit status. Return success explicitly: without this the
  # final command above evaluates to 1 whenever the commit actually changed
  # (i.e. a real update — the common case), which under `set -e` aborts the
  # script before the trailing `exit 0` and makes a successful update look
  # like a failure to anyone checking $?.
  return 0
}

if [ "$ACTION" = "update" ]; then
  do_update
  exit 0
fi

# ---------------------------------------------------------------------------
# Gather configuration
# ---------------------------------------------------------------------------
log "Phlix Hub installer"
[ "$INTERACTIVE" = "yes" ] && info "Interactive mode — press Enter to accept each default." \
                           || info "Non-interactive mode — using defaults/flags."

prompt INSTALL_PATH "Install path" "$INSTALL_PATH"
prompt DB_NAME      "Database name" "$DB_NAME"
prompt DB_USER      "Database user" "$DB_USER"
if [ -z "$DB_PASS" ]; then
  if [ "$INTERACTIVE" = "yes" ]; then
    prompt DB_PASS "Database password (blank = generate random)" ""
  fi
  [ -z "$DB_PASS" ] && DB_PASS="$(rand_pass)" && info "Generated a random database password."
fi
prompt DOMAIN "Public hostname (blank = no TLS, serve plain HTTP)" "$DOMAIN"

# Validate at input too, not just at the fragment choke: a bad --domain
# must die before certbot / env-file / systemd work, not at HAProxy-write
# time after the cert was requested (R-HUB-11; the writer re-checks).
[ -z "$DOMAIN" ] || phlix_valid_hostname "$DOMAIN" \
  || die "--domain '$DOMAIN' is not a valid hostname (letters, digits, hyphens, dots)."

if [ -n "$DOMAIN" ] && [ "$WANT_TLS" != "no" ]; then
  prompt ADMIN_EMAIL "Email for Let's Encrypt (blank = skip TLS)" "$ADMIN_EMAIL"
fi

# Resolve final TLS decision.
if [ "$WANT_TLS" = "yes" ]; then
  [ -n "$DOMAIN" ] && [ -n "$ADMIN_EMAIL" ] || die "--tls requires --domain and --admin-email."
  TLS_ENABLED="yes"
elif [ "$WANT_TLS" = "no" ]; then
  TLS_ENABLED="no"
else
  if [ -n "$DOMAIN" ] && [ -n "$ADMIN_EMAIL" ]; then TLS_ENABLED="yes"; else TLS_ENABLED="no"; fi
fi

# When the operator runs their OWN reverse proxy (--no-proxy), ask for its
# IP/CIDR so the real client IP (not the proxy's) keys auth rate-limiting. The
# bundled HAProxy path fronts the hub over loopback, where the code's
# loopback-only default is already correct, so this is skipped there.
if [ "$SKIP_HAPROXY" = "yes" ]; then
  if [ "$INTERACTIVE" = "yes" ]; then
    prompt TRUSTED_PROXIES \
      "Reverse-proxy IP/CIDR for X-Forwarded-For (blank = loopback default)" ""
  else
    warn "--no-proxy: if a NON-loopback proxy fronts this hub, set TRUSTED_PROXIES in $ENV_FILE to its IP/CIDR, else every client is rate-limited under the proxy's single IP (see the commented block in the env file)."
  fi
fi

# Public domain for the env file (used to build per-server subdomains).
PUBLIC_DOMAIN="${DOMAIN:-$(hostname -f 2>/dev/null || hostname)}"
[ -n "$JWT_SECRET" ] || JWT_SECRET="$(rand_hex 32)"

echo
log "Configuration summary"
info "Install path : $INSTALL_PATH"
info "Service user : $SERVICE_USER"
info "Database     : $DB_USER@$DB_HOST:$DB_PORT/$DB_NAME"
info "Public domain: $PUBLIC_DOMAIN"
info "HTTP port    : $HUB_PORT  (relay $RELAY_PORT, client-relay $CLIENT_RELAY_PORT,"
info "               syncplay $SYNCPLAY_PORT, federation $FEDERATION_PORT)"
info "TLS / HAProxy: $TLS_ENABLED"
echo
confirm "Proceed with installation?" || die "Aborted by user."

# ---------------------------------------------------------------------------
# 1. System packages
# ---------------------------------------------------------------------------
log "Installing system packages"
export DEBIAN_FRONTEND=noninteractive
apt-get update -y
apt-get install -y ca-certificates curl git unzip openssl >/dev/null
# Use the distro's PHP via version-agnostic php-* names. Ubuntu 24.04 ships
# PHP 8.3 by default, which meets the Hub's requirement. Older releases will
# get an older PHP — the version check below will warn if that's the case.
apt-get install -y \
  php-cli php-mysql php-mbstring php-curl php-xml php-bcmath php-gd php-zip \
  mysql-server >/dev/null
if [ "$SKIP_HAPROXY" = "yes" ]; then
  info "Skipping HAProxy install (--no-proxy)."
elif [ "$TLS_ENABLED" = "yes" ]; then
  apt-get install -y haproxy certbot >/dev/null
else
  apt-get install -y haproxy >/dev/null
fi

PHP_VER="$(php -r 'echo PHP_VERSION;')"
case "$PHP_VER" in
  8.3*|8.4*|8.5*|9.*) info "PHP $PHP_VER OK";;
  *) warn "PHP $PHP_VER detected — Phlix Hub requires 8.3+. Install may not run correctly.";;
esac

# Composer
if ! command -v composer >/dev/null 2>&1; then
  log "Installing Composer"
  curl -fsSL https://getcomposer.org/installer -o /tmp/composer-setup.php
  php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer >/dev/null
  rm -f /tmp/composer-setup.php
fi

# Workerman runtime preflight: make sure the process-control / socket
# functions it relies on are not disabled in php.ini.
log "Checking PHP disable_functions for Workerman compatibility"
phlix_check_disabled_functions

# Swoole + php-uv — compile from source with the canonical flag set
# (phlix-server docker/Dockerfile.base). Idempotent: skipped if already loaded.
log "Ensuring Swoole + php-uv extensions are installed"
phlix_install_swoole_uv

# Xdebug — NOT installed on the production path (coroutine-teardown GPF
# class, HOST-5 Q8, owner ruling). Disarm any enablement an old recipe left.
phlix_disarm_xdebug

# ---------------------------------------------------------------------------
# 2. Application code
# ---------------------------------------------------------------------------
log "Ensuring system user '$SERVICE_USER' exists"
if ! id -u "$SERVICE_USER" >/dev/null 2>&1; then
  # Standard system accounts (www-data, daemon, …) are expected to be
  # pre-existing — only auto-create when we own the name.
  case "$SERVICE_USER" in
    phlix-hub|phlix)
      useradd --system --no-create-home --shell /usr/sbin/nologin "$SERVICE_USER"
      info "Created system user '$SERVICE_USER'."
      ;;
    *)
      die "Service user '$SERVICE_USER' does not exist (and refusing to auto-create non-Phlix users)."
      ;;
  esac
fi

# Kernel/resource tuning (Workerman kernel-optimization appendix). Runs here
# because the PAM drop-in names $SERVICE_USER, so the account must already
# exist; must also land before the unit is written in section 6. Also
# re-applied by do_update.
phlix_apply_kernel_tuning
phlix_apply_workerman_logrotate

log "Fetching application code into $INSTALL_PATH"
if [ -d "$INSTALL_PATH/.git" ]; then
  git -C "$INSTALL_PATH" fetch --depth 1 origin "$BRANCH"
  git -C "$INSTALL_PATH" checkout "$BRANCH"
  git -C "$INSTALL_PATH" reset --hard "origin/$BRANCH"
else
  mkdir -p "$INSTALL_PATH"
  git clone --depth 1 --branch "$BRANCH" "$REPO_URL" "$INSTALL_PATH"
fi

log "Installing PHP dependencies"
( cd "$INSTALL_PATH" && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction )
mkdir -p "$INSTALL_PATH/.logs"
# HOME for the service points here (see the unit's Environment=HOME); create it up
# front so Swoole can lazily create $INSTALL_PATH/var/.swoole under a dir the
# service user owns.
mkdir -p "$INSTALL_PATH/var"
chown -R "$SERVICE_USER:$SERVICE_USER" "$INSTALL_PATH"

# ---------------------------------------------------------------------------
# 3. Database
# ---------------------------------------------------------------------------
log "Configuring MySQL database and user"
# Connection ceiling: the hub pools DB_POOL_SIZE (default 8) connections per
# worker per connection name (mysql/metrics/txn), so the stock max_connections
# (151) is easy to exceed with several workers. A drop-in raises it to 300.
phlix_apply_mysql_ceiling
systemctl enable --now mysql >/dev/null 2>&1 || systemctl enable --now mysqld >/dev/null 2>&1 || true
# Runs as root via the local socket. Idempotent.
#
# Create grants for BOTH '${DB_HOST}' (the TCP target) and 'localhost'
# (what MySQL reports when reverse-DNS resolves 127.0.0.1 → localhost
# via /etc/hosts, which is the default Ubuntu behaviour). Without the
# 'localhost' grant, PDO connections fail with "Access denied for user
# '${DB_USER}'@'localhost'" even though the configured host is 127.0.0.1.
mysql <<SQL
CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${DB_USER}'@'${DB_HOST}' IDENTIFIED BY '${DB_PASS}';
ALTER  USER             '${DB_USER}'@'${DB_HOST}' IDENTIFIED BY '${DB_PASS}';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'${DB_HOST}';
CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}';
ALTER  USER             '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'localhost';
FLUSH PRIVILEGES;
SQL

# ---------------------------------------------------------------------------
# 4. Environment file
# ---------------------------------------------------------------------------
log "Writing environment file $ENV_FILE"
cat > "$ENV_FILE" <<EOF
# Phlix Hub environment — generated by install.sh on $(date -u +%FT%TZ)
HUB_HOST=0.0.0.0
HUB_PORT=${HUB_PORT}
HUB_WORKERS=${HUB_WORKERS}
HUB_PUBLIC_DOMAIN=${PUBLIC_DOMAIN}
# Public base URL advertised to enrolled servers (enrollment JWT + JWKS
# URL). Defaults to https://\${HUB_PUBLIC_DOMAIN}; uncomment to override
# the scheme/host (e.g. a non-standard port or http for a private LAN hub).
#HUB_BASE_URL=https://${PUBLIC_DOMAIN}
# Relay listen ports (the config/server.php defaults the workers fall back
# to; uncomment to move one at runtime). NOTE: the unit's ExecStartPre
# restart-race gate burns the installer's values — change one here and
# update the gate in the unit to match, then `systemctl daemon-reload`.
#HUB_RELAY_PORT=${RELAY_PORT}
#HUB_CLIENT_RELAY_PORT=${CLIENT_RELAY_PORT}
#HUB_SYNCPLAY_PORT=${SYNCPLAY_PORT}
#HUB_FEDERATION_PORT=${FEDERATION_PORT}
#HUB_CHANNEL_PORT=${CHANNEL_PORT}

HUB_DB_HOST=${DB_HOST}
HUB_DB_PORT=${DB_PORT}
HUB_DB_NAME=${DB_NAME}
HUB_DB_USER=${DB_USER}
HUB_DB_PASSWORD=${DB_PASS}

HUB_JWT_SECRET=${JWT_SECRET}

# Self-service registration switch. true = anyone who can reach /signup can
# create an account; the FIRST account created after a fresh install is
# auto-promoted to admin. Set this to false (and restart phlix-hub) once your
# own account exists, or close signups live from the admin settings page
# (the auth.signups_disabled row overrides this env limb without a restart).
HUB_SIGNUPS_ENABLED=true

# DB connection pool size per worker per connection name. Keep
# (HUB_WORKERS x 3 connection names x DB_POOL_SIZE) under MySQL
# max_connections (the installer sets 300). The hub logs an ERROR at boot if not.
#DB_POOL_SIZE=8

# TRUSTED_PROXIES: comma-separated reverse-proxy IPs/CIDRs whose
# X-Forwarded-For / X-Real-IP headers are TRUSTED when deriving the real client
# IP used to key auth rate-limiting. UNSET = loopback-only default
# (127.0.0.0/8,::1/128), which is CORRECT for the standard single-box install
# where HAProxy fronts the hub over 127.0.0.1. Set it to your proxy's IP/CIDR
# ONLY if a NON-loopback reverse proxy / load-balancer fronts this hub —
# otherwise every client is rate-limited under the proxy's single IP. Do NOT add
# broad RFC1918 ranges on a loopback-proxy box: that re-enables X-Forwarded-For
# spoofing by LAN clients.
$( [ -n "$TRUSTED_PROXIES" ] && printf 'TRUSTED_PROXIES=%s\n' "$TRUSTED_PROXIES" \
                            || printf '#TRUSTED_PROXIES=127.0.0.0/8,::1/128\n' )
EOF
chmod 600 "$ENV_FILE"
chown root:root "$ENV_FILE"

# ---------------------------------------------------------------------------
# 5. Database migrations
# ---------------------------------------------------------------------------
log "Running database migrations"
HUB_DB_HOST="$DB_HOST" HUB_DB_PORT="$DB_PORT" HUB_DB_NAME="$DB_NAME" \
HUB_DB_USER="$DB_USER" HUB_DB_PASSWORD="$DB_PASS" \
  php "$INSTALL_PATH/scripts/run-migrations.php"

# ---------------------------------------------------------------------------
# 6. systemd service
# ---------------------------------------------------------------------------
log "Installing systemd service"
cat > "$SERVICE_FILE" <<EOF
[Unit]
Description=Phlix Hub
Documentation=https://detain.github.io/phlix-docs
After=network.target mysql.service
Wants=mysql.service
StartLimitIntervalSec=500
# Burst of 10 (not 5): with the ExecStartPre port gate below each failed
# start attempt takes up to ~93 s (90 s wait + bind), so 5 failures would fit
# inside a 500 s window and trip start-limit-hit — leaving the hub down until
# a manual 'systemctl reset-failed'. 10 attempts can never fit in 500 s.
StartLimitBurst=10

[Service]
Type=simple
User=${SERVICE_USER}
Group=${SERVICE_USER}
WorkingDirectory=${INSTALL_PATH}
EnvironmentFile=${ENV_FILE}
# Swoole's RemoteObject bridge (used when a coroutine runs a hooked stream op,
# e.g. an outbound HTTPS fetch) writes a lock to \$HOME/.swoole. The service user
# is created with 'useradd --system --no-create-home', so \$HOME is / (unwritable)
# and Swoole throws "failed to open lock file[…/.swoole/remote-object-server.lock]".
# Point HOME at a writable install path (\${INSTALL_PATH}/var) so the lock lands
# there. (Mirrors the phlix-server fix.)
Environment="HOME=${INSTALL_PATH}/var"
# Cross-origin desktop access (optional; M-HUB-09): the Windows client's
# hub-mode renderer runs the same UI bundle at origin app://- against this
# hub's https base, so its REST calls are cross-origin for the browser
# engine. Unset, the hub denies all CORS (the shipped default); uncomment to
# grant the desktop origin. The position law applies - this opens public
# control endpoints to preflight, not authed REST (authed routes answer the
# auth challenge first, before any CORS grant). See the README's
# 'Security & posture envs' table and openapi.yaml 'Cross-origin (CORS)'.
#Environment="PHLIX_CORS_ALLOW_ORIGINS=app://-"
# Restart-race gate (2026-07-10 incident): on restart the OLD master can
# hold its listen sockets for seconds-to-minutes after SIGTERM. If the new
# master starts before they're released, Worker::runAll() throws
# "Address already in use" and the unit crash-loops while the hub is down.
# Wait (up to 90 s) for :HTTP + relay WS workers to be free before booting:
# :8802 servers, :8803 clients, :8804 syncplay, :8805 federation and
# :2206 channel broker — the config/server.php defaults Application and
# HubServicesProvider fall back to. HUB_RELAY_PORT, HUB_CLIENT_RELAY_PORT,
# HUB_SYNCPLAY_PORT, HUB_FEDERATION_PORT and HUB_CHANNEL_PORT move them at
# runtime; update this gate's values to match if you do. On timeout the
# script still exits 0 — the bind then
# fails fast and Restart=on-failure sends us back through this gate.
# The gate probes both 127.0.0.1 and ::1, so a HUB_WS_BIND=::1 listener is seen.
# NOTE: SO_REUSEPORT (Workerman \$reusePort) is deliberately NOT used as an
# alternative fix — during the stop/start overlap BOTH masters would accept
# on the same ports, splitting relay tunnels and WS sessions between a dying
# process and the new one. This ExecStartPre gate is the correct fix.
ExecStartPre=/usr/bin/env bash ${INSTALL_PATH}/scripts/wait-for-free-ports.sh -t 90 ${HUB_PORT} ${RELAY_PORT} ${CLIENT_RELAY_PORT} ${SYNCPLAY_PORT} ${FEDERATION_PORT} ${CHANNEL_PORT}
# start.php is the Workerman bootstrap (webman-style — see start.php
# for the full pattern). public/index.php no longer exists; public/ is
# a pure document root containing only static assets + templates.
ExecStart=/usr/bin/php ${INSTALL_PATH}/start.php start
# GRACEFUL reload. Workerman treats BOTH SIGUSR1 and SIGUSR2 as "reload", but
# only SIGUSR2 is graceful: Worker.php:1390 sets \$gracefulStop = (\$signal ===
# SIGUSR2), and Worker.php:2010 arms a SIGKILL timer only when that flag is
# FALSE. SIGUSR1 therefore hard-kills workers after \$stopTimeout, cutting live
# relay tunnels and in-flight HLS proxying mid-stream. The admin endpoint
# POST /api/v1/admin/restart (HubRestartController) sends the same SIGUSR2, so
# 'systemctl reload phlix-hub' and the in-app Restart button behave identically.
# NOTE: the pid file lives at \${INSTALL_PATH}/var/hub.pid (config/server.php's
# 'pid_file', which start.php assigns to Worker::\$pidFile). It is inside the
# ReadWritePaths below; do NOT set HUB_PID_FILE to a /var/run path — the
# hardened sandbox cannot write there and the restart endpoint would 500.
ExecReload=/bin/kill -SIGUSR2 \$MAINPID
ExecStop=/bin/kill -SIGTERM \$MAINPID
Restart=on-failure
RestartSec=3s
TimeoutStopSec=30
# Must cover the up-to-90 s ExecStartPre port gate plus worker boot.
TimeoutStartSec=120

# Swoole 6's io_uring event loop pins locked memory; the default 8 MB
# RLIMIT_MEMLOCK is too small for the worker pool, so io_uring init fails
# with ENOMEM and workers intermittently drop connections (random 502s).
# Lift the cap so io_uring initialises cleanly.
LimitMEMLOCK=infinity

# File-descriptor ceiling for the master and every worker it forks. systemd
# does NOT read /etc/security/limits.conf, so this line — not the PAM drop-in
# scripts/install.sh also writes — is what the daemon actually gets. The
# systemd default is soft 1024 / hard 524288, and Workerman keeps one fd per
# live connection. That matters more here than anywhere else in the stack: the
# relay surfaces (:8802 servers, :8803 clients) run on count=1 workers, so ONE
# process holds a socket for EVERY paired server and every connected client
# simultaneously. At soft 1024 the hub stops accepting tunnels with "Too many
# open files" long before any other resource is exhausted.
LimitNOFILE=1048576

StandardOutput=journal
StandardError=journal
SyslogIdentifier=phlix-hub

# ---- Sandbox hardening (parity with phlix-server, then some) --------------
# The install root stays READ-ONLY: everything the hub writes at runtime is
# pinned under one of the ReadWritePaths below —
#   .logs/  : app/error/hub/relay/audit + workerman logs (config/logger.php,
#             start.php Worker::\$logFile)
#   var/    : Swoole RemoteObject lock (HOME), the DI container compile
#             dir (ContainerFactory var/cache/container), and
#             Workerman's pid/status files (start.php pins them into var/ — the
#             defaults land in the read-only root and saveMasterPid() would
#             throw "can not save pid to …").
#   config/ : the Ed25519 hub signing key (HubServicesProvider writes
#             config/hub-signing-key.pem, mode 0600) — same class of write that
#             needed config/ added to the server's ReadWritePaths.
# NOTE: the optional DNS-alias feature (StaticZoneManager) defaults its zone dir
# to /home/phlix/data/dns/zones, which ProtectHome hides; operators enabling it
# must point 'dns_zone_dir' at a path listed here (or add one).
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=strict
ProtectHome=true
ReadWritePaths=${INSTALL_PATH}/.logs ${INSTALL_PATH}/var ${INSTALL_PATH}/config
RestrictNamespaces=true
LockPersonality=true
RemoveIPC=true
# Extra kernel/privilege protections (beyond the server's current set) — all
# safe for a userland PHP+Swoole network service; deliberately NOT setting
# MemoryDenyWriteExecute (breaks PHP JIT/opcache), PrivateDevices, or
# SystemCallFilter (io_uring is syscall-sensitive — see the reboot incident).
ProtectKernelTunables=true
ProtectKernelModules=true
ProtectControlGroups=true
ProtectHostname=true
ProtectClock=true
RestrictSUIDSGID=true
RestrictRealtime=true

[Install]
WantedBy=multi-user.target
EOF
systemctl daemon-reload
systemctl enable --now phlix-hub
sleep 2
systemctl is-active --quiet phlix-hub && info "phlix-hub service is running." \
                                       || warn "phlix-hub service did not start — check 'journalctl -u phlix-hub'."

# ---------------------------------------------------------------------------
# 7. Reverse proxy (HAProxy) + TLS (certbot)
# ---------------------------------------------------------------------------
if [ "$SKIP_HAPROXY" = "yes" ]; then
  log "Skipping HAProxy / certbot setup (--no-proxy)"
  info "Run your own reverse proxy in front of:"
  info "  127.0.0.1:${HUB_PORT}  (HTTP API + SPA shell (/app) + /health)"
  info "  127.0.0.1:${CLIENT_RELAY_PORT}  (GET /client/{server_id}, WebSocket)"
  info "  127.0.0.1:${SYNCPLAY_PORT}  (GET /syncplay/{server_id}, WebSocket — watch parties)"
  info "  127.0.0.1:${FEDERATION_PORT}  (GET /relay/federation/{hub_id}, WebSocket — only"
  info "      needed when this hub acts as a federation MASTER accepting peer dials)"
  info "Servers connect to 127.0.0.1:${RELAY_PORT} for their outbound tunnels."
  info "See README.md → 'Running alongside phlix-server' for a sample shared HAProxy config."

  if command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep -q "Status: active"; then
    ufw allow "$HUB_PORT"/tcp comment 'Phlix Hub HTTP' >/dev/null 2>&1 || true
    ufw allow "$RELAY_PORT"/tcp comment 'Phlix Hub server tunnels' >/dev/null 2>&1 || true
    ufw allow "$SYNCPLAY_PORT"/tcp comment 'Phlix Hub SyncPlay WS' >/dev/null 2>&1 || true
    ufw allow "$FEDERATION_PORT"/tcp comment 'Phlix Hub federation ingress' >/dev/null 2>&1 || true
    info "Opened ports ${HUB_PORT}/tcp, ${RELAY_PORT}/tcp, ${SYNCPLAY_PORT}/tcp and ${FEDERATION_PORT}/tcp in ufw."
    info "(All four are PLAINTEXT listeners and each carries a secret on the wire:"
    info " ${HUB_PORT} serves REST + portal with bearer tokens; ${RELAY_PORT} tunnels"
    info " servers whose HELLO carries their durable enrollment JWT — the credential-"
    info " bearing surface; ${SYNCPLAY_PORT}/${FEDERATION_PORT} are pre-auth token-"
    info " bearing WebSocket listeners.)"
    info " Front anything you can with your own TLS proxy and close it again — the"
    info " browser-facing WebSocket pair first:"
    info " ufw deny ${SYNCPLAY_PORT}/tcp && ufw deny ${FEDERATION_PORT}/tcp)"
  fi
else
# Reach a TLS-or-HTTP fragment + rebuild the merged haproxy.cfg.
mkdir -p /etc/haproxy/certs

if [ "$TLS_ENABLED" = "yes" ]; then
  log "Obtaining TLS certificate for $DOMAIN via certbot"
  # ACME webroot dir for the tear-free renewal path (audit §3.4): the managed
  # fe_http's BASE leg answers /.well-known/acme-challenge/ from here while
  # haproxy keeps serving, so renewals never stop the proxy.
  mkdir -p /var/www/phlix-acme/.well-known/acme-challenge
  chmod 755 /var/www/phlix-acme /var/www/phlix-acme/.well-known /var/www/phlix-acme/.well-known/acme-challenge
  # standalone binds :80, which a RUNNING managed proxy owns; a cached valid
  # cert (`--keep-until-expiring`) never binds at all. Stop haproxy ONLY when
  # the first attempt fails (audit §3.4: an update run must not tear every
  # connection just to ask certbot a question whose answer is "unchanged").
  # The stop path self-heals: the rebuild+reload sequence at the end of this
  # section brings the proxy back up on every outcome.
  phlix_certbot_standalone() {
    certbot certonly --standalone --non-interactive --agree-tos \
      -m "$ADMIN_EMAIL" -d "$DOMAIN" --keep-until-expiring
  }
  CERTBOT_OK="no"
  if phlix_certbot_standalone; then
    CERTBOT_OK="yes"
  else
    info "(certbot could not bind :80 — managed HAProxy owns it; stopping it for one retry)"
    systemctl stop haproxy >/dev/null 2>&1 || true
    if phlix_certbot_standalone; then CERTBOT_OK="yes"; fi
  fi
  if [ "$CERTBOT_OK" = "yes" ]; then
    # §3.1 shape decision, MEASURED here and baked into this run's deploy-hook
    # text; phlix_haproxy_rebuild re-measures independently at every rebuild.
    if phlix_haproxy_supports_tls_key_file; then
      PHLIX_HAPROXY_TLS_SHAPE="live"
      info "HAProxy $(phlix_haproxy_installed_version) supports 'crt ... key-file ...': fe_https will read /etc/letsencrypt/live/${DOMAIN} directly (rotated bytes are adopted by the deploy-hook reload; no merge copy exists to go stale)."
      rm -f "/etc/haproxy/certs/${DOMAIN}.pem" 2>/dev/null || true
    else
      PHLIX_HAPROXY_TLS_SHAPE="merged"
      warn "HAProxy $(phlix_haproxy_installed_version) predates 2.9 — keeping the merged-copy shape. Rotations of ${DOMAIN} outside certbot on THIS host strand /etc/haproxy/certs/${DOMAIN}.pem with stale bytes (§3.1 class); renewals by this host's certbot stay covered by the deploy hook below."
      cat "/etc/letsencrypt/live/${DOMAIN}/fullchain.pem" \
          "/etc/letsencrypt/live/${DOMAIN}/privkey.pem" > "/etc/haproxy/certs/${DOMAIN}.pem"
      chmod 600 "/etc/haproxy/certs/${DOMAIN}.pem"
    fi

    # Deploy hook: adopt rotated material after each renewal — shape-split
    # (audit §3.1). certbot scans this directory automatically on every
    # renewal, so the cron line below carries no --deploy-hook arg: one
    # mechanism, not two.
    mkdir -p /etc/letsencrypt/renewal-hooks/deploy
    {
      if [ "$PHLIX_HAPROXY_TLS_SHAPE" = "live" ]; then
        cat <<'HOOK_HEAD'
#!/bin/sh
# Managed by the Phlix Hub installer; rewritten on every install/update.
# Shape: LIVE (audit AUDIT-wildcard-cert-rotation.md §3.1, haproxy >= 2.9).
HOOK_HEAD
        cat <<HOOK_LIVE_TAIL
# fe_https binds read ${DOMAIN}'s live/ symlinks directly — there is nothing
# to re-merge. Remove any stale merge copy so a fallback rebuild can never
# serve it, then RELOAD (audit §3.4: reload is what adopts the rotated bytes
# at the stable path; the old stop/start machinery is gone). The perms legs
# below are what keeps the hub's own TLS listeners (:8802 relay, :8805
# federation) able to read the new key — dropping them reintroduces the §3.2
# silent-handshake-death class (the workers log that failure loudly now, but
# loud-and-down is still down).
rm -f "/etc/haproxy/certs/${DOMAIN}.pem" 2>/dev/null || true
systemctl reload haproxy 2>/dev/null || systemctl restart haproxy
HOOK_LIVE_TAIL
      else
        cat <<'HOOK_HEAD_M'
#!/bin/sh
# Managed by the Phlix Hub installer; rewritten on every install/update.
# Shape: MERGED (legacy pre-2.9 haproxy — audit §3.1 best-effort path).
HOOK_HEAD_M
        cat <<HOOK_MERGED_TAIL
# fe_https reads the CAT-MERGED copy below, so every renewal on THIS host
# MUST re-merge it — a rotation outside this pipeline leaves the copy serving
# stale bytes (that is the §3.1 outage class; upgrade HAProxy into the
# support matrix, which ships >= 2.9, to retire this path).
cat "/etc/letsencrypt/live/${DOMAIN}/fullchain.pem" \
    "/etc/letsencrypt/live/${DOMAIN}/privkey.pem" > "/etc/haproxy/certs/${DOMAIN}.pem"
chmod 600 "/etc/haproxy/certs/${DOMAIN}.pem"
systemctl reload haproxy 2>/dev/null || systemctl restart haproxy
HOOK_MERGED_TAIL
      fi
      cat <<HOOK_PERMS
# C7 (review hub__devops2): renewal must NEVER re-expose the TLS private key.
# The old body chmod 644-ed live/privkey.pem (dereferenced onto the archive
# target) on every renewal, undoing any hardening — and its "$ARCHIVE_DIR"
# lines were expanded to empty by this very heredoc at install time, so the
# archive leg never ran. Public cert files stay 644 (they are public); the
# key becomes group phlix-tls at 640 and the service user joins that group
# (same shape as phlix_ensure_tls_group above). Dirs get +x for traversal.
chmod 755 /etc/letsencrypt/live/ /etc/letsencrypt/archive/ "/etc/letsencrypt/live/${DOMAIN}" "/etc/letsencrypt/archive/${DOMAIN}" 2>/dev/null || true
getent group phlix-tls >/dev/null 2>&1 || groupadd --system phlix-tls
if id -u ${SERVICE_USER} >/dev/null 2>&1 && ! id -nG ${SERVICE_USER} 2>/dev/null | grep -qx phlix-tls; then
  usermod -aG phlix-tls ${SERVICE_USER}
fi
for pem in /etc/letsencrypt/archive/${DOMAIN}/privkey*.pem; do
  [ -e "\$pem" ] || continue
  chgrp phlix-tls "\$pem" 2>/dev/null || true
  chmod 640 "\$pem"
done
for pem in /etc/letsencrypt/archive/${DOMAIN}/cert*.pem /etc/letsencrypt/archive/${DOMAIN}/chain*.pem /etc/letsencrypt/archive/${DOMAIN}/fullchain*.pem; do
  [ -e "\$pem" ] || continue
  chmod 644 "\$pem"
done
HOOK_PERMS
    } > /etc/letsencrypt/renewal-hooks/deploy/phlix-haproxy.sh
    chmod +x /etc/letsencrypt/renewal-hooks/deploy/phlix-haproxy.sh

    # Configure the relay worker TLS settings (wss:// on port 8802). TLS-domain
    # installs only: the no-TLS branch leaves :8802 plaintext (ws://).
    # The RelayWorker reads HUB_RELAY_TLS, HUB_RELAY_TLS_CERT, HUB_RELAY_TLS_KEY
    # from the env file (config/server.php → Application::boot()).
    phlix_ensure_env_key "$ENV_FILE" HUB_RELAY_TLS "true" \
      "Enable TLS on the relay WebSocket worker (port 8802)."
    phlix_ensure_env_key "$ENV_FILE" HUB_RELAY_TLS_CERT "/etc/letsencrypt/live/${DOMAIN}/fullchain.pem" \
      "TLS certificate for relay worker (PEM with full chain)."
    phlix_ensure_env_key "$ENV_FILE" HUB_RELAY_TLS_KEY "/etc/letsencrypt/live/${DOMAIN}/privkey.pem" \
      "TLS private key for relay worker."

    # Fix Let's Encrypt cert perms so the relay worker (runs as SERVICE_USER)
    # can read the PEM files for wss:// on port 8802.
    phlix_fix_letsencrypt_cert_perms

    # Monthly auto-renewal (1st of the month, 03:00) — audit §3.4 cure: the
    # managed fe_http answers ACME challenges from the webroot while HAProxy
    # keeps running, so NO --pre-hook stop / --post-hook start anymore: a
    # renewal is a content swap + deploy-hook reload, never a connection tear.
    # The deploy hook is discovered via certbot's automatic scan of
    # /etc/letsencrypt/renewal-hooks/deploy/, so this line carries no
    # --deploy-hook arg. NOTE: `--webroot -w ...` on the CLI overrides the
    # recorded authenticator for EVERY certificate this command renews on the
    # host — by design, because the distro timer is retired below and this
    # cron line is the single scheduled renewal path Phlix depends on.
    cat > /etc/cron.d/phlix-hub-certbot <<CRON
# Phlix Hub: monthly Let's Encrypt renewal (webroot + reload, no tear — §3.4)
0 3 1 * * root certbot renew --quiet --webroot -w /var/www/phlix-acme
CRON

    # Audit §3.5: the installer owns renewal on this host, so retire the
    # distro certbot.timer — two schedulers racing (with different hook sets)
    # was the silent-expiry trap. Idempotent; `|| true` keeps minimal images
    # without the unit happy.
    systemctl disable --now certbot.timer >/dev/null 2>&1 || true
    systemctl mask certbot.timer >/dev/null 2>&1 || true
    info "Disabled + masked the distro certbot.timer: the Phlix cron line and the global deploy hook are the single renewal mechanism."

    log "Writing phlix-hub HAProxy fragment (TLS)"
    phlix_haproxy_write_fragment_hub tls "$DOMAIN"
  else
    warn "certbot failed (is DNS for $DOMAIN pointed here and port 80 reachable?). Falling back to plain HTTP."
    TLS_ENABLED="no"
    log "Writing phlix-hub HAProxy fragment (plain HTTP)"
    phlix_haproxy_write_fragment_hub http "$DOMAIN"
  fi
else
  log "Writing phlix-hub HAProxy fragment (plain HTTP)"
  phlix_haproxy_write_fragment_hub http "$DOMAIN"
fi

# TLS_ENABLED is final here (the certbot-failure branch flipped it), so the
# seeded scheme matches the frontend the fragments actually built.
if [ "$TLS_ENABLED" = "yes" ]; then
  phlix_ensure_syncplay_seam_env_hub tls "$DOMAIN"
else
  phlix_ensure_syncplay_seam_env_hub http "$DOMAIN"
fi

log "Rebuilding /etc/haproxy/haproxy.cfg from Phlix fragments"
phlix_haproxy_rebuild
phlix_haproxy_reload

# Best-effort firewall openings.
if command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep -q "Status: active"; then
  for p in 80 443 "$RELAY_PORT"; do ufw allow "$p"/tcp >/dev/null 2>&1 || true; done
  info "Opened ports 80, 443, and $RELAY_PORT in ufw."
fi
fi  # SKIP_HAPROXY guard

# ---------------------------------------------------------------------------
# 8. Done
# ---------------------------------------------------------------------------
echo
log "Phlix Hub installation complete"
if [ "$SKIP_HAPROXY" = "yes" ]; then
  info "URL          : http://<server-ip>:${HUB_PORT}/  (configure your own reverse proxy in front)"
  info "Health check : curl http://localhost:${HUB_PORT}/health"
elif [ "$TLS_ENABLED" = "yes" ]; then
  info "URL          : https://${DOMAIN}/"
  info "Health check : curl https://${DOMAIN}/health"
else
  info "URL          : http://${PUBLIC_DOMAIN}/  (or http://<server-ip>/)"
  info "Health check : curl http://localhost:${HUB_PORT}/health"
  [ -n "$DOMAIN" ] || info "Re-run with --domain and --admin-email to enable HTTPS."
fi
info "Service      : systemctl status phlix-hub"
info "Env file     : ${ENV_FILE}  (HUB_JWT_SECRET + DB password stored here)"
info "Database pass : configured — stored in ${ENV_FILE} (never echoed to stdout)"
echo
info "Registrations are OPEN (HUB_SIGNUPS_ENABLED=true in ${ENV_FILE})."
info "After creating your account, set HUB_SIGNUPS_ENABLED=false there and"
info "restart phlix-hub (or close signups live from the admin settings page)"
info "so strangers cannot self-register on this hub."
echo
info "Next: open the URL and create the first account at /signup — it is"
info "automatically promoted to admin."
