<?php

/**
 * Phlix hub component: Runtime tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Runtime;

use Phlix\Hub\Common\Http\TrustedProxyResolver;
use Phlix\Hub\Runtime\TrustedProxyBootAudit;
use PHPUnit\Framework\TestCase;

/**
 * Pins for {@see TrustedProxyBootAudit} (S-tunnel-045 / hub-tunnel-035): the
 * one consolidated [phlix-hub] WARN TRUSTED-PROXIES boot advisory.
 *
 * The law being pinned is the SHAPE and the four-combination SILENCE, not
 * enforcement — this class warns and enforces nothing (the resolver's
 * right-to-left XFF walk still does all the real work, untouched). A wide
 * proxy list stacked on a wildcard bind must print exactly one line; every
 * other combination must print nothing at all.
 *
 * @package Phlix\Hub\Tests\Unit\Runtime
 */
final class TrustedProxyBootAuditTest extends TestCase
{
    /**
     * Combination 1 (the WARN case): the list covers non-loopback space AND
     * a listener binds a wildcard address.
     */
    public function testWideProxiesWithWildcardBindEmitOneLine(): void
    {
        $line = TrustedProxyBootAudit::warning(
            ['127.0.0.0/8', '::1/128', '0.0.0.0/0'],
            ['host' => '0.0.0.0'],
        );

        self::assertIsString($line);
        self::assertStringStartsWith('[phlix-hub] WARN ' . TrustedProxyBootAudit::WARNING_TOKEN . ': ', $line);
        self::assertStringNotContainsString("\n", $line);
        self::assertStringNotContainsString("\r", $line);
        // Actionable on its own: names the offending entry, the wildcard
        // bind's env key, the spoof law at stake, and the fix.
        self::assertStringContainsString('0.0.0.0/0', $line);
        self::assertStringContainsString('HUB_HOST', $line);
        self::assertStringContainsString('X-Forwarded-For', $line);
        self::assertStringContainsString('TRUSTED_PROXIES', $line);
        self::assertStringContainsString('docs/operator-hardening.md', $line);
    }

    /**
     * Combination 2: wildcard binds but the list is loopback-only (the
     * shipped default) — silence. The default deployment must never WARN.
     */
    public function testLoopbackOnlyListIsSilentEvenWithWildcardBinds(): void
    {
        self::assertNull(TrustedProxyBootAudit::warning(
            TrustedProxyResolver::DEFAULT_TRUSTED_PROXIES,
            [],
        ));
        self::assertNull(TrustedProxyBootAudit::warning(
            ['127.0.0.1', '::1', '127.0.0.0/8'],
            ['host' => '0.0.0.0', 'relay_bind_host' => '0.0.0.0'],
        ));
    }

    /**
     * Combination 3: a wide list but nothing binds a wildcard address — a
     * stranger can never be a direct peer, so the wide trust is inert here
     * and there is nothing to say.
     */
    public function testWideProxiesBehindLoopbackOnlyBindsAreSilent(): void
    {
        $server = [
            'host' => '127.0.0.1',
            'relay_bind_host' => '127.0.0.1',
            'federation_bind_host' => '10.0.0.5',
            'ws_bind_host' => '10.0.0.5',
        ];

        self::assertNull(TrustedProxyBootAudit::warning(['0.0.0.0/0'], $server));
    }

    /**
     * Combination 4 (fully hardened): narrow list AND no wildcard binds —
     * silence is the pass condition, same doctrine as BootPosture.
     */
    public function testHardenedCombinationIsSilent(): void
    {
        self::assertSame([], TrustedProxyBootAudit::wildcardBinds([
            'host' => '127.0.0.1',
            'relay_bind_host' => '::1',
            'federation_bind_host' => '10.0.0.5',
            'ws_bind_host' => '10.0.0.5',
        ]));
        self::assertNull(TrustedProxyBootAudit::warning(
            TrustedProxyResolver::DEFAULT_TRUSTED_PROXIES,
            ['host' => '127.0.0.1', 'relay_bind_host' => '127.0.0.1',
                'federation_bind_host' => '127.0.0.1', 'ws_bind_host' => '127.0.0.1'],
        ));
    }

    /**
     * Missing bind keys must read as the shipped default (0.0.0.0, public) —
     * never as a falsely-safe posture — and IPv6 any is as public as IPv4 any.
     */
    public function testMissingBindKeysDefaultToWildcard(): void
    {
        $binds = TrustedProxyBootAudit::wildcardBinds(['host' => '::']);

        self::assertContains('HTTP front door (HUB_HOST)', $binds);
        // The three absent keys default to 0.0.0.0, same as BootPosture.
        self::assertContains('relay :8802 (HUB_RELAY_BIND)', $binds);
        self::assertContains('federation :8805 (HUB_FEDERATION_BIND)', $binds);
        self::assertContains('client/syncplay :8803+:8804 (HUB_WS_BIND)', $binds);
    }

    /**
     * The width law itself, entry by entry: loopback space is narrow,
     * everything a stranger can hold is wide, and unmatchable garbage is
     * neither (it can never trust a peer, so it must not cause a WARN).
     */
    public function testCoversNonLoopbackSpacePerEntry(): void
    {
        // Narrow: IPv4 /8-or-narrower on 127.x, exact ::1/128, exact loopback IPs.
        foreach (['127.0.0.1', '::1', '127.0.0.0/8', '127.1.2.3/16', '127.0.0.0/32'] as $narrow) {
            self::assertFalse(TrustedProxyBootAudit::coversNonLoopbackSpace($narrow), "$narrow is loopback-only");
        }

        // Wide: anything reaching non-loopback space.
        $wide = ['0.0.0.0/0', '10.0.0.0/8', '192.168.1.0/24', '203.0.113.7', '::/0', 'fe80::/10', '126.0.0.0/7'];
        foreach ($wide as $entry) {
            self::assertTrue(TrustedProxyBootAudit::coversNonLoopbackSpace($entry), "$entry covers non-loopback space");
        }

        // Garbage / unmatchable: the resolver's ipMatches() rejects all of
        // these, so they widen nobody's trust and must not WARN.
        foreach (['', 'not-an-ip', '10.0.0.0/xx', '10.0.0.0/33', '::1/129', '127.0.0.0/-1'] as $garbage) {
            self::assertFalse(TrustedProxyBootAudit::coversNonLoopbackSpace($garbage), "$garbage is unmatchable");
        }
    }

    /**
     * Wiring pin: the emission really lives in the master-process boot path
     * (Application's HTTP worker setup) beside the BOOT-POSTURE precedent,
     * sources the list from the resolver's own configuredProxies() so the
     * audit can never disagree with what the resolver actually trusts, and
     * prints exactly one fwrite of the line.
     */
    public function testBootEmissionIsWiredInApplication(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/src/Application.php');
        self::assertIsString($source);
        self::assertStringContainsString('use Phlix\Hub\Runtime\TrustedProxyBootAudit;', $source);
        self::assertStringContainsString('TrustedProxyBootAudit::warning(', $source);
        self::assertStringContainsString('TrustedProxyResolver::configuredProxies()', $source);
        self::assertStringContainsString("fwrite(STDERR, \$proxyWarning . PHP_EOL);", $source);
        self::assertSame(1, substr_count($source, 'TrustedProxyBootAudit::warning('));
    }
}
