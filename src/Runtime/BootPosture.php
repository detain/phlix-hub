<?php

/**
 * Phlix hub component: Runtime.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Runtime;

use Phlix\Hub\Auth\SignupWindow;

/**
 * Computes the hub's consolidated boot-posture warning (S-hub-edge-34 /
 * finding phlix-hub-edge-043).
 *
 * ## Why this exists
 *
 * Every insecure default in this repo is individually documented — the
 * `0.0.0.0` binds in `config/server.php`, the four WS surfaces (:8802 relay,
 * :8803 client-relay, :8804 syncplay, :8805 federation — each with its own
 * `*_tls` knob and per-listener advisory in the worker that owns it; since
 * S-tunnel-003 their `*_require_tls` mandates ship ARMED, so the warn-only
 * plaintext posture is a pinned opt-out rather than a default), and the
 * open-by-design `HUB_SIGNUPS_ENABLED` first-boot flow in `config/auth.php`.
 * Individually they are defensible; stacked silently they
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
     * The single literal marking the LOUD OPT-OUT line emitted when an
     * operator has pinned one of the four `*_require_tls` mandates false
     * (S-tunnel-003: the mandates now ship default-ON, so a false value is a
     * decision, and a decision must be visible). One line per boot, naming
     * every disabled setting and what it exposes. Pinned by BootPostureTest.
     */
    public const MANDATE_OPT_OUT_TOKEN = 'TLS-MANDATE-OPT-OUT';

    /**
     * The four mandate-governed WS surfaces, shared by {@see openItems()} and
     * {@see mandateOptOut()} so the two readings of the same knobs can never
     * drift.
     *
     * @var list<array{string, string, string, string, string, string}>
     *      [human surface, `*_tls` key, `*_require_tls` key, TLS env key,
     *       mandate env key, what plaintext on that surface exposes]
     */
    private const MANDATE_SURFACES = [
        [
            'relay :8802',
            'relay_tls',
            'relay_require_tls',
            'HUB_RELAY_TLS',
            'HUB_RELAY_REQUIRE_TLS',
            'the :8802 tunnel carries each server\'s Ed25519 '
            . 'enrollment JWT (a durable bearer credential) '
            . 'and all relayed HTTP in the clear, '
            . 'and is not proxy-fronted',
        ],
        [
            'client-relay :8803',
            'client_relay_tls',
            'client_relay_require_tls',
            'HUB_CLIENT_RELAY_TLS',
            'HUB_CLIENT_RELAY_REQUIRE_TLS',
            'browsers present their client relay bearer token '
            . 'on :8803 and every relayed request/response '
            . 'rides it in the clear',
        ],
        [
            'syncplay :8804',
            'syncplay_tls',
            'syncplay_require_tls',
            'HUB_SYNCPLAY_TLS',
            'HUB_SYNCPLAY_REQUIRE_TLS',
            'SyncPlay join frames carry member auth tokens over :8804 and all group state rides it in the clear',
        ],
        [
            'federation :8805',
            'federation_tls',
            'federation_require_tls',
            'HUB_FEDERATION_TLS',
            'HUB_FEDERATION_REQUIRE_TLS',
            'the H-4 ceremony and every federation payload '
            . 'rides :8805 in the clear (the ceremony binds '
            . 'nothing to the TLS channel, so an active '
            . 'on-path adversary completes it for both hubs)',
        ],
    ];

    /**
     * Which hardening knobs are still at their insecure default?
     *
     * Each entry names the observable risk AND the exact env key that closes
     * it, so the one-line warning is actionable without opening a doc first.
     * Missing config keys are treated as their shipped defaults (0.0.0.0
     * bind, signups open; since S-tunnel-003 the four `*_require_tls`
     * mandates ship TRUE) — the same defaults `config/*.php` themselves
     * apply, so an `include` that never happened still reads the same way a
     * fresh config resolves, never as a falsely-safe posture.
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
        // The mandate fallback mirrors the flipped template default (S-tunnel-
        // 003): an absent key reads ARMED, exactly as config/server.php now
        // resolves it, so a never-included config is never falsely-safe here.
        $plaintext = [];
        foreach (self::MANDATE_SURFACES as [$surface, $tlsKey, $requireKey, $envKey]) {
            /** @var mixed $tlsOn */
            $tlsOn = $serverConfig[$tlsKey] ?? false;
            /** @var mixed $mandate */
            $mandate = $serverConfig[$requireKey] ?? true;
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
            // S-hub-edge-35 (phlix-hub-edge-053): the open posture is a WINDOW,
            // so the line names the window rather than just the door. The
            // `signups OPEN` token is kept verbatim at the head of every arm —
            // it is what BootPostureTest and any operator journald grep match
            // on — and what follows is the part that changed.
            $window = SignupWindow::fromConfig($authConfig);
            $deadline = $window->deadline();
            if ($deadline === null) {
                // An explicit opt-out is a decision, and a decision must be
                // visible on every boot: same doctrine as the TLS mandate
                // opt-out line below. This is the ONLY voice that says it —
                // the gate itself now refuses silently, so a hub with no
                // time-box and no operator watching would otherwise be
                // permanently joinable with nothing in the log to show for it.
                $items[] = 'signups OPEN with NO time-box (' . SignupWindow::OPEN_UNTIL_ENV
                    . '=never): the deadline that closes self-service registration was opted out,'
                    . ' so only HUB_SIGNUPS_ENABLED=0 or the auth.signups_disabled setting closes the door';
            } else {
                $items[] = 'signups OPEN for the first ' . self::humanDuration($window->secondsRemaining() ?? 0)
                    . ' of boot (until ' . gmdate('c', $deadline) . '; length '
                    . SignupWindow::WINDOW_SECONDS_ENV . ', deadline ' . SignupWindow::OPEN_UNTIL_ENV
                    . ', HUB_SIGNUPS_ENABLED=0 after the first admin account)';
            }
        }

        return $items;
    }

    /**
     * Coarse human rendering of a seconds count for the boot line.
     *
     * Deliberately coarse (days/hours/minutes, never seconds): the line is one
     * of several on a busy boot and nobody reads a number below a minute
     * anyway; the exact figure lives in `/health`'s `signup_window` field,
     * which is the machine-readable surface.
     */
    private static function humanDuration(int $seconds): string
    {
        if ($seconds <= 0) {
            return '0 minutes';
        }

        $units = [
            'day' => 86_400,
            'hour' => 3_600,
            'minute' => 60,
        ];

        $parts = [];
        foreach ($units as $label => $size) {
            if ($seconds < $size) {
                continue;
            }
            $count = intdiv($seconds, $size);
            $parts[] = $count . ' ' . $label . ($count === 1 ? '' : 's');
            $seconds -= $count * $size;
            if (count($parts) === 2) {
                break;
            }
        }

        return $parts === [] ? 'under a minute' : implode(' ', $parts);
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

    /**
     * The LOUD OPT-OUT line for the S-tunnel-003 default flip (findings
     * hub-tunnel-003 / hub-tunnel-021), or null when every mandate is armed.
     *
     * The four `*_require_tls` mandates now SHIP TRUE, so a false value is no
     * longer a default anyone falls into — it is a decision. A decision that
     * re-opens a credential-bearing plaintext listener must be visible on
     * every boot: exactly ONE dated line naming each disabled setting (config
     * key + env name) and what it exposes, emitted once in the master process
     * at boot ({@see \Phlix\Hub\Application::boot()}) — never once per
     * consumer, because the syncplay/tunnel workers each resolve the same
     * knob and four voices would dilute this one to wallpaper.
     *
     * Only an explicit `false` counts: an absent key is the ARMED shipped
     * default, and a fresh install must be silent.
     *
     * And only a PLAINTEXT-capable surface counts: a surface whose `*_tls` is
     * ON binds wss://, so pinning its mandate false disabled a refusal — and
     * the line must not announce "every relayed request/response rides it in
     * the clear" about a socket that has no cleartext at all. The sibling
     * {@see self::openItems()} already reads it that way
     * (`$tlsOn !== true && $mandate !== true`); the strict `!== true` is kept
     * here too — a non-bool TLS flag buys no silence (fail-loud tie-break).
     *
     * @param array<string, mixed> $serverConfig the parsed `config/server.php` return
     *
     * @return string|null the single-line dated warning, or null when armed
     */
    public static function mandateOptOut(array $serverConfig): ?string
    {
        $disabled = [];
        foreach (self::MANDATE_SURFACES as [$surface, $tlsKey, $requireKey, , $requireEnvKey, $exposure]) {
            /** @var mixed $tlsOn */
            $tlsOn = $serverConfig[$tlsKey] ?? false;
            /** @var mixed $mandate */
            $mandate = $serverConfig[$requireKey] ?? true;
            if ($mandate === false && $tlsOn !== true) {
                $disabled[] = $surface . ': ' . $requireKey . ' DISABLED (' . $requireEnvKey
                    . '=0) — ' . $exposure . '; the listener falls back to warn-only plaintext';
            }
        }

        if ($disabled === []) {
            return null;
        }

        $line = '[phlix-hub] [' . gmdate('c') . '] ' . self::MANDATE_OPT_OUT_TOKEN . ': '
            . implode('; ', $disabled)
            . ' — opt-out is a security decision; re-enable by removing the false pin (docs/operator-hardening.md)';

        return str_replace(["\r", "\n"], ' ', $line);
    }
}
