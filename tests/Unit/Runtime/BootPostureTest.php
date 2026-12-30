<?php

/**
 * Phlix hub component: Runtime tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Runtime;

use Phlix\Hub\Runtime\BootPosture;
use PHPUnit\Framework\TestCase;

/**
 * Pins for {@see BootPosture} (S-hub-edge-34 / phlix-hub-edge-043): the one
 * consolidated [phlix-hub] BOOT-POSTURE boot advisory, and since S-tunnel-003
 * the dated [phlix-hub] TLS-MANDATE-OPT-OUT line that names every `*_require_tls`
 * mandate an operator pinned false.
 *
 * The law being pinned is the SHAPE and the SILENCE, not enforcement — these
 * classes warn and enforce nothing (the `*_require_tls` mandates and the
 * per-listener advisories still do all the refusing, untouched). Binds and
 * signups read fully-open by default; since S-tunnel-003 the four mandates
 * ship ARMED, so an empty config no longer lists plaintext WS surfaces (an
 * armed mandate is enforced-hard, not open). A fully hardened config must
 * produce NO line at all; each still-open knob must name its exact env key so
 * the warning is actionable on its own.
 *
 * @package Phlix\Hub\Tests\Unit\Runtime
 */
final class BootPostureTest extends TestCase
{
    /**
     * A completely default config (empty arrays = "include never happened"):
     * binds and signups are at their shipped-open defaults, so those families
     * appear. The four WS surfaces do NOT: since S-tunnel-003 the shipped
     * mandate default is ARMED (absent key = true, mirroring config/server.php
     * itself), and an armed mandate is enforced-hard, never warn-only open.
     */
    public function testDefaultsProduceOneConsolidatedWarningLine(): void
    {
        $line = BootPosture::warning([], []);

        self::assertIsString($line);
        self::assertStringStartsWith('[phlix-hub] ' . BootPosture::WARNING_TOKEN . ': ', $line);
        self::assertStringNotContainsString("\n", $line);
        self::assertStringNotContainsString("\r", $line);

        // All four bind families and the signup default are named, env keys
        // included — the warning must be actionable without opening a doc.
        foreach (['HUB_HOST', 'HUB_RELAY_BIND', 'HUB_FEDERATION_BIND', 'HUB_WS_BIND'] as $knob) {
            self::assertStringContainsString($knob, $line, "bind family names $knob");
        }
        // S-tunnel-003 default flip: an absent mandate key now reads ARMED, so
        // the fully-default config has NO plaintext ws:// item at all.
        self::assertStringNotContainsString(
            'plaintext ws://',
            $line,
            'shipped-armed mandates must not read as warn-only-open (S-tunnel-003)',
        );
        self::assertStringContainsString('signups OPEN', $line);
        self::assertStringContainsString('HUB_SIGNUPS_ENABLED', $line);
        self::assertStringContainsString('docs/operator-hardening.md', $line);
    }

    /**
     * S-tunnel-003 flip pin: a config whose mandates are explicitly pinned
     * false (the opt-out shape every pre-flip operator file holds) DOES list
     * the four surfaces warn-only-open again — the openItems() reading of a
     * pinned-false mandate is unchanged, only the absent-key default moved.
     */
    public function testPinnedFalseMandatesListThePlaintextSurfacesAgain(): void
    {
        $server = [
            'host' => '127.0.0.1',
            'relay_bind_host' => '127.0.0.1',
            'federation_bind_host' => '127.0.0.1',
            'ws_bind_host' => '127.0.0.1',
            'relay_require_tls' => false,
            'client_relay_require_tls' => false,
            'syncplay_require_tls' => false,
            'federation_require_tls' => false,
        ];

        $items = BootPosture::openItems($server, ['signups_enabled' => false]);

        self::assertCount(1, $items);
        self::assertStringContainsString('plaintext ws://', $items[0]);
        foreach (['relay :8802', 'client-relay :8803', 'syncplay :8804', 'federation :8805'] as $surface) {
            self::assertStringContainsString($surface, $items[0], "opt-out must list $surface");
        }
    }

