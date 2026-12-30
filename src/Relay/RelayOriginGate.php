<?php

/**
 * Phlix hub component: Relay.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Relay;

use InvalidArgumentException;

/**
 * Pre-auth Origin allowlist for the relay WebSocket upgrade doors
 * (S-tunnel-044, finding hub-tunnel-034).
 *
 * WHAT THIS GATES, AND WHAT IT CANNOT. The WS upgrade hooks on :8802 (server
 * tunnels) and :8803 (client mounts) run before any authentication — the
 * server_id arrives later (first HELLO / path + token), so until this gate
 * existed an attacker's WEBPAGE could open a relay socket to the hub from any
 * origin at all: browsers send `Origin` on WebSocket upgrades, but the hub
 * never looked. The gate binds exactly the class of client that cannot forge
 * or omit `Origin` — browsers. A non-browser client (phlix-server's
 * RelayConsumer, CLI probes, native apps) sends no `Origin` header AT ALL and
 * passes through untouched; that passthrough is not a hole, it is the entire
 * point: refusing an absent Origin would break every native relay client in
 * the estate, and the acceptance names that as a release-breaking regression.
 *
 * ## The law, in full
 *
 * - **ABSENT `Origin` → allow.** The header is simply not on the wire
 *   (`Request::header()` returns null). Native/CLI/app clients live here.
 * - **PRESENT `Origin` → allow only on an exact, normalized match** against
 *   the configured allowlist (`relay.allowed_origins`, env
 *   `HUB_RELAY_ALLOWED_ORIGINS`). Comparison is whole-origin equality after
 *   normalization (lowercased scheme + host, default port expanded) — never
 *   a substring, prefix or `strpos`. That is what refuses the classic
 *   bypasses: `evilhttp://allowed.test` (scheme differs from any listed
 *   origin), `allowed.test.attacker.example` (host differs), and a
 *   port-mismatched `https://allowed.test:8443` against a listed
 *   `https://allowed.test`.
 * - **PRESENT but malformed → refuse (fail CLOSED).** A present `Origin`
 *   that, once surrounding whitespace is trimmed, is not a well-formed
 *   `scheme://host[:port]` — empty, the opaque `null` origin a
 *   sandboxed/file:// page sends, anything with a path, userinfo, query,
 *   fragment, wildcard, comma (duplicate merged headers), or INTERNAL
 *   whitespace (`https://allowed. test`) — can never match an allowlist
 *   entry and is refused. This is a documented choice, not an oversight:
 *   the only clients that send a malformed Origin are non-conformant or
 *   hostile, and the absent-header path above already carries every
 *   legitimate native client, so there is no working deployment that fails
 *   closed here. Stated precisely about whitespace (r1 minor): leading and
 *   trailing OWS is NOT a refusal case — the HTTP layer trims a header
 *   value's surrounding whitespace before the gate ever sees it (vendor
 *   `Protocols/Http.php`), and the `trim()` below mirrors that so a value
 *   reaching this class from any other caller behaves identically. Thus
 *   `' https://allowed.test '` matches; what fails closed is a value that
 *   is still not an origin after trimming.
 * - **Empty allowlist → refuse every PRESENT origin, allow every ABSENT
 *   one.** Setting `HUB_RELAY_ALLOWED_ORIGINS=` (empty) is therefore a
 *   meaningful operator posture: no browser may use the relay, native
 *   tunnels keep running. The config seam honors that literally — this key
 *   is read with a direct `getenv()` in `config/server.php`, so UNSET
 *   falls back to the hub-base origin while SET-BUT-EMPTY yields the empty
 *   list below (an `$envStr`-style empty-means-unset seam would silently
 *   replace this fail-closed posture with its opposite).
 *
 * ## Where the refusal happens, and why it is a real gate
 *
 * The refusal is {@see REFUSAL_RESPONSE} written from inside
 * `onWebSocketConnect` via `close($bytes, true)`. Workerman fires that
 * callback BEFORE it sends the `101 Switching Protocol`, and
 * `TcpConnection::send()` returns false once `close()` has set
 * `STATUS_CLOSING` — so the peer's ONLY handshake answer is the 403: the
 * socket never becomes a WebSocket, no auth/session state is ever touched
 * for it, and no later frame is dispatched on it. That ordering is pinned
 * by observable wire behavior, not by a vendor line number: the tripwire
 * test `tests/Unit/Relay/RelayOriginGateWireTripwireTest.php` boots the
 * real worker on loopback and asserts a refused peer reads a raw
 * `HTTP/1.1 403` and never a `101`, while the allowlisted and
 * absent-Origin controls must read the `101`. A quoted vendor line is the
 * fragile form and the wire test is the proof — the send line-number this
 * block used to quote was off by two (r2 minor). This is deliberately NOT
 * {@see WebSocketCloseFrame::reject()}: that helper must COMPLETE the `101`
 * first to deliver a close code (L-4), which is right for a rate-limit
 * (try-again-later) but makes it the wrong shape for a security refusal —
 * a gate that lets the upgrade finish has already handed the peer a live
 * connection. The same law the vendor itself applies to a bad handshake
 * (raw `HTTP/1.1 400` close inside `dealHandshake`).
 *
 * A malformed allowlist ENTRY throws at construction — i.e. at worker boot,
 * pre-fork — mirroring `CorsPolicy`: a typo'd operator list fails loud at
 * deploy time instead of silently denying every browser origin at runtime.
 *
 * @package Phlix\Hub\Relay
 */
