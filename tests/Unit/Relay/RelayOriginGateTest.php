<?php

/**
 * Phlix hub component: Relay tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Relay;

use InvalidArgumentException;
use Phlix\Hub\Relay\RelayOriginGate;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * S-tunnel-044 (hub-tunnel-034): the Origin law of the relay upgrade doors,
 * pinned at the unit level. The worker tests pin the WIRING (the gate runs
 * pre-auth and the refusal actually terminates the upgrade); this class pins
 * the COMPARISON semantics — the four bypass shapes named in the seat, the
 * absent-header passthrough native clients depend on, and the fail-closed
 * edges for present-but-malformed input.
 *
 * @package Phlix\Hub\Tests\Unit\Relay
 */
final class RelayOriginGateTest extends TestCase
{
    private const ALLOWED = 'https://allowed.test';

    private function gate(string ...$entries): RelayOriginGate
    {
        return new RelayOriginGate(array_values($entries));
    }

    // ---- matching -------------------------------------------------------

    public function testExactOriginMatches(): void
    {
        self::assertTrue($this->gate(self::ALLOWED)->allowsUpgradeOrigin(self::ALLOWED));
    }

    public function testCaseVariantMatchesOnBothSides(): void
    {
        // Origin is case-insensitive on scheme+host: a wire value and an
        // allowlist entry may differ in case and must still match.
        self::assertTrue($this->gate(self::ALLOWED)->allowsUpgradeOrigin('HTTPS://Allowed.Test'));
        self::assertTrue($this->gate('HTTPS://ALLOWED.test')->allowsUpgradeOrigin(self::ALLOWED));
    }

    public function testDefaultPortExpansionMatchesExplicitDefault(): void
    {
        // Browsers omit :443 on https origins; an operator who writes the
        // explicit default port must not lock their own UI out.
        self::assertTrue($this->gate(self::ALLOWED)->allowsUpgradeOrigin('https://allowed.test:443'));
        self::assertTrue($this->gate('https://allowed.test:443')->allowsUpgradeOrigin(self::ALLOWED));
    }

    // ---- mismatching: the four bypass shapes ------------------------------

    public function testPortMismatchIsRefused(): void
    {
        // NOT a wildcard port: :8443 is a different origin and must not ride
        // the :443-less entry.
        self::assertFalse($this->gate(self::ALLOWED)->allowsUpgradeOrigin('https://allowed.test:8443'));
    }

    public function testSchemeSubstitutionIsRefused(): void
    {
        // The `evilhttp://allowed.test` shape: same host, different scheme —
        // a substring/prefix comparison would let this through.
        self::assertFalse($this->gate(self::ALLOWED)->allowsUpgradeOrigin('evilhttp://allowed.test'));
        // Downgrade attempt too: http is a different origin than https.
        self::assertFalse($this->gate(self::ALLOWED)->allowsUpgradeOrigin('http://allowed.test'));
    }

    public function testSuffixTraversalIsRefused(): void
    {
        // The `allowed.test.attacker.example` shape: the allowlisted host is
        // a PREFIX of the label chain — exact-host comparison refuses it.
        self::assertFalse($this->gate(self::ALLOWED)->allowsUpgradeOrigin('https://allowed.test.attacker.example'));
        // And the userinfo-shaped variant: `https://allowed.test@attacker.example`
        // parses to host attacker.example (RFC 3986 userinfo), never allowed.test.
        self::assertFalse($this->gate(self::ALLOWED)->allowsUpgradeOrigin('https://allowed.test@attacker.example'));
    }

    public function testPrefixTraversalOnHostIsRefused(): void
    {
        self::assertFalse($this->gate(self::ALLOWED)->allowsUpgradeOrigin('https://notallowed.test'));
        self::assertFalse($this->gate(self::ALLOWED)->allowsUpgradeOrigin('https://xallowed.test'));
    }

    // ---- absent Origin: the native-client passthrough ---------------------

    public function testAbsentOriginPassesEvenAgainstEmptyAllowlist(): void
    {
        // THE release-breaking regression this pins: phlix-server's
        // RelayConsumer, CLI probes and native apps never send Origin. The
        // header's ABSENCE (null) must pass untouched — under any allowlist,
        // including the refuse-everything empty one.
        $empty = $this->gate();
        self::assertTrue($empty->allowsUpgradeOrigin(null));
        self::assertTrue($this->gate(self::ALLOWED)->allowsUpgradeOrigin(null));
    }

