<?php

/**
 * Phlix hub component: Http.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Common\Http;

/**
 * Trusted-proxy-aware client-IP resolver (SV-4.15 HIGH fix, ported to the hub).
 *
 * Every IP-keyed rate limiter (login / jwks / client-mount WS) needs the REAL
 * client address, not one an attacker can forge. The naive "leftmost
 * `X-Forwarded-For` entry" is fully client-controlled: HAProxy's
 * `option forwardfor` APPENDS the connecting address to whatever the client
 * sent, so a forged leftmost value survives and every request lands in a fresh
 * rate-limit bucket — defeating the limiter entirely.
 *
 * This resolver derives the client IP from a TRUSTED chain instead:
 *
 * 1. If the direct TCP peer (`$remoteIp`) is NOT a trusted proxy, the forwarding
 *    headers are attacker-controlled and are IGNORED — the peer address is used.
 *    This is the safe default when the hub is exposed directly (dev / misconfig).
 * 2. If the peer IS a trusted proxy, `X-Forwarded-For` is walked RIGHT-TO-LEFT,
 *    skipping entries that are themselves trusted proxies. The first untrusted,
 *    well-formed IP is the real client (the address the edge proxy observed and
 *    appended). Any client-forged values sit to the LEFT of the appended hop and
 *    are never reached.
 * 3. If no untrusted XFF hop is present, the proxy-set `X-Real-IP` (HAProxy sets
 *    it from the connecting address, so it is not client-spoofable) is used.
 * 4. Failing all of that, the sanitised peer address is returned.
 *
 * ## Deployment contract (why the default is loopback-only)
 *
 * The hub is fronted by HAProxy over loopback: HTTP → `127.0.0.1:8800` and the
 * client relay WS → `127.0.0.1:8803` (both carrying `option forwardfor`), while
 * the server tunnel on `:8802` is a DIRECT listener (NOT proxied; it serves
 * `wss://` only when `relay_tls` is enabled — see
 * {@see \Phlix\Hub\Relay\RelayWorker::tlsBootPosture()}, M21). For the
 * proxied surfaces the peer the hub observes is therefore always `127.0.0.1`,
 * and HAProxy appends the real client as the RIGHTMOST XFF entry. The default
 * trusted set is therefore LOOPBACK ONLY. Adding RFC1918 ranges by default would
 * be actively wrong for this topology: a client on the same LAN (e.g.
 * `192.168.1.50`) would be treated as a proxy, skipped, and the NEXT-left
 * (client-forged) XFF entry would be trusted instead — reopening the spoof. When
 * a NON-loopback proxy fronts the hub, add its address/CIDR via the bare
 * `TRUSTED_PROXIES` env (comma-separated IPs and/or CIDRs).
 *
 * The resolver ALWAYS returns a value validated as a well-formed IP (≤45 chars
 * for IPv6), or a hard-truncated fallback, so a forged/oversized header can never
 * produce a key longer than the rate-limit bucket key's storage bound.
 *
 * @package Phlix\Hub\Common\Http
 */
final class TrustedProxyResolver
{
    /**
     * Default trusted proxies: loopback only. Matches the shipped HAProxy
     * deployment, where the front connects to the hub over `127.0.0.1` / `::1`.
     *
     * @var list<string>
     */
    public const array DEFAULT_TRUSTED_PROXIES = ['127.0.0.0/8', '::1/128'];

    /** Maximum length of any resolved key fragment (IPv6 max is 45 chars). */
    private const int MAX_IP_LENGTH = 45;

    /**
     * The greppable token of the per-entry boot WARN (S-once-015 /
     * phlix-hub-once-035). Deliberately distinct from the {@see
     * \Phlix\Hub\Runtime\TrustedProxyBootAudit::WARNING_TOKEN} width advisory:
     * "you listed an entry that can never match" is a different fix than
     * "your list is too wide for these binds", and an operator (or a
     * journald grep, or a CI smoke pin) must be able to tell them apart.
     */
    public const string REJECTED_ENTRY_TOKEN = 'TRUSTED-PROXIES-ENTRY';

    /** @var list<string> Trusted-proxy IPs and/or CIDR ranges. */
    private array $trustedProxies;

    /**
     * Per-worker memoization slot (S-hub-edge-11 / phlix-hub-edge-013). The hub
     * resolves the limiter hot path through {@see self::shared()} instead of
     * news-ing a resolver per request; the snapshot makes an in-process
     * `TRUSTED_PROXIES` change (deployment-wise only at boot, but live in the
     * test suite) rebuild on the next read, preserving per-call env semantics.
     */
    private static ?self $shared = null;

    /** The env value the memoized {@see self::$shared} was built from. */
    private static string $sharedEnvSnapshot = '';

