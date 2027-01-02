<?php

/**
 * Phlix hub component: Config tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Config;

use Phlix\Hub\Application;
use Phlix\Hub\Federation\FederationPeerManager;
use Phlix\Hub\Relay\ClientRelayWorker;
use Phlix\Hub\Relay\FederationWorker;
use Phlix\Hub\Relay\RelayWorker;
use Phlix\Hub\Runtime\BootPosture;
use Phlix\Hub\SyncPlay\SyncPlayRelayWorker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * S-edge-003 (finding phlix-hub-edge-003): the WS listeners' TLS-mandate
 * default, pinned at the SINK from the real config file — both directions.
 *
 * ## The option this seat had to choose, and did
 *
 * The finding offered two ways to stop a fresh hub standing up credential-
 * bearing cleartext listeners: arm the four `*_require_tls` mandates by
 * default, or move the bind hosts to 127.0.0.1. The chosen option is
 * MANDATE-ARMED, and the choice is not a preference here — BootPosture's
 * documented doctrine already binds it: its class docblock says the class
 * "decides NOTHING, changes NOTHING, and refuses NOTHING — every enforcement
 * law stays exactly where it was (the `*_require_tls` mandates, the per-
 * listener `tlsBootPosture()` refusals)", so the enforcement seat is the
 * mandate, and the acceptance's "refuses/announces per its documented
 * choice" means ANNOUNCES. The loopback alternative is additionally owner-
 * blocked on disk: config/server.php's ws_bind_host comment records that
 * "an estate-wide bind default change is an owner call; this key makes the
 * documented 'front it with a local proxy, pin the bind' escape REAL" — the
 * binds stay 0.0.0.0 on purpose and this test pins that too, so a future
 * lane cannot silently choose the other option either.
 *
 * ## What is chained here (the sink, not the array)
 *
 * Each pin runs the production chain end to end:
 *
 *   env (unset / opt-out spelling)
 *     -> config/server.php include
 *          (the template law: filter_var BOOLEAN over the `!== ''` guard)
 *     -> Application::{relay,clientRelay,syncplay}RequireTlsFromConfig()
 *        / FederationPeerManager::federationMandateFromConfig()
 *          (the exact resolvers boot() uses for the four surfaces)
 *     -> {Relay,ClientRelay,SyncPlay,Federation}Worker::tlsBootPosture()
 *          (the tri-state start() reads to throw / advisory / bind)
 *     -> FederationPeerManager::publishDialMandateFromConfig()
 *        + requireTlsForDial() + outboundDialPosture()
 *          (the :8805 BOTH-ENDS leg boot wires in the master, pre-fork)
 *     -> BootPosture::mandateOptOut() + warning()
 *          (the announce voice boot() emits once per boot)
 *
 * The fresh-config direction: all four mandates resolve strict-`true`, all
 * four `*_tls` flags stay opt-in `false`, every listener's effective bind
 * posture is `refused` (a fresh hub cannot bind a cleartext WS socket), the
 * dial mirror arms too, and BootPosture is silent about opt-outs while
 * still naming the deliberately-open 0.0.0.0 binds on the BOOT-POSTURE
 * line — enforced-hard surfaces are NOT listed as warn-only plaintext.
 *
 * The opt-out direction (the breaking-change escape hatch): one explicit
 * `HUB_*_REQUIRE_TLS=0` restores that surface's warn-only plaintext bind
 * (`advisory`), leaves the other three armed (`refused` — the half-flip
 * guard), and speaks exactly once on the dated TLS-MANDATE-OPT-OUT line
 * naming the disabled key, its env spelling, and the warn-only fallback.
 * For federation the pin moves BOTH ends together, listener and leaf dial.
 *
 * A spelling truth table over all four envs pins WHERE the lines are:
 * unset and set-but-empty arm (the `!== ''` guard folds empty into the
 * default — an operator's blank line must never silently disarm a
 * mandate), while '0'/'false'/'off' restore plaintext (a mandate that
 * could not be opted out would brick the documented proxy-fronted shape;
 * the flip is only safe because the exit is real and loud).
 *
 * @package Phlix\Hub\Tests\Unit\Config
 */