    /**
     * Fully hardened deployment → total silence: warning() returns null and
     * openItems() is empty. The silence IS the pass condition.
     */
    public function testHardenedConfigIsSilent(): void
    {
        $server = [
            'host' => '127.0.0.1',
            'relay_bind_host' => '127.0.0.1',
            'federation_bind_host' => '10.0.0.5',
            'ws_bind_host' => '10.0.0.5',
            'relay_tls' => true,
            'client_relay_tls' => true,
            'syncplay_tls' => true,
            'federation_tls' => true,
        ];
        $auth = ['signups_enabled' => false];

        self::assertSame([], BootPosture::openItems($server, $auth));
        self::assertNull(BootPosture::warning($server, $auth));
    }

    /**
     * Mandate armed + TLS off = the listener refuses a plaintext bind, so it
     * is enforced-hard, NOT warn-only, and must not appear in the open list.
     */
    public function testRequireTlsMandateRemovesPlaintextItem(): void
    {
        $server = [
            'host' => '127.0.0.1',
            'relay_bind_host' => '127.0.0.1',
            'federation_bind_host' => '127.0.0.1',
            'ws_bind_host' => '127.0.0.1',
            'relay_tls' => false,
            'relay_require_tls' => true,
            'client_relay_tls' => true,
            'syncplay_tls' => true,
            'federation_tls' => true,
        ];

        $items = BootPosture::openItems($server, ['signups_enabled' => false]);
        self::assertSame([], $items, 'armed mandate + hardened everything = silent');
    }

    /**
     * The warn-only case of that same surface: TLS off AND mandate off is
     * still open, and the item names the closing env key.
     */
    public function testWarnOnlyPlaintextSurfaceIsListed(): void
    {
        $server = [
            'host' => '127.0.0.1',
            'relay_bind_host' => '127.0.0.1',
            'federation_bind_host' => '127.0.0.1',
            'ws_bind_host' => '127.0.0.1',
            'relay_tls' => false,
            'relay_require_tls' => false,
            'client_relay_tls' => true,
            'syncplay_tls' => true,
            'federation_tls' => true,
        ];

        $items = BootPosture::openItems($server, ['signups_enabled' => false]);
        self::assertCount(1, $items);
        self::assertStringContainsString('relay :8802', $items[0]);
        self::assertStringContainsString('HUB_RELAY_TLS=1', $items[0]);
    }

    /**
     * Missing keys must read as the shipped defaults (open), never as a
     * falsely-safe posture — and IPv6 any is as public as IPv4 any.
     */
    public function testMissingKeysDefaultOpenAndIpv6AnyCountsAsPublic(): void
    {
        $items = BootPosture::openItems(
            [
                'host' => '::',
                'relay_bind_host' => '127.0.0.1',
                'federation_bind_host' => '127.0.0.1',
                'ws_bind_host' => '127.0.0.1',
            ],
            [],
        );

        self::assertNotEmpty($items);
        self::assertStringContainsString('HUB_HOST', $items[0]);
        // signups key absent -> defaults open (same doctrine as AuthServicesProvider).
        self::assertStringContainsString('signups OPEN', implode(';', $items));
    }

    /**
     * Wiring pin: the emission really lives in the master-process boot path
     * (Application::boot()) beside the RateLimiter notice precedent, and
     * reads auth config through the injected auth_config_path — the same
     * include-if-file shape AuthServicesProvider uses.
     */
    public function testBootEmissionIsWiredInApplication(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/src/Application.php');
        self::assertIsString($source);
        self::assertStringContainsString('use Phlix\Hub\Runtime\BootPosture;', $source);
        self::assertStringContainsString('BootPosture::warning($this->config, $authConfig)', $source);
        self::assertStringContainsString("fwrite(STDERR, \$postureWarning . PHP_EOL);", $source);
        self::assertStringContainsString("\$this->config['auth_config_path'] ?? null", $source);
    }