    /**
     * @param list<string>|null $trustedProxies Explicit trusted-proxy list, or
     *        null to source it from the `TRUSTED_PROXIES` env (default: loopback).
     */
    public function __construct(?array $trustedProxies = null)
    {
        $this->trustedProxies = $trustedProxies ?? self::configuredProxies();
    }

    /**
     * The memoized resolver for this worker (S-hub-edge-11 / phlix-hub-edge-013):
     * env parse + CIDR prep happen once per `TRUSTED_PROXIES` value instead of
     * once per resolved header on the rate-limiter hot path.
     */
    public static function shared(): self
    {
        $raw = getenv('TRUSTED_PROXIES');
        $current = is_string($raw) ? $raw : '';
        if (self::$shared === null || $current !== self::$sharedEnvSnapshot) {
            self::$shared = new self();
            self::$sharedEnvSnapshot = $current;
        }
        return self::$shared;
    }

    /**
     * Drop the memoized resolver (test seam, S-hub-edge-11): the next
     * {@see self::shared()} rebuilds from the live env.
     */
    public static function resetShared(): void
    {
        self::$shared = null;
        self::$sharedEnvSnapshot = '';
    }

    /**
     * Is the DIRECT TCP peer a trusted proxy whose forwarding headers (proto,
     * XFF) may be believed? (S-hub-edge-11 / phlix-hub-edge-041 — the gate
     * `x-forwarded-proto` consumers must pass through.) The malformed-peer
     * sanitize fallback never matches a declared range, and the validateIp belt
     * keeps an exact-match garbage hole shut.
     */
    public function isTrustedPeer(string $remoteIp): bool
    {
        $peer = self::sanitizeIp($remoteIp);
        return self::validateIp($peer) !== null && $this->isTrusted($peer);
    }

    /**
     * The effective trusted-proxy list: the bare `TRUSTED_PROXIES` env parsed as a
     * comma-separated list of IPs/CIDRs, or {@see DEFAULT_TRUSTED_PROXIES} when the
     * env is unset/empty.
     *
     * @return list<string>
     */
    public static function configuredProxies(): array
    {
        $raw = getenv('TRUSTED_PROXIES');
        if (!is_string($raw) || trim($raw) === '') {
            return self::DEFAULT_TRUSTED_PROXIES;
        }
        $parts = array_values(array_filter(
            array_map('trim', explode(',', $raw)),
            static fn (string $p): bool => $p !== '',
        ));
        return $parts === [] ? self::DEFAULT_TRUSTED_PROXIES : $parts;
    }

    /**
     * Is one `TRUSTED_PROXIES` entry a well-formed IP or CIDR range — i.e. can
     * it EVER match a peer through {@see self::ipMatches()}? (S-once-015 /
     * phlix-hub-once-035.)
     *
     * The exactness law mirrors `ipMatches()` byte for byte: no-slash entries
     * must be a valid IPv4/IPv6 address (exact string match); slash entries
     * must have a digit-only prefix, a subnet that survives `inet_pton()` and
     * a prefix within the subnet family's width (≤32 v4, ≤128 v6). Anything
     * else is dead config — it silently trusts nobody, so a typo'd CIDR reads
     * as "my proxy is trusted" while every request through it is treated as a
     * direct client. The resolver's behaviour is NOT changed here (garbage
     * still fails closed, exactly as before); this predicate only lets the
     * boot path NAME the rejected entry so the operator learns of it at boot
     * instead of debugging silent rate-limit misbehaviour at 3am.
     */
    public static function isWellFormedProxyEntry(string $entry): bool
    {
        $entry = trim($entry);
        if ($entry === '') {
            return false;
        }

        if (!str_contains($entry, '/')) {
            return filter_var($entry, FILTER_VALIDATE_IP) !== false;
        }

        /** @psalm-suppress PossiblyUndefinedArrayOffset */
        [$subnet, $bitsRaw] = explode('/', $entry, 2);
        if (!ctype_digit($bitsRaw)) {
            return false;
        }
        $bin = @inet_pton(trim($subnet));
        if ($bin === false) {
            return false;
        }

        return (int) $bitsRaw <= strlen($bin) * 8;
    }

    /**
     * One WARN line per rejected `TRUSTED_PROXIES` entry, in list order
     * (S-once-015 / phlix-hub-once-035). Empty list = silence = the pass
     * condition, so the shipped loopback default never prints anything.
     *
     * Deliberately SEPARATE from the {@see \Phlix\Hub\Runtime\TrustedProxyBootAudit}
     * width advisory: a malformed entry is a typo to fix regardless of bind
     * posture (and unlike a wide entry it is NOT even trusted, so the width
     * audit correctly ignores it). Each line is single-line and names its
     * entry, like the BootPosture and TRUSTED-PROXIES precedents it sits
     * beside in {@see \Phlix\Hub\Application::boot()}.
     *
     * @param list<string> $proxies the effective `TRUSTED_PROXIES` list
     *
     * @return list<string> one warning line per malformed entry
     */
    public static function malformedEntryWarnings(array $proxies): array
    {
        $lines = [];
        foreach ($proxies as $entry) {
            if (self::isWellFormedProxyEntry($entry)) {
                continue;
            }
            $lines[] = '[phlix-hub] WARN ' . self::REJECTED_ENTRY_TOKEN
                . ': TRUSTED_PROXIES entry "' . str_replace(["\r", "\n"], ' ', trim($entry))
                . '" is malformed (not a valid IP or CIDR range) — it is never trusted,'
                . ' so requests through that proxy look direct and land in peer-keyed'
                . ' rate-limit buckets; fix or remove the entry';
        }

        return $lines;
    }