final class WsTlsMandateDefaultsTest extends TestCase
{
    /**
     * Every env this chain reads, saved and unset in setUp() so the
     * template is always observed at its shipped posture, never at a
     * foreign ambient.
     */
    private const MANAGED_ENV = [
        'HUB_RELAY_REQUIRE_TLS',
        'HUB_CLIENT_RELAY_REQUIRE_TLS',
        'HUB_SYNCPLAY_REQUIRE_TLS',
        'HUB_FEDERATION_REQUIRE_TLS',
        'HUB_RELAY_TLS',
        'HUB_CLIENT_RELAY_TLS',
        'HUB_SYNCPLAY_TLS',
        'HUB_FEDERATION_TLS',
    ];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::MANAGED_ENV as $name) {
            $this->savedEnv[$name] = getenv($name);
            putenv($name);
        }

        // The dial mirror is process-static and boot() publishes to it for
        // real; start every test from the never-booted shape so a foreign
        // export cannot stand in for this file's own chain.
        FederationPeerManager::resetDialMandateFromConfig();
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

        FederationPeerManager::resetDialMandateFromConfig();

        parent::tearDown();
    }

    /**
     * The four mandate-governed WS surfaces, same labels BootPosture prints.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string}>
     *         [BootPosture surface label, `*_tls` key, `*_require_tls` key,
     *          mandate env, TLS-flag env]
     */
    public static function surfaces(): array
    {
        return [
            'relay :8802' => [
                'relay :8802',
                'relay_tls',
                'relay_require_tls',
                'HUB_RELAY_REQUIRE_TLS',
                'HUB_RELAY_TLS',
            ],
            'client-relay :8803' => [
                'client-relay :8803',
                'client_relay_tls',
                'client_relay_require_tls',
                'HUB_CLIENT_RELAY_REQUIRE_TLS',
                'HUB_CLIENT_RELAY_TLS',
            ],
            'syncplay :8804' => [
                'syncplay :8804',
                'syncplay_tls',
                'syncplay_require_tls',
                'HUB_SYNCPLAY_REQUIRE_TLS',
                'HUB_SYNCPLAY_TLS',
            ],
            'federation :8805' => [
                'federation :8805',
                'federation_tls',
                'federation_require_tls',
                'HUB_FEDERATION_REQUIRE_TLS',
                'HUB_FEDERATION_TLS',
            ],
        ];
    }

    /**
     * Env spellings x the bool each MUST resolve to at the config layer
     * (filter_var BOOLEAN over the `!== ''`-guarded getenv). null
     * spelling means "leave the env unset" — the shipped-default row.
     *
     * @return array<string, array{0: string, 1: string, 2: string|null, 3: bool}>
     *         [mandate key, mandate env, spelling, expected]
     */
    public static function mandateSpellings(): array
    {
        $spellings = [
            // The default itself: a template that drifted back to 'false'
            // (the pre-S-tunnel-003 shape) reddens every unset row here
            // AND the fresh-config pin, at the posture sink, not just the
            // array.
            'unset -> ARMED shipped default' => [null, true],
            // Set-but-empty is the operator's blank line, folded to the
            // default by the `!== ''` guard; dropping that guard would
            // make `HUB_*_REQUIRE_TLS=` silently disarm every mandate
            // (fail-open typo) — these rows convict it.
            'empty -> ARMED (empty folds to the default)' => ['', true],
            "'0' -> disarmed (the documented opt-out)" => ['0', false],
            "'false' -> disarmed (filter_var boolean)" => ['false', false],
            "'off' -> disarmed (filter_var boolean)" => ['off', false],
            "'1' -> armed" => ['1', true],
            "'true' -> armed (filter_var boolean)" => ['true', true],
            "'on' -> armed (filter_var boolean)" => ['on', true],
        ];

        $rows = [];
        foreach (self::surfaces() as $label => [, , $mandateKey, $mandateEnv]) {
            foreach ($spellings as $spelling => [$value, $expected]) {
                $rows[$label . ': ' . $spelling] = [$mandateKey, $mandateEnv, $value, $expected];
            }
        }

        return $rows;
    }

    /**
     * The env-less boot: every mandate ships ARMED and every listener's
     * EFFECTIVE bind posture is `refused` — a fresh hub has no cleartext
     * WS socket at all, on any of the four surfaces or the dial end.
     */
    public function testFreshEnvlessBootArmsAllFourMandatesAndRefusesEveryPlaintextBind(): void
    {
        $config = $this->serverConfig();

        foreach (self::surfaces() as $label => [, $tlsKey, $mandateKey]) {
            // Read the TLS flag into the posture BEFORE the assertions below
            // narrow its array offset (phpstan-phpunit would otherwise call
            // the `=== true` comparison always-false — same value, proven
            // type).
            $tlsOn = $config[$tlsKey] === true;

            self::assertIsBool(
                $config[$mandateKey],
                "$label: $mandateKey must resolve a strict bool, not an env string",
            );
            self::assertTrue(
                $config[$mandateKey],
                "$label: $mandateKey must ship ARMED with no env set (the S-tunnel-003 flip this seat pins)",
            );
            self::assertFalse(
                $config[$tlsKey],
                "$label: $tlsKey stays opt-in false — the MANDATE is what arms the surface,"
                . ' never a silent TLS enablement',
            );

            $mandate = self::resolveMandate($mandateKey, $config);
            self::assertTrue($mandate, "$label: boot's resolver must read the fresh template as armed");
            self::assertSame(
                'refused',
                self::bindPosture($mandateKey, $tlsOn, $mandate),
                "$label: the effective bind posture start() acts on must be `refused`"
                . ' — plaintext must throw before any socket',
            );
        }

        // :8805 both-ends law, executed: what boot() publishes pre-fork is
        // what the leaf dial reads, and an armed mandate refuses a ws://
        // dial exactly as it refuses the cleartext bind.
        self::assertTrue(
            FederationPeerManager::publishDialMandateFromConfig($config),
            'the dial mirror must be published ARMED from a fresh config',
        );
        self::assertTrue(
            FederationPeerManager::requireTlsForDial(),
            'the leaf dial must read the published armed mandate',
        );
        self::assertSame(
            'refused',
            FederationPeerManager::outboundDialPosture('ws', FederationPeerManager::requireTlsForDial()),
            'the leaf dial posture must be `refused` — one mandate, both ends of the link',
        );
    }

    /**
     * The announce half of BootPosture's documented choice, at the fresh
     * posture: silence about opt-outs (nobody made one), the open binds
     * named (the chosen option keeps them 0.0.0.0 ON PURPOSE), and no
     * armed surface listed as warn-only plaintext (enforced-hard is not a
     * warning).
     */
    public function testFreshBootAnnouncesOpenBindsAndStaysSilentOnOptOuts(): void
    {
        $config = $this->serverConfig();

        // The option record, pinned executably: the binds are NOT flipped
        // to loopback — that estate-wide default change stays an owner
        // call (config/server.php comment), and arming the mandates is the
        // chosen cure. A lane flipping these literals without the owner's
        // word reddens this pin on purpose.
        $binds = [
            'host' => 'HUB_HOST',
            'relay_bind_host' => 'HUB_RELAY_BIND',
            'federation_bind_host' => 'HUB_FEDERATION_BIND',
            'ws_bind_host' => 'HUB_WS_BIND',
        ];
        foreach ($binds as $bindKey => $bindEnv) {
            self::assertSame(
                '0.0.0.0',
                $config[$bindKey],
                "$bindKey: the chosen option keeps binds open — narrowing is the operator's documented call",
            );
        }

        self::assertNull(
            BootPosture::mandateOptOut($config),
            'a fresh install disabled no mandate — the opt-out line must be silent',
        );

        $warning = BootPosture::warning($config, []);
        self::assertIsString($warning, 'open binds + open signups must fold into one BOOT-POSTURE line');
        self::assertStringContainsString(BootPosture::WARNING_TOKEN, $warning);
        self::assertStringContainsString(
            'bound to 0.0.0.0',
            $warning,
            'the public binds must be announced under the chosen option',
        );
        foreach (array_values($binds) as $bindEnv) {
            self::assertStringContainsString(
                $bindEnv,
                $warning,
                "the BOOT-POSTURE line must name the $bindEnv escape",
            );
        }
        self::assertStringNotContainsString(
            'plaintext ws://',
            $warning,
            'an armed mandate is enforced-hard, not warn-only — a plaintext item here'
            . ' means a mandate default went loose',
        );
    }

    /**
     * The explicit opt-out, both directions of the contract: pinning one
     * mandate false restores THAT surface's warn-only plaintext bind with
     * the dated TLS-MANDATE-OPT-OUT advisory, and touches none of the
     * other three (the half-flip guard — each mandate is its own
     * decision).
     *
     * @param string $label      BootPosture surface label.
     * @param string $tlsKey     The `*_tls` config key.
     * @param string $mandateKey The `*_require_tls` config key.
     * @param string $mandateEnv The documented opt-out env.
     * @param string $tlsEnv     The TLS-flag env (the warning's cure hint names it).
     */
    #[DataProvider('surfaces')]
    public function testExplicitOptOutEnvRestoresPlaintextWithAdvisoryLine(
        string $label,
        string $tlsKey,
        string $mandateKey,
        string $mandateEnv,
        string $tlsEnv
    ): void {
        putenv($mandateEnv . '=0');
        $config = $this->serverConfig();

        self::assertIsBool($config[$mandateKey]);
        self::assertFalse(
            $config[$mandateKey],
            "$label: $mandateEnv=0 MUST resolve false — this is the escape hatch"
            . ' that makes the default flip non-breaking',
        );

        $mandate = self::resolveMandate($mandateKey, $config);
        self::assertFalse($mandate, "$label: boot's resolver must honour the pinned opt-out");
        self::assertSame(
            'advisory',
            self::bindPosture($mandateKey, $config[$tlsKey] === true, $mandate),
            "$label: the opt-out restores the warn-only plaintext bind"
            . ' (ws:// with a loud advisory), never a refusal',
        );

        // Half-flip guard: one opt-out is one decision, not four.
        foreach (self::surfaces() as $otherLabel => [, $otherTlsKey, $otherMandateKey]) {
            if ($otherMandateKey === $mandateKey) {
                continue;
            }
            $otherMandate = self::resolveMandate($otherMandateKey, $config);
            self::assertTrue(
                $otherMandate,
                "$otherLabel: must stay ARMED while $label is opted out",
            );
            self::assertSame(
                'refused',
                self::bindPosture($otherMandateKey, $config[$otherTlsKey] === true, $otherMandate),
                "$otherLabel: an unrelated opt-out must not loosen this bind posture",
            );
        }

        // :8805's dial end follows its listener end in both directions.
        $published = FederationPeerManager::publishDialMandateFromConfig($config);
        $dialArmed = $mandateKey !== 'federation_require_tls';
        self::assertSame(
            $dialArmed,
            $published,
            'the published dial mandate must track the opt-out (boot pre-fork leg)',
        );
        self::assertSame(
            $dialArmed,
            FederationPeerManager::requireTlsForDial(),
            'the leaf dial must read the same posture as the listener',
        );
        self::assertSame(
            $dialArmed ? 'refused' : 'advisory',
            FederationPeerManager::outboundDialPosture('ws', $published),
            'the leaf dial posture must move with the mandate, both ends together',
        );

        // The advisory line: exactly the disabled surface, named by key
        // AND env spelling, with the warn-only consequence stated.
        $line = BootPosture::mandateOptOut($config);
        self::assertIsString(
            $line,
            'a pinned-false mandate is a decision and must speak on every boot',
        );
        self::assertStringContainsString(BootPosture::MANDATE_OPT_OUT_TOKEN, $line);
        self::assertStringContainsString("$mandateKey DISABLED ($mandateEnv=0)", $line);
        self::assertStringContainsString('falls back to warn-only plaintext', $line);
        // Exactly ONE disabled entry on the line: announcing a mandate nobody
        // disabled is its own lie. Counted on the ' DISABLED (' shape rather
        // than per-key substrings — `client_relay_require_tls` literally
        // CONTAINS `relay_require_tls`, so key-name absence checks collide.
        self::assertSame(
            1,
            substr_count($line, ' DISABLED ('),
            'the opt-out line must name ONLY the opted-out surface',
        );

        // And the consolidated line now lists THIS surface as warn-only
        // plaintext with its TLS cure, per BootPosture's documented voice.
        $warning = BootPosture::warning($config, []);
        self::assertIsString($warning);
        self::assertStringContainsString('plaintext ws:// on', $warning);
        self::assertStringContainsString(
            $label . ' (' . $tlsEnv . '=1)',
            $warning,
            'the warning must name the surface and its exact TLS cure',
        );
    }

    /**
     * The spelling truth table at the sink: where the arm/disarm line
     * sits, per env, for all four mandates — so neither the fail-closed
     * default nor the escape hatch can drift without a red test.
     */
    #[DataProvider('mandateSpellings')]
    public function testMandateEnvSpellingTruthTable(
        string $mandateKey,
        string $mandateEnv,
        ?string $spelling,
        bool $expected
    ): void {
        if ($spelling !== null) {
            putenv($mandateEnv . '=' . $spelling);
        }

        $config = $this->serverConfig();
        $shown = var_export($spelling, true);

        self::assertIsBool($config[$mandateKey], "$mandateKey must resolve a strict bool for spelling $shown");
        self::assertSame($expected, $config[$mandateKey], "$mandateKey: config-layer truthiness for spelling $shown");
        $resolved = self::resolveMandate($mandateKey, $config);
        self::assertSame($expected, $resolved, "$mandateKey: boot's resolver must agree with the template");
        self::assertSame(
            $expected ? 'refused' : 'advisory',
            self::bindPosture($mandateKey, false, $resolved),
            "$mandateKey: effective bind posture for spelling $shown must be the sink-side meaning of the mandate",
        );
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
     * Route through the EXACT resolver boot() uses for this key. The
     * default arm is itself a pin: a fifth mandate key that skips this
     * table fails loudly instead of reading as a pass.
     *
     * @param array<string, mixed> $config
     */
    private static function resolveMandate(string $mandateKey, array $config): bool
    {
        return match ($mandateKey) {
            'relay_require_tls' => Application::relayRequireTlsFromConfig($config),
            'client_relay_require_tls' => Application::clientRelayRequireTlsFromConfig($config),
            'syncplay_require_tls' => Application::syncplayRequireTlsFromConfig($config),
            'federation_require_tls' => FederationPeerManager::federationMandateFromConfig($config),
            default => self::fail('mandate key not wired into the boot resolvers: ' . $mandateKey),
        };
    }

    /**
     * The bind decision start() acts on for this surface ('refused'
     * throws before the socket exists, 'advisory' binds ws:// warn-only,
     * 'secure' binds wss://).
     *
     * @return 'secure'|'advisory'|'refused'
     */
    private static function bindPosture(string $mandateKey, bool $useTls, bool $requireTls): string
    {
        return match ($mandateKey) {
            'relay_require_tls' => RelayWorker::tlsBootPosture($useTls, $requireTls),
            'client_relay_require_tls' => ClientRelayWorker::tlsBootPosture($useTls, $requireTls),
            'syncplay_require_tls' => SyncPlayRelayWorker::tlsBootPosture($useTls, $requireTls),
            'federation_require_tls' => FederationWorker::tlsBootPosture($useTls, $requireTls),
            default => self::fail('mandate key not wired into a listener posture decision: ' . $mandateKey),
        };
    }
}
