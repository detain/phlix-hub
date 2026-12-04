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
 * consolidated [phlix-hub] BOOT-POSTURE boot advisory.
 *
 * The law being pinned is the SHAPE and the SILENCE, not enforcement — this
 * class warns and enforces nothing (the `*_require_tls` mandates and the
 * per-listener advisories still do all the refusing, untouched). Defaults
 * read fully-open; a fully hardened config must produce NO line at all; each
 * still-open knob must name its exact env key so the warning is actionable
 * on its own.
 *
 * @package Phlix\Hub\Tests\Unit\Runtime
 */
final class BootPostureTest extends TestCase
{
    /**
     * A completely default config (empty arrays = "include never happened"):
     * every knob is at its shipped-open default, so every family appears.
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
        foreach (['HUB_RELAY_TLS', 'HUB_CLIENT_RELAY_TLS', 'HUB_SYNCPLAY_TLS', 'HUB_FEDERATION_TLS'] as $knob) {
            self::assertStringContainsString($knob, $line, "plaintext family names $knob");
        }
        self::assertStringContainsString('signups OPEN', $line);
        self::assertStringContainsString('HUB_SIGNUPS_ENABLED', $line);
        self::assertStringContainsString('docs/operator-hardening.md', $line);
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
}
