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
 * Computes the hub's consolidated boot-posture warning (S-hub-edge-34 /
 * finding phlix-hub-edge-043).
 *
 * ## Why this exists
 *
 * Every insecure default in this repo is individually documented — the
 * `0.0.0.0` binds in `config/server.php`, the four plaintext WS surfaces
 * (:8802 relay, :8803 client-relay, :8804 syncplay, :8805 federation, each
 * with its own `*_tls` knob and per-listener advisory in the worker that
 * owns it), and the open-by-design `HUB_SIGNUPS_ENABLED` first-boot flow in
 * `config/auth.php`. Individually they are defensible; stacked silently they
 * are how a hub ends up publicly reachable, unencrypted, and joinable by
 * strangers without the operator ever having read a single docblock. The
 * per-listener advisories also fire from four different workers at four
 * different moments, so nobody grepping one boot sees one picture.
 *
 * This class folds the whole open-curtain set into ONE line, emitted once in
 * the master process at boot ({@see \Phlix\Hub\Application::boot()}), beside
 * the existing `RateLimiter::multiWorkerNotice()` precedent. It is pure and
 * advisory: it decides NOTHING, changes NOTHING, and refuses NOTHING — every
 * enforcement law stays exactly where it was (the `*_require_tls` mandates,
 * the per-listener `tlsBootPosture()` refusals, the auth secret pre-flight).
 * A fully hardened deployment gets no line at all; the silence is the pass.
 *
 * The greppable token is {@see self::WARNING_TOKEN}; the operator-facing
 * checklist it points at lives in `docs/operator-hardening.md`.
 *
 * @package Phlix\Hub\Runtime
 */
final class BootPosture
{
    /**
     * The single literal an operator (or a journald grep, or a CI smoke pin)
     * searches for to find this line. Pinned by BootPostureTest.
     */
    public const WARNING_TOKEN = 'BOOT-POSTURE';

    /**
     * Which hardening knobs are still at their insecure default?
     *
     * Each entry names the observable risk AND the exact env key that closes
     * it, so the one-line warning is actionable without opening a doc first.
     * Missing config keys are treated as their shipped defaults (0.0.0.0
     * bind, plaintext off, signups open) — the same defaults `config/*.php`
     * themselves apply, so an `include` that never happened still reads as
     * fully-open posture, never as falsely-safe.
     *
     * A surface whose `*_require_tls` mandate is armed but whose `*_tls` is
     * off is NOT listed: that listener refuses to bind plaintext at all, so
     * it is enforced-hard rather than warn-only.
     *
     * @param array<string, mixed> $serverConfig the parsed `config/server.php` return
     * @param array<string, mixed> $authConfig   the parsed `config/auth.php` return (empty = defaults)
     *
     * @return list<string> human-readable open items; empty when nothing is open
     */
    public static function openItems(array $serverConfig, array $authConfig): array
    {
        $items = [];

        // --- public binds -------------------------------------------------
        $binds = [
            ['HTTP front door', 'host', 'HUB_HOST'],
            ['relay :8802', 'relay_bind_host', 'HUB_RELAY_BIND'],
            ['federation :8805', 'federation_bind_host', 'HUB_FEDERATION_BIND'],
            ['client/syncplay :8803+:8804', 'ws_bind_host', 'HUB_WS_BIND'],
        ];
        $publicBinds = [];
        foreach ($binds as [$surface, $key, $envKey]) {
            /** @var mixed $bound */
            $bound = $serverConfig[$key] ?? '0.0.0.0';
            if (is_string($bound) && ($bound === '0.0.0.0' || $bound === '::')) {
                $publicBinds[] = $envKey;
            }
        }
        if ($publicBinds !== []) {
            $items[] = 'bound to 0.0.0.0: ' . implode(', ', $publicBinds);
        }

        // --- plaintext WS surfaces (warn-only: TLS off AND no mandate) ----
        $surfaces = [
            ['relay :8802', 'relay_tls', 'relay_require_tls', 'HUB_RELAY_TLS'],
            ['client-relay :8803', 'client_relay_tls', 'client_relay_require_tls', 'HUB_CLIENT_RELAY_TLS'],
            ['syncplay :8804', 'syncplay_tls', 'syncplay_require_tls', 'HUB_SYNCPLAY_TLS'],
            ['federation :8805', 'federation_tls', 'federation_require_tls', 'HUB_FEDERATION_TLS'],
        ];
        $plaintext = [];
        foreach ($surfaces as [$surface, $tlsKey, $requireKey, $envKey]) {
            /** @var mixed $tlsOn */
            $tlsOn = $serverConfig[$tlsKey] ?? false;
            /** @var mixed $mandate */
            $mandate = $serverConfig[$requireKey] ?? false;
            if ($tlsOn !== true && $mandate !== true) {
                $plaintext[] = $surface . ' (' . $envKey . '=1)';
            }
        }
        if ($plaintext !== []) {
            $items[] = 'plaintext ws:// on ' . implode(', ', $plaintext);
        }

        // --- signups ------------------------------------------------------
        // Same missing-key default as config/auth.php and AuthServicesProvider:
        // open-by-design on first boot until the operator flips it closed.
        /** @var mixed $signupsEnabled */
        $signupsEnabled = $authConfig['signups_enabled'] ?? true;
        if ($signupsEnabled === true) {
            $items[] = 'signups OPEN (HUB_SIGNUPS_ENABLED=0 after the first admin account)';
        }

        return $items;
    }

    /**
     * The ONE consolidated boot line, or null when the deployment is fully
     * hardened (nothing to say). Guaranteed single-line: the items above
     * never carry newlines, and this method re-collapses just in case a
     * future knob description does.
     *
     * @param array<string, mixed> $serverConfig
     * @param array<string, mixed> $authConfig
     */
    public static function warning(array $serverConfig, array $authConfig): ?string
    {
        $items = self::openItems($serverConfig, $authConfig);
        if ($items === []) {
            return null;
        }

        $line = '[phlix-hub] ' . self::WARNING_TOKEN . ': ' . implode('; ', $items)
            . ' — harden per docs/operator-hardening.md';

        return str_replace(["\r", "\n"], ' ', $line);
    }
}