    // ---- S-tunnel-003: the LOUD OPT-OUT line --------------------------------

    /**
     * Fresh-config posture: with every mandate at its shipped ARMED default
     * (absent key = true) there is nothing to announce — silence is the pass,
     * same doctrine as warning().
     */
    public function testMandateOptOutIsSilentWhenNothingIsDisabled(): void
    {
        self::assertNull(BootPosture::mandateOptOut([]));
        self::assertNull(BootPosture::mandateOptOut([
            'relay_require_tls' => true,
            'client_relay_require_tls' => true,
            'syncplay_require_tls' => true,
            'federation_require_tls' => true,
        ]));
    }

    /**
     * One pinned-false mandate = EXACTLY ONE line (not one per consumer — the
     * four workers each resolve the same knob and this is the single emission
     * point), DATED, naming the setting key, its env, and the consequence.
     */
    public function testMandateOptOutEmitsOneDatedLineNamingTheSetting(): void
    {
        $line = BootPosture::mandateOptOut(['relay_require_tls' => false]);

        self::assertIsString($line);
        self::assertStringStartsWith('[phlix-hub] ', $line);
        self::assertStringContainsString(BootPosture::MANDATE_OPT_OUT_TOKEN, $line);
        // Dated: an ISO-8601 timestamp (year + 'T' + time + offset) sits in
        // the line, so an operator can tell WHICH boot opted out.
        self::assertMatchesRegularExpression(
            '/\[\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}\]/',
            $line,
            'the opt-out line must carry a dated timestamp',
        );
        self::assertStringContainsString('relay_require_tls', $line, 'the line names the SETTING');
        self::assertStringContainsString('HUB_RELAY_REQUIRE_TLS', $line, 'and the env that carries it');
        self::assertStringContainsString('relay :8802', $line, 'and the surface it exposes');
        self::assertStringContainsString('enrollment JWT', $line, 'and the security consequence');
        // Exactly one line, and exactly one surface named — the other three
        // mandates are armed and must not be dragged into a false opt-out.
        self::assertStringNotContainsString("\n", $line);
        self::assertSame(1, substr_count($line, 'DISABLED'));
        foreach (['client_relay_require_tls', 'syncplay_require_tls', 'federation_require_tls'] as $armed) {
            self::assertStringNotContainsString($armed, $line, "armed mandate $armed must not be named");
        }
    }

    /**
     * Multiple pinned-false mandates fold into the SAME one line — one
     * emission point, one voice per boot, every disabled setting named.
     */
    public function testMandateOptOutFoldsEveryDisabledSettingIntoOneLine(): void
    {
        $line = BootPosture::mandateOptOut([
            'relay_require_tls' => false,
            'syncplay_require_tls' => false,
        ]);

        self::assertIsString($line);
        self::assertSame(2, substr_count((string) $line, 'DISABLED'));
        self::assertStringContainsString('relay_require_tls', (string) $line);
        self::assertStringContainsString('syncplay_require_tls', (string) $line);
        // Only ONE token occurrence = one line, not two.
        self::assertSame(1, substr_count((string) $line, BootPosture::MANDATE_OPT_OUT_TOKEN));
    }

    /**
     * Wiring pin: the opt-out emission is in the master-process boot path
     * beside the BOOT-POSTURE precedent it follows, reading the whole parsed
     * server config once — never from the four worker consumers.
     */
    public function testMandateOptOutEmissionIsWiredOnceInApplication(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/src/Application.php');
        self::assertIsString($source);
        self::assertStringContainsString('BootPosture::mandateOptOut($this->config)', $source);
        self::assertStringContainsString("fwrite(STDERR, \$optOutWarning . PHP_EOL);", $source);
        // The workers themselves must NOT each emit it — the count is the law.
        self::assertSame(
            1,
            substr_count($source, 'BootPosture::mandateOptOut('),
            'exactly one emission point in the boot path',
        );
    }
}
