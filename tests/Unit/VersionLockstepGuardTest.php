<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit;

use Phlix\Hub\Version;
use PHPUnit\Framework\TestCase;

/**
 * S-hub-identity-28 — the hub's release version lives in three places; they
 * must stay one value.
 *
 * ## Why this guard exists
 *
 * The AGENTS.md Versioning section demands lockstep between the package version
 * marker, the release CHANGELOG heading, and the git tag, and phlix-hub-identity-037
 * measured the honest state: the ONLY cross-check was
 * {@see \Phlix\Hub\Tests\VersionTest::testVersionMatchesChangelogHeading()}, a
 * containment probe (`## [0.5.0]` appears somewhere in a 11.4k-line file).
 * Containment is not newest: a heading for a NEWER release added at the top
 * while VERSION stayed behind — or VERSION advanced while no heading was cut —
 * both pass containment while the package advertises a stale or phantom version.
 * The root `VERSION` file (the CoreUpdateCheck marker written at 88d2610f, read
 * by the update-check path as the hub's self-reported version) lived OUTSIDE the
 * containment check entirely.
 *
 * ## What this guard pins
 *
 * 1. `src/Version.php` line 28 — the literal `public const VERSION = '<semver>';`
 *    declaration parsed straight from the source line (the plan's :28 anchor),
 *    equal to the loaded {@see Version::VERSION} constant.
 * 2. The NEWEST released CHANGELOG heading — the first `## [x.y.z]` heading in
 *    file order, with a version_compare law that it is the maximum (a heading
 *    inserted out of order must not be able to hide behind position).
 *    `[Unreleased]` is excluded by construction (digits-only grammar).
 * 3. The root `VERSION` file, trimmed — the marker the update-check path serves.
 *
 * All three must equal {@see Version::VERSION}. Historical deviations recorded
 * in the CHANGELOG's own 2026-11-10 hygiene errata (mixed dash styles, a stray
 * second `[Unreleased]`) are tolerated: the parser only reads the bracketed
 * semver, never the date decoration.
 *
 * The git-side schism (sole tag v1.0.0 at c3450faa-era carries VERSION='0.1.0';
 * releases 0.2.0/0.4.0/0.5.0 were never tagged) is NOT mutated here — tag moves
 * are an owner action. The AGENTS.md Versioning section carries the
 * tag-cut-at-next-release ritual line instead; the series naming stays an owner call.
 *
 * | mutation                                | this test                    |
 * | --------------------------------------- | ---------------------------- |
 * | VERSION file bumped, heading left       | RED (file vs constant)       |
 * | VERSION constant bumped, heading left   | RED (heading vs constant)    |
 * | newer released heading, pair left       | RED (newest vs constant)     |
 * | released heading inserted out of order  | RED (newest-first law)       |
 * | `public const VERSION` moved off :28    | RED (source-line pin)        |
 *
 * @package Phlix\Hub\Tests\Unit
 */