    // ---- fail-closed edges -------------------------------------------------

    public function testPresentOriginAgainstEmptyAllowlistIsRefused(): void
    {
        // `HUB_RELAY_ALLOWED_ORIGINS=` (empty) = the "no browsers here"
        // posture, documented in README + config: refuse every present
        // origin, absent origins still pass (pinned above).
        self::assertFalse($this->gate()->allowsUpgradeOrigin(self::ALLOWED));
    }

    /**
     * A PRESENT malformed Origin fails CLOSED — even when a naive parser
     * would find the allowlisted host inside it (`https://allowed.test/`,
     * `https://user:pw@allowed.test` are exactly those shapes).
     */
    public function testEveryPresentMalformedOriginIsRefused(): void
    {
        $gate = $this->gate(self::ALLOWED);
        $malformed = [
            // Present-but-empty header (`Origin:` on the wire).
            '',
            '  ',
            // The opaque origin a sandboxed/file:// page serializes as.
            'null',
            // Not an origin at all: no scheme.
            'allowed.test',
            // Path / traversal shapes.
            'https://allowed.test/',
            'https://allowed.test/steal',
            'https://allowed.test?x=1',
            'https://allowed.test#frag',
            // Credentials smuggling shape.
            'https://user:pw@allowed.test',
            // Wildcard grant.
            'https://*.allowed.test',
            // Duplicate Origin headers merged by the vendor into "a,b".
            'https://allowed.test,https://evil.example',
            // Whitespace inside.
            'https://allowed. test',
        ];
        foreach ($malformed as $origin) {
            self::assertFalse(
                $gate->allowsUpgradeOrigin($origin),
                sprintf('present-but-malformed Origin %s must fail closed', var_export($origin, true)),
            );
        }
    }

    // ---- allowlist entry validation: fail LOUD at boot ---------------------

    public function testMalformedAllowlistEntryThrowsAtConstruction(): void
    {
        // A typo'd operator list must crash the boot, not silently deny every
        // browser origin at runtime (same law as CorsPolicy).
        $this->expectException(InvalidArgumentException::class);
        new RelayOriginGate(['https://allowed.test/']);
    }

    public function testNonStringAllowlistEntryThrowsAtConstruction(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new RelayOriginGate([42]);
    }

    public function testBlankEntriesAreIgnoredNotFatal(): void
    {
        // A trailing comma in `A,B,` is not a misconfiguration.
        $gate = new RelayOriginGate([self::ALLOWED, '', '  ']);
        self::assertTrue($gate->allowsUpgradeOrigin(self::ALLOWED));
    }

    // ---- config boundary parser ----------------------------------------------

    public function testFromConfigValueAcceptsCommaSeparatedString(): void
    {
        $gate = RelayOriginGate::fromConfigValue('https://a.test, https://b.test');
        self::assertTrue($gate->allowsUpgradeOrigin('https://a.test'));
        self::assertTrue($gate->allowsUpgradeOrigin('https://b.test'));
        self::assertFalse($gate->allowsUpgradeOrigin('https://c.test'));
    }

    public function testFromConfigValueAcceptsList(): void
    {
        $gate = RelayOriginGate::fromConfigValue([self::ALLOWED]);
        self::assertTrue($gate->allowsUpgradeOrigin(self::ALLOWED));
    }

    public function testFromConfigValueGarbageCollapsesToEmptyAllowlistNotFailOpen(): void
    {
        // null / wrong type → refuse every present origin; absent still passes.
        foreach ([null, 42, true, new stdClass()] as $garbage) {
            $gate = RelayOriginGate::fromConfigValue($garbage);
            self::assertFalse($gate->allowsUpgradeOrigin(self::ALLOWED), 'garbage config must not grant anything');
            self::assertTrue($gate->allowsUpgradeOrigin(null), 'garbage config must not break native clients');
        }
    }

    // ---- refusal shape -------------------------------------------------------

    public function testRefusalIsRawHttpBeforeUpgrade(): void
    {
        // The bytes the hook writes must be a raw HTTP status line — a WS
        // close frame here would mean the 101 already went out.
        self::assertStringStartsWith('HTTP/1.1 403', RelayOriginGate::REFUSAL_RESPONSE);
        self::assertStringEndsWith("\r\n\r\n", RelayOriginGate::REFUSAL_RESPONSE);
    }
}