final class RelayOriginGate
{
    /**
     * Raw HTTP refusal written onto the socket inside `onWebSocketConnect`,
     * before the `101` exists (see class docblock, "Where the refusal
     * happens"). Header-only: like the vendor's own pre-upgrade `400`, this
     * widens no wire surface — a WS client only observes a failed handshake,
     * and the human-readable meaning lives in the log line the caller emits:
     * `Relay: server WS upgrade refused, Origin not allowlisted` on :8802
     * and `Relay: client WS upgrade refused, Origin not allowlisted` on
     * :8803, both on the relay channel with the refused `origin` in
     * context. (r2 minor: the old pointer to `docs/websockets.md` was
     * dropped — that document never mentioned Origin, 403 or the
     * allowlist, so it pointed at text that does not exist there.)
     */
    public const REFUSAL_RESPONSE = "HTTP/1.1 403 Forbidden\r\nConnection: close\r\n\r\n";

    /**
     * Ports a conformant browser omits from `Origin` for these schemes;
     * expanded on BOTH sides of the comparison so a listed
     * `https://hub.example.com` matches the wire's `https://hub.example.com`
     * and an operator-written `https://hub.example.com:443` alike.
     */
    private const DEFAULT_PORTS = ['http' => 80, 'https' => 443];

    /** @var array<string, true> normalized allowlist set; empty = refuse every present origin */
    private readonly array $allowed;

    /**
     * @param list<mixed> $allowList exact origins to trust, e.g.
     *                         `['https://hub.example.com', 'app://-']`.
     *                         Typed `mixed` on purpose: the list arrives
     *                         through the config boundary, so each entry is
     *                         validated here rather than trusted. Blank
     *                         entries are ignored (a trailing comma is not a
     *                         misconfiguration); a non-blank malformed entry
     *                         throws.
     *
     * @throws InvalidArgumentException on a non-string or malformed entry —
     *                                  at boot, loudly, never at handshake.
     */
    public function __construct(array $allowList)
    {
        $allowed = [];
        foreach ($allowList as $entry) {
            if (!is_string($entry)) {
                throw new InvalidArgumentException(sprintf(
                    'Invalid relay allow-origin entry of type %s: expected a string origin'
                    . ' like https://hub.example.com',
                    get_debug_type($entry),
                ));
            }

            $origin = trim($entry);
            if ($origin === '') {
                continue;
            }

            $normalized = self::normalizeOrigin($origin);
            if ($normalized === null) {
                throw new InvalidArgumentException(sprintf(
                    'Invalid relay allow-origin entry "%s": expected scheme://host[:port] with no path,'
                    . ' userinfo, wildcard, comma, or whitespace',
                    $origin,
                ));
            }

            $allowed[$normalized] = true;
        }

        $this->allowed = $allowed;
    }

