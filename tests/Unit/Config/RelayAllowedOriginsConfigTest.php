<?php

/**
 * Phlix hub component: Config tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Config;

use Phlix\Hub\Relay\RelayOriginGate;
use PHPUnit\Framework\TestCase;

/**
 * S-tunnel-044 (hub-tunnel-034): the relay Origin allowlist is a REAL config
 * key, and its shipped default is the hub's own base origin — not empty, not
 * a wildcard. A browser served from `hub_base_url` must keep working on an
 * env-less boot; every other present Origin must be refused until the
 * operator opts in.
 *
 * @package Phlix\Hub\Tests\Unit\Config
 */
final class RelayAllowedOriginsConfigTest extends TestCase
{
    private const ENVS = [
        'HUB_RELAY_ALLOWED_ORIGINS',
        'HUB_BASE_URL',
        'HUB_PUBLIC_DOMAIN',
        'HUB_PORT',
    ];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::ENVS as $name) {
            $this->savedEnv[$name] = getenv($name);
            putenv($name);
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function serverConfig(): array
    {
        /** @var array<string, mixed> $config */
        $config = require __DIR__ . '/../../../config/server.php';

        return $config;
    }

    /**
     * @return mixed the `relay.allowed_origins` value
     */
    private function allowedOrigins(): mixed
    {
        /** @var array<string, mixed> $relay */
        $relay = $this->serverConfig()['relay'];

        return $relay['allowed_origins'] ?? null;
    }

    public function testDefaultIsTheHubBaseOriginNotWildcardNotEmpty(): void
    {
        // The env-less boot posture: the default is derived from hub_base_url
        // (here the localhost fallback), so the hub's own web UI keeps working
        // with zero operator action — and nothing else is granted.
        self::assertSame('http://localhost:8800', $this->allowedOrigins());

        $gate = RelayOriginGate::fromConfigValue($this->allowedOrigins());
        self::assertTrue($gate->allowsUpgradeOrigin('http://localhost:8800'));
        self::assertFalse($gate->allowsUpgradeOrigin('https://evil.example'));
        self::assertTrue($gate->allowsUpgradeOrigin(null), 'native clients are never gated');
    }

    public function testDefaultTracksHubBaseUrlOverride(): void
    {
        putenv('HUB_BASE_URL=https://hub.example.com');

        self::assertSame('https://hub.example.com', $this->allowedOrigins());
    }

    public function testDefaultTracksHubPublicDomainWhenBaseUrlUnset(): void
    {
        putenv('HUB_PUBLIC_DOMAIN=hub.example.org');

        self::assertSame('https://hub.example.org', $this->allowedOrigins());
    }

    public function testEnvOverridesTheDefaultEntirely(): void
    {
        putenv('HUB_RELAY_ALLOWED_ORIGINS=https://dash.example.com,https://admin.example.net');

        $gate = RelayOriginGate::fromConfigValue($this->allowedOrigins());
        self::assertTrue($gate->allowsUpgradeOrigin('https://dash.example.com'));
        self::assertTrue($gate->allowsUpgradeOrigin('https://admin.example.net'));
        // The base-origin default is REPLACED, not merged — an explicit
        // operator list is the whole truth.
        self::assertFalse($gate->allowsUpgradeOrigin('http://localhost:8800'));
    }

    public function testEmptyEnvMeansRefuseEveryPresentOrigin(): void
    {
        // `HUB_RELAY_ALLOWED_ORIGINS=` (set-but-empty) is the documented
        // "no browsers on this relay" posture, and the seam SHIPS it: this
        // key is read with a direct getenv(), so UNSET (false) falls back to
        // the hub-base default (pinned by the default tests above) while
        // SET-BUT-EMPTY yields the empty string that the gate parses as an
        // EMPTY allowlist — refuse every present origin, absent origins
        // still pass. (r1 major cure: the promise lives in README + config
        // comment + gate docblock; the seam now honors it for this key
        // without changing $envStr's empty-means-unset for any other.)
        putenv('HUB_RELAY_ALLOWED_ORIGINS=');

        self::assertSame('', $this->allowedOrigins());

        $denyAll = RelayOriginGate::fromConfigValue($this->allowedOrigins());
        self::assertFalse($denyAll->allowsUpgradeOrigin('http://localhost:8800'));
        self::assertFalse($denyAll->allowsUpgradeOrigin('https://dash.example.com'));
        self::assertTrue($denyAll->allowsUpgradeOrigin(null), 'native clients are never gated');
    }

    public function testWhitespaceOnlyEnvAlsoDeniesAll(): void
    {
        // A value that TRIMS to empty (a blank line pasted into an env file)
        // is the same deny-all posture, not a silent fall-through to the
        // same-origin default: the gate ignores blank entries, so every
        // present origin is refused and native clients still pass.
        putenv('HUB_RELAY_ALLOWED_ORIGINS=   ');

        self::assertSame('   ', $this->allowedOrigins());

        $denyAll = RelayOriginGate::fromConfigValue($this->allowedOrigins());
        self::assertFalse($denyAll->allowsUpgradeOrigin('http://localhost:8800'));
        self::assertTrue($denyAll->allowsUpgradeOrigin(null));
    }

    public function testApplicationSitesReadTheConfigKeyAndConstructTheGate(): void
    {
        $app = (string) file_get_contents(__DIR__ . '/../../../src/Application.php');

        self::assertStringContainsString(
            "\$relayConfig['allowed_origins']",
            $app,
            'Application must read the relay.allowed_origins key (a const fallback alone is theater)',
        );
        self::assertStringContainsString(
            'RelayOriginGate::fromConfigValue($relayAllowedOriginsRaw)',
            $app,
            'the parsed value must be what the gate is built from',
        );
        // Both doors get the SAME gate instance — one guarded door and one
        // open door is the partial fix this seat names.
        self::assertSame(
            2,
            substr_count($app, 'originGate: $relayOriginGate'),
            'both worker construction sites must pass the gate',
        );
    }
}
