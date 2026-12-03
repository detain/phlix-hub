<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Common\Container\Providers;

use PHPUnit\Framework\TestCase;

/**
 * S-hub-edge-37 wiring pins: the arr add-target preferences (root folder +
 * quality profile) must have a live path from the hub-local boot knobs
 * (HUB_SONARR_ROOT_FOLDER / HUB_SONARR_PROFILE_ID / HUB_RADARR_ROOT_FOLDER /
 * HUB_RADARR_PROFILE_ID) through config/server.php into the effective-config
 * resolver closure HubServicesProvider hands RequestManager.
 *
 * The behavior half of the law (verbatim wins, fallbacks log) lives in
 * {@see \Phlix\Hub\Tests\Unit\Requests\RequestManagerArrPreferencesTest};
 * this file pins the plumbing so a dropped thread reddens here, not only
 * there. The admin-settings leg is deliberately NOT taken (phlix-shared
 * schema duty pending), so config-threading is the whole wire.
 *
 * @package Phlix\Hub\Tests\Unit\Common\Container\Providers
 */
final class HubServicesProviderArrPreferencesWiringTest extends TestCase
{
    /**
     * config/server.php must map the four env knobs to the documented shapes:
     * root_folder string|null (unset/'' => null), quality_profile_id
     * int|null (unset/non-numeric => null; junk profile ids must NOT arrive
     * as 0 — that was the silent-cast hazard the cure names).
     */
    public function testConfigServerThreadsTheFourArrTargetKnobs(): void
    {
        $root = dirname(__DIR__, 5);

        $envs = [
            'HUB_SONARR_ROOT_FOLDER',
            'HUB_SONARR_PROFILE_ID',
            'HUB_RADARR_ROOT_FOLDER',
            'HUB_RADARR_PROFILE_ID',
        ];
        $previous = [];
        foreach ($envs as $name) {
            $previous[$name] = getenv($name);
            putenv($name);
        }

        try {
            /** @var array<string, mixed> $config */
            $config = require $root . '/config/server.php';
            /** @var array<string, array<string, mixed>> $arr */
            $arr = $config['arr'];
            self::assertNull($arr['sonarr']['root_folder'], 'unset knob = NOT configured (null), never a guess');
            self::assertNull($arr['sonarr']['quality_profile_id']);
            self::assertNull($arr['radarr']['root_folder']);
            self::assertNull($arr['radarr']['quality_profile_id']);

            putenv('HUB_SONARR_ROOT_FOLDER=/srv/series');
            putenv('HUB_SONARR_PROFILE_ID=11');
            putenv('HUB_RADARR_ROOT_FOLDER=/srv/movies');
            putenv('HUB_RADARR_PROFILE_ID=junk');
            /** @var array<string, mixed> $config */
            $config = require $root . '/config/server.php';
            /** @var array<string, array<string, mixed>> $arr */
            $arr = $config['arr'];
            self::assertSame('/srv/series', $arr['sonarr']['root_folder']);
            self::assertSame(11, $arr['sonarr']['quality_profile_id']);
            self::assertSame('/srv/movies', $arr['radarr']['root_folder']);
            self::assertNull($arr['radarr']['quality_profile_id'], 'non-numeric junk = NOT configured');

            putenv('HUB_RADARR_ROOT_FOLDER=');
            /** @var array<string, mixed> $config */
            $config = require $root . '/config/server.php';
            /** @var array<string, array<string, mixed>> $arr */
            $arr = $config['arr'];
            self::assertNull($arr['radarr']['root_folder'], "blanked env = NOT configured, not ''");
        } finally {
            foreach ($envs as $name) {
                if ($previous[$name] === false) {
                    putenv($name);
                } else {
                    putenv($name . '=' . $previous[$name]);
                }
            }
        }
    }

    /**
     * The resolver closure must forward BOTH preference keys for BOTH
     * sections through its nullable normalizers — a section whose thread was
     * dropped silently loses its configured targets at every approval.
     */
    public function testProviderResolverClosureForwardsBothPreferenceKeysPerSection(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 5) . '/src/Common/Container/Providers/HubServicesProvider.php',
        );

        $folderSonarr = <<<'PHP'
'root_folder' => self::nullableStringPreference($sonarrBoot['root_folder'] ?? null)
PHP;
        $folderRadarr = <<<'PHP'
'root_folder' => self::nullableStringPreference($radarrBoot['root_folder'] ?? null)
PHP;
        $profileSonarrThread = <<<'PHP'
$sonarrProfileId = self::nullableIntPreference($sonarrBoot['quality_profile_id'] ?? null);
PHP;
        $profileRadarrThread = <<<'PHP'
$radarrProfileId = self::nullableIntPreference($radarrBoot['quality_profile_id'] ?? null);
PHP;

        self::assertSame(
            2,
            substr_count($source, $folderSonarr) + substr_count($source, $folderRadarr),
            'exactly one root_folder thread per section',
        );
        self::assertSame(
            1,
            substr_count($source, $profileSonarrThread),
            'the sonarr profile thread computes the normalizer once',
        );
        self::assertSame(
            1,
            substr_count($source, $profileRadarrThread),
            'the radarr profile thread computes the normalizer once',
        );
        self::assertSame(
            1,
            substr_count($source, "'quality_profile_id' => \$sonarrProfileId,"),
        );
        self::assertSame(
            1,
            substr_count($source, "'quality_profile_id' => \$radarrProfileId,"),
        );

        // The normalizers themselves: '' folder is NOT configured, positive
        // int profile only — the same law RequestManager re-checks at its own
        // trust boundary (defense in depth, not drift).
        self::assertStringContainsString(
            'return is_string($value) && $value !== \'\' ? $value : null;',
            $source,
        );
        self::assertStringContainsString(
            'return is_numeric($value) && (int) $value > 0 ? (int) $value : null;',
            $source,
        );
    }
}
