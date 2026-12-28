<?php

/**
 * Phlix hub component: Runtime.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Runtime;

/**
 * Computes the hub's boot WARN for a wide `TRUSTED_PROXIES` list stacked on
 * wildcard binds (S-tunnel-045 / finding hub-tunnel-035).
 *
 * ## Why this exists
 *
 * {@see \Phlix\Hub\Common\Http\TrustedProxyResolver} trusts the forwarding
 * headers of any peer whose address falls inside the configured proxy set, and
 * every IP-keyed rate-limit bucket is keyed on what that resolution returns.
 * The shipped default is loopback-only, which is exactly right for the
 * documented HAProxy-over-loopback topology. But `TRUSTED_PROXIES` is operator
 * input: a list that covers NON-loopback space (a `0.0.0.0/0` wildcard, a
 * whole /8, a public exact address) means that when a listener is bound to a
 * wildcard address and an attacker connects DIRECTLY, the attacker's own
 * source address is itself "trusted" — so its forged `X-Forwarded-For` chain
 * is believed and every limiter bucket can be renamed at will. The plaintext
 * TLS case got a boot advisory long ago; this misconfiguration got nothing.
 *
 * This class folds the check into ONE WARN line, emitted once in the master
 * process at boot ({@see \Phlix\Hub\Application::boot()}, beside the
 * {@see BootPosture} precedent). It is pure and advisory: it decides NOTHING,
 * changes NOTHING, and refuses NOTHING — the resolver law itself is untouched
 * (this class only READS the configured list through its public surface). A
 * narrow (loopback-only) list, or a deployment where nothing binds a wildcard
 * address, gets no line at all; the silence is the pass.
 *
 * The greppable token is {@see self::WARNING_TOKEN}; the operator-facing
 * checklist it points at lives in `docs/operator-hardening.md`.
 *
 * @package Phlix\Hub\Runtime
 */
final class TrustedProxyBootAudit
{
    /**
     * The single literal an operator (or a journald grep, or a CI smoke pin)
     * searches for to find this line. Pinned by TrustedProxyBootAuditTest.
     */
    public const WARNING_TOKEN = 'TRUSTED-PROXIES';

    /**
     * Surfaces whose bind address is read for the wildcard half of the test.
     * Same four families and same missing-key default (`0.0.0.0`) as
     * {@see BootPosture::openItems()} — a config that never included reads
     * as fully-open posture, never as falsely-safe.
     *
     * @var list<array{0: string, 1: string, 2: string}> [label, config key, env key]
     */
    private const BINDS = [
        ['HTTP front door', 'host', 'HUB_HOST'],
        ['relay :8802', 'relay_bind_host', 'HUB_RELAY_BIND'],
        ['federation :8805', 'federation_bind_host', 'HUB_FEDERATION_BIND'],
        ['client/syncplay :8803+:8804', 'ws_bind_host', 'HUB_WS_BIND'],
    ];

    /**
     * Does this one trusted-proxy entry cover any NON-loopback address?
     *
     * Loopback space is `127.0.0.0/8` (IPv4) and `::1` (IPv6); everything else
     * is reachable-by-stranger space. Garbage entries are NOT wide: they can
     * never match a peer (the resolver's `ipMatches()` rejects them), so they
     * widen nobody's trust and a WARN would be noise.
     */
    public static function coversNonLoopbackSpace(string $entry): bool
    {
        $entry = trim($entry);
        if ($entry === '') {
            return false;
        }

        if (!str_contains($entry, '/')) {
            // Exact address form: wide when it is a well-formed IP outside
            // loopback space.
            $bin = @inet_pton($entry);
            if ($bin === false) {
                return false;
            }

            // ord($bin[0]), never ord($bin): passing a multi-byte string to
            // ord() is deprecated in PHP 8.5 (the $bin here is the 4-byte
            // inet_pton() result, so only its first octet is ever meant).
            return strlen($bin) === 4
                ? ord($bin[0]) !== 127
                : $bin !== inet_pton('::1');
        }

        /** @psalm-suppress PossiblyUndefinedArrayOffset */
        [$subnet, $bitsRaw] = explode('/', $entry, 2);
        if (!ctype_digit($bitsRaw)) {
            return false;
        }
        $bits = (int) $bitsRaw;
        $bin = @inet_pton(trim($subnet));
        if ($bin === false) {
            return false;
        }

        if (strlen($bin) === 4) {
            if ($bits > 32) {
                // Unmatchable prefix: the resolver trusts nothing from it.
                return false;
            }
            // Fully inside IPv4 loopback iff /8-or-narrower on 127.x —
            // anything wider (or on another first octet) reaches strangers.
            return !($bits >= 8 && ord($bin[0]) === 127);
        }

        if ($bits > 128) {
            return false;
        }
        // IPv6 loopback is the single address ::1, so only an exact ::1/128
        // stays narrow; every other range contains a non-loopback address.
        return !($bits === 128 && $bin === inet_pton('::1'));
    }

    /**
     * Which surfaces are bound to a wildcard address (`0.0.0.0` / `::`)?
     *
     * @param array<string, mixed> $serverConfig the parsed `config/server.php` return
     *
     * @return list<string> the wildcard-bound surfaces, env-key style
     */
    public static function wildcardBinds(array $serverConfig): array
    {
        $public = [];
        foreach (self::BINDS as [$label, $key, $envKey]) {
            /** @var mixed $bound */
            $bound = $serverConfig[$key] ?? '0.0.0.0';
            if (is_string($bound) && ($bound === '0.0.0.0' || $bound === '::')) {
                $public[] = $label . ' (' . $envKey . ')';
            }
        }

        return $public;
    }

    /**
     * The ONE WARN line when the trusted set covers non-loopback space AND at
     * least one listener binds a wildcard address — null in every other
     * combination (narrow list = silence; wildcard list behind loopback-only
     * binds = the peer can never be a stranger, so nothing to say).
     * Guaranteed single-line: the entry list and bind labels above never carry
     * newlines, and this method re-collapses just in case.
     *
     * @param list<string>         $proxies      the effective `TRUSTED_PROXIES` list
     * @param array<string, mixed> $serverConfig the parsed `config/server.php` return
     */
    public static function warning(array $proxies, array $serverConfig): ?string
    {
        $wide = array_values(array_filter($proxies, [self::class, 'coversNonLoopbackSpace']));
        if ($wide === []) {
            return null;
        }

        $binds = self::wildcardBinds($serverConfig);
        if ($binds === []) {
            return null;
        }

        $line = '[phlix-hub] WARN ' . self::WARNING_TOKEN . ': '
            . count($wide) . ' TRUSTED_PROXIES entries cover non-loopback space ('
            . implode(', ', $wide) . ') while ' . implode(', ', $binds)
            . ' bind a wildcard address — a directly connected attacker is then itself a'
            . ' "trusted proxy", so its forged X-Forwarded-For chain is believed and every'
            . ' IP-keyed rate limiter can be spoofed; pin TRUSTED_PROXIES to the real front'
            . "'s addresses or bind loopback — harden per docs/operator-hardening.md";

        return str_replace(["\r", "\n"], ' ', $line);
    }
}