final class VersionLockstepGuardTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    /**
     * One released heading per line, `## [x.y.z]` — the bracketed semver only.
     * Deliberately blind to the date decoration (hyphen vs em dash, legacy
     * deviations) so the guard cannot rot on formatting prose.
     */
    private const RELEASE_HEADING = '/^## \[(\d+\.\d+\.\d+)\]/';

    public function testTheVersionConstantIsDeclaredOnLineTwentyEight(): void
    {
        $source = file_get_contents(self::ROOT . '/src/Version.php');
        self::assertNotFalse($source, 'src/Version.php must exist for the guard to read it');

        $lines = explode("\n", $source);
        $line = $lines[27] ?? '';

        $matched = preg_match('/^ {4}public const VERSION = \'(\d+\.\d+\.\d+)\';$/', $line, $matches);
        self::assertSame(
            1,
            $matched,
            'src/Version.php line 28 must carry the literal VERSION declaration the plan anchors '
            . 'the guard to — if the file reshaped, re-anchor this line number deliberately'
        );
        self::assertSame(
            Version::VERSION,
            $matches[1] ?? '',
            'the source-line literal and the loaded constant must be the same value'
        );
    }

    public function testTheNewestReleasedChangelogHeadingMatchesTheVersionConstant(): void
    {
        $changelog = file_get_contents(self::ROOT . '/CHANGELOG.md');
        self::assertNotFalse($changelog, 'CHANGELOG.md must exist for the guard to read it');

        $released = self::releasedHeadingVersions($changelog);

        // Anti-vacuity: an empty parse would certify nothing — the guard is blind.
        self::assertNotEmpty(
            $released,
            'the CHANGELOG must carry at least one released "## [x.y.z]" heading — if the parser '
            . 'finds none, either the heading grammar moved or the file was replaced'
        );

        // Newest-first law: position 0 is only "the newest released heading" while
        // it is also the version_compare maximum. Pins the current disk truth:
        // 0.5.0 > 0.4.0 > 0.2.0 > 0.1.0.
        self::assertSame(
            self::highestVersion($released),
            $released[0],
            'released CHANGELOG headings must be newest-first — the guard reads heading 0 as the '
            . 'current release, and an out-of-order insert must not hide from it'
        );

        self::assertSame(
            Version::VERSION,
            $released[0],
            'Phlix\Hub\Version::VERSION must equal the newest released CHANGELOG heading '
            . "(found [{$released[0]}], constant is " . Version::VERSION . '). Bump both in '
            . 'lockstep per the AGENTS.md Versioning ritual — never one without the other.'
        );
    }

    public function testTheRootVersionFileMatchesTheVersionConstant(): void
    {
        $marker = self::ROOT . '/VERSION';
        self::assertFileExists(
            $marker,
            'the root VERSION marker (the CoreUpdateCheck self-reported version) must exist'
        );

        $raw = file_get_contents($marker);
        self::assertNotFalse($raw, 'the VERSION marker must be readable');

        $trimmed = trim($raw);
        self::assertSame(
            1,
            preg_match('/^\d+\.\d+\.\d+$/', $trimmed),
            'the VERSION marker must contain exactly one bare semver, got: ' . $trimmed
        );
        self::assertSame(
            Version::VERSION,
            $trimmed,
            'the root VERSION marker must equal Phlix\Hub\Version::VERSION — the update-check '
            . 'path serves this file to clients, so a skew lies to them'
        );
    }

    public function testTheHeadingClassifierBitesAndIgnoresUnreleased(): void
    {
        // S345 rule 3: a "nothing matched" pass must be distinguishable from a
        // classifier that cannot see. These run on synthetic text only — the
        // on-disk pair above is asserted equal at tip, so the conviction here
        // proves the comparison arms have teeth without mutating the tree.
        $synthetic = "# Changelog\n\n## [Unreleased]\n\n### Fix [X] — some entry\n\n"
            . "## [9.9.9] — 2026-12-01\n\n## [0.5.0] - 2026-07-20\n\n## [0.4.0] - 2026-07-20\n";

        $versions = self::releasedHeadingVersions($synthetic);
        self::assertSame(
            ['9.9.9', '0.5.0', '0.4.0'],
            $versions,
            'the classifier must keep file order, match BOTH date-dash styles, and ignore '
            . '[Unreleased] and every non-heading line'
        );
        self::assertNotSame(
            Version::VERSION,
            $versions[0],
            'the planted 9.9.9 newest heading must NOT equal the tip constant — this is the '
            . 'exact skew class the containment-only era let through'
        );

        // Out-of-order control: the newest-first law must convict even when a
        // version is present but buried below a stale heading.
        $disordered = ['0.4.0', '9.9.9', '0.1.0'];
        self::assertNotSame(
            self::highestVersion($disordered),
            $disordered[0],
            'the newest-first classifier must convict an out-of-order heading insert'
        );

        // Blind-parse control: empty text yields no headings, which the
        // anti-vacuity arm on the real file turns into a loud red, never a
        // silent pass.
        self::assertSame([], self::releasedHeadingVersions('no headings at all'));
    }

    /**
     * Every `## [x.y.z]` released heading, in file order (newest-first by the
     * Keep-a-Changelog convention this guard enforces).
     *
     * @return list<string>
     */
    private static function releasedHeadingVersions(string $changelog): array
    {
        $versions = [];

        foreach (explode("\n", $changelog) as $line) {
            if (preg_match(self::RELEASE_HEADING, $line, $matches) === 1) {
                $versions[] = $matches[1];
            }
        }

        return $versions;
    }

    /**
     * @param list<string> $versions non-empty list of `x.y.z` strings
     */
    private static function highestVersion(array $versions): string
    {
        $highest = $versions[0];

        foreach ($versions as $version) {
            if (version_compare($version, $highest, '>')) {
                $highest = $version;
            }
        }

        return $highest;
    }
}