    /**
     * Boundary parser for the config value, mirroring the relay block's
     * other knobs ({@see InboundHandshakeGuard::resolveTimeoutSeconds()}):
     * accepts the comma-separated string form config ships, a ready list,
     * or null/garbage — the latter two collapse to an EMPTY allowlist
     * (refuse every present origin, absent origins unaffected), never to
     * fail-open.
     *
     * @param mixed $raw `relay.allowed_origins` as read from config.
     */
    public static function fromConfigValue(mixed $raw): self
    {
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }

        if (!is_array($raw)) {
            $raw = [];
        }

        /** @var list<string> $raw */
        return new self($raw);
    }

    /**
     * The gate's whole law in one call.
     *
     * @param string|null $rawOrigin the upgrade request's `Origin` header as
     *                               read from the wire: null when ABSENT
     *                               (native client → allow), the raw value
     *                               when present.
     */
    public function allowsUpgradeOrigin(?string $rawOrigin): bool
    {
        if ($rawOrigin === null) {
            // Absent header — a non-browser client. Untouched by this gate.
            return true;
        }

        $normalized = self::normalizeOrigin(trim($rawOrigin));

        return $normalized !== null && isset($this->allowed[$normalized]);
    }

    /**
     * Normalize an origin for exact comparison, or null when the input is
     * not a well-formed `scheme://host[:port]` origin at all.
     *
     * Public because the refusal semantics ("present-but-malformed fails
     * closed") are the operator-visible contract; callers outside this class
     * must not re-derive them.
     */
    public static function normalizeOrigin(string $origin): ?string
    {
        // Whitespace has no place in an origin, and a comma is either the
        // list delimiter or the fingerprint of duplicate Origin headers the
        // vendor merged (`"a,b"`) — neither may match anything. Checked on
        // the raw string because parse_url happily carries both into `host`.
        if ($origin === '' || preg_match('/[\s,]/', $origin) === 1) {
            return null;
        }

        $parts = parse_url($origin);
        if (!is_array($parts)) {
            return null;
        }

        /** @var mixed $scheme */
        $scheme = $parts['scheme'] ?? null;
        /** @var mixed $host */
        $host = $parts['host'] ?? null;
        if (!is_string($scheme) || !is_string($host) || $host === '') {
            // Covers bare hosts (`allowed.test`), the opaque `null` origin,
            // and anything scheme-less — an Origin is scheme://host[:port].
            return null;
        }

        // RFC 6455 §2: the Origin serialization is scheme, "//", host,
        // optional ":" port — a path (even `/`), userinfo, query or fragment
        // is not an origin. Refusing it fails closed on traversal-shaped
        // input (`https://allowed.test.evil/`, `https://u:p@allowed.test`).
        if (
            isset($parts['path']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
        ) {
            return null;
        }

        // A wildcard grant is exactly what this policy refuses; CorsPolicy's
        // ORIGIN_PATTERN carries the same law on its side of the house.
        if (str_contains($host, '*')) {
            return null;
        }

        /** @var mixed $port */
        $port = $parts['port'] ?? null;
        if ($port !== null && !is_int($port)) {
            return null;
        }

        $lcScheme = strtolower($scheme);
        if ($port === null) {
            $port = self::DEFAULT_PORTS[$lcScheme] ?? null;
        }

        return $lcScheme . '://' . strtolower($host) . ($port !== null ? ':' . $port : '');
    }
}