    /**
     * Resolve the real client IP from a possibly-proxied request.
     *
     * @param string      $remoteIp     The direct TCP peer address.
     * @param string|null $forwardedFor The `X-Forwarded-For` header value (comma
     *                                  list of hops), or null when absent.
     * @param string|null $realIp       The `X-Real-IP` header value, or null.
     *
     * @return string A validated, normalised client IP — never longer than
     *                {@see MAX_IP_LENGTH} chars.
     */
    public function resolve(string $remoteIp, ?string $forwardedFor, ?string $realIp = null): string
    {
        $peer = self::sanitizeIp($remoteIp);

        // The direct peer is not a trusted proxy: forwarding headers cannot be
        // trusted (direct exposure / spoof), so use the peer verbatim.
        if (!$this->isTrusted($peer)) {
            return $peer;
        }

        // Peer is a trusted proxy: walk X-Forwarded-For right-to-left, skipping
        // trusted hops; the first untrusted well-formed IP is the real client.
        if ($forwardedFor !== null && $forwardedFor !== '') {
            $hops = explode(',', $forwardedFor);
            for ($i = count($hops) - 1; $i >= 0; $i--) {
                $candidate = trim($hops[$i]);
                if ($candidate === '') {
                    continue;
                }
                $validated = self::validateIp($candidate);
                if ($validated === null) {
                    // A non-IP token in the chain: stop trusting the remainder.
                    break;
                }
                if ($this->isTrusted($validated)) {
                    continue;
                }
                return $validated;
            }
        }

        // No untrusted XFF hop: fall back to the proxy-set X-Real-IP (HAProxy sets
        // it from the connecting address, so it is not client-spoofable).
        if ($realIp !== null) {
            $validated = self::validateIp(trim($realIp));
            if ($validated !== null) {
                return $validated;
            }
        }

        return $peer;
    }

    /**
     * Whether `$ip` falls within any configured trusted-proxy IP or CIDR range.
     */
    private function isTrusted(string $ip): bool
    {
        foreach ($this->trustedProxies as $range) {
            if (self::ipMatches($ip, $range)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Return `$ip` when it is a well-formed IPv4/IPv6 address, else null.
     */
    private static function validateIp(string $ip): ?string
    {
        $ip = trim($ip);
        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
    }

    /**
     * Return the peer address as a validated IP, or a hard-truncated fallback so
     * an unexpected/malformed peer value can never overflow the key storage bound.
     */
    private static function sanitizeIp(string $ip): string
    {
        $validated = self::validateIp($ip);
        if ($validated !== null) {
            return $validated;
        }
        return substr(trim($ip), 0, self::MAX_IP_LENGTH);
    }

    /**
     * Match an IP against an exact address or a CIDR range (IPv4 and IPv6).
     *
     * @param string $ip    A candidate IP address.
     * @param string $range An exact IP or a `subnet/bits` CIDR range.
     */
    public static function ipMatches(string $ip, string $range): bool
    {
        $ip = trim($ip);
        $range = trim($range);
        if ($range === '') {
            return false;
        }

        // Exact-match form (no CIDR suffix).
        if (!str_contains($range, '/')) {
            return $ip === $range;
        }

        /** @psalm-suppress PossiblyUndefinedArrayOffset */
        [$subnet, $bitsRaw] = explode('/', $range, 2);
        if (!ctype_digit($bitsRaw)) {
            return false;
        }
        $bits = (int) $bitsRaw;

        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton(trim($subnet));
        if ($ipBin === false || $subnetBin === false) {
            return false;
        }
        // Different address families (4 vs 16 bytes) never match.
        if (strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $maxBits = strlen($ipBin) * 8;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }
        if ($bits === 0) {
            return true;
        }

        $wholeBytes = intdiv($bits, 8);
        if ($wholeBytes > 0 && strncmp($ipBin, $subnetBin, $wholeBytes) !== 0) {
            return false;
        }

        $remainderBits = $bits % 8;
        if ($remainderBits === 0) {
            return true;
        }

        $mask = 0xFF << (8 - $remainderBits) & 0xFF;
        return (ord($ipBin[$wholeBytes]) & $mask) === (ord($subnetBin[$wholeBytes]) & $mask);
    }
}
