<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Support\Permission;

use Phlix\Hub\Tests\Unit\Hub\Ed25519KeyManagerTest;
use Phlix\Hub\Tests\Unit\Relay\RelayWorkerTlsMaterialTest;
use Phlix\Hub\Tests\Unit\Relay\WsTlsBootTest;

use function count;
use function in_array;

/**
 * hub-tunnel-054 — the single source of truth for the test arms that can only
 * run in ONE process polarity.
 *
 * ## The fact this pins
 *
 * One PHPUnit process has exactly one euid. Six arms in this repo's Unit suite
 * therefore skip on the euid alone, never on a missing service:
 *
 *  - three need `posix_geteuid() === 0`, because their fixture hands a loose
 *    Ed25519 key file to a FOREIGN owner — `chown()` to uid 1 is a root-only
 *    operation, and no unprivileged process can stage it;
 *  - three need `posix_geteuid() !== 0`, because their fixture is a mode-0000
 *    file the process OWNS — root reads its own 0000 file, so the "exists and is
 *    not readable" branch is unreachable there.
 *
 * The `phpunit` CI job always runs as the unprivileged runner account, so the
 * root half has skipped on every run since it was written. That is the gap
 * hub-tunnel-054 records, and the `permission-arms` job in
 * `.github/workflows/ci.yml` closes it: one step per polarity, each gated by
 * `scripts/assert-permission-arms-ran.php`.
 *
 * ## Why the map lives here
 *
 * Four places have to agree about the same arm names, and the shape of this
 * defect is that they drift silently:
 *
 *  - the test methods themselves (the guard is in each method body);
 *  - this map (what the gate demands);
 *  - the `--filter` alternation of each CI step (what the run actually selects);
 *  - the venue argument each gate step passes (which half it demands).
 *
 * So the gate script and the CI wiring tests read THIS file rather than each
 * carrying a copy, exactly as S329's required live-session cases live in
 * `McpE2EProbeEnvironment::REQUIRED_CASES_BY_CLASS` for the same reason.
 * `PermissionArmsCiWiringTest` then reconciles the map against the real methods
 * by reflection (an arm renamed or deleted in the test file reds the build),
 * against the polarity token in each method body (a venue assigned to the wrong
 * half reds), and against the `--filter` strings in `ci.yml` (a step that stops
 * selecting an arm reds).
 *
 * @package Phlix\Hub\Tests\Support\Permission
 */
final class PermissionArms
{
    /** Venue whose steps must run as uid 0. */
    public const string VENUE_ROOT = 'root';

    /** Venue whose steps must run as any uid that is not 0. */
    public const string VENUE_UNPRIVILEGED = 'unprivileged';

    /**
     * The arms the gate demands, by venue and then by exact class + method name.
     *
     * ⚠ A method listed here that stops existing is a gate that silently demands
     * nothing, which is why {@see \Phlix\Hub\Tests\Unit\Support\PermissionArmsCiWiringTest}
     * reconciles this map against the real classes by reflection instead of
     * trusting it.
     *
     * @var array<string, array<class-string, list<string>>>
     */
    public const array ARMS_BY_VENUE = [
        self::VENUE_ROOT => [
            Ed25519KeyManagerTest::class => [
                'testStrictKeyFileModeRefusesAdoptionWhenRepairImpossible',
                'testStrictDefaultRefusesAdoptionWhenRepairImpossible',
                'testOptOutResumesWarnAndContinueWithLoudDatedLine',
            ],
        ],
        self::VENUE_UNPRIVILEGED => [
            Ed25519KeyManagerTest::class => [
                'testUnreadablePreviousKeySidecarWarnsRateLimited',
            ],
            RelayWorkerTlsMaterialTest::class => [
                'testStartWithUnreadableKeyDegradesToLoudBootWarningNotThrow',
            ],
            WsTlsBootTest::class => [
                'testUnreadableMaterialDegradesToLoudBootWarningNotThrow',
            ],
        ],
    ];

    /**
     * How each venue is produced, and what makes an arm of that venue skip.
     *
     * A skip in either half is always a polarity mistake in the workflow — never
     * a missing service — so the gate's failure message names the fix.
     *
     * @var array<string, string>
     */
    public const array VENUE_EXPECTATIONS = [
        self::VENUE_ROOT => 'this step must run under `sudo` (posix_geteuid() === 0): the fixture '
            . 'hands a loose key file to a foreign owner with chown(), which only root may do',
        self::VENUE_UNPRIVILEGED => 'this step must run as the unprivileged runner account '
            . '(posix_geteuid() !== 0): a mode-0000 file the process OWNS is readable to root, so '
            . 'the unreadable fixture cannot be staged without root',
    ];

    /**
     * The euid test each arm of a venue must perform in its own body, as written
     * in the source — the reconciliation target for the venue assignment.
     *
     * @var array<string, string>
     */
    public const array VENUE_POLARITY_TOKENS = [
        self::VENUE_ROOT => 'posix_geteuid() !== 0',
        self::VENUE_UNPRIVILEGED => 'posix_geteuid() === 0',
    ];

    /**
     * Every venue the gate understands, in declaration order.
     *
     * @return list<string>
     */
    public static function venues(): array
    {
        return array_keys(self::ARMS_BY_VENUE);
    }

    public static function isVenue(string $venue): bool
    {
        return in_array($venue, self::venues(), true);
    }

    /**
     * The demanded arms of one venue, keyed by class name.
     *
     * @return array<class-string, list<string>>
     */
    public static function armsFor(string $venue): array
    {
        return self::ARMS_BY_VENUE[$venue] ?? [];
    }

    /**
     * How many arms the venue demands — printed by the gate so a run that
     * demanded zero arms is never mistaken for a pass.
     */
    public static function armCount(string $venue): int
    {
        $total = 0;
        foreach (self::armsFor($venue) as $methods) {
            $total += count($methods);
        }

        return $total;
    }

    /**
     * The `--filter` value the venue's CI step must pass, verbatim.
     *
     * Built from the same map the gate reads, so the wiring test can demand that
     * the workflow selects exactly what the gate demands: an arm dropped from a
     * step's filter (or from this map) is a red build, not a smaller evidence set.
     *
     * PHPUnit matches the filter against `Class::method` with `preg_match`, and
     * the alternation is anchored by `$` so a longer sibling name (there are two
     * near-identical refuse-adoption arms in `Ed25519KeyManagerTest`) cannot be
     * selected by prefix.
     */
    public static function filterRegex(string $venue): string
    {
        $names = [];
        foreach (self::armsFor($venue) as $methods) {
            foreach ($methods as $method) {
                $names[] = $method;
            }
        }

        return '/::(' . implode('|', $names) . ')$/';
    }

    /**
     * The polarity token a body must carry to belong to this venue.
     */
    public static function polarityToken(string $venue): string
    {
        return self::VENUE_POLARITY_TOKENS[$venue] ?? '';
    }

    /**
     * The polarity token belonging to the OTHER venue — its presence in a body
     * is what a mis-assignment looks like.
     */
    public static function oppositePolarityToken(string $venue): string
    {
        foreach (self::VENUE_POLARITY_TOKENS as $candidate => $token) {
            if ($candidate !== $venue) {
                return $token;
            }
        }

        return '';
    }
}
