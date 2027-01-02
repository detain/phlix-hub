<?php

/**
 * hub-tunnel-054 — fail the build when a permission-polarity test arm did not
 * EXECUTE in the venue that is able to run it.
 *
 * ## The defect this closes, measured on 2027-01-02
 *
 * Six arms across three files skip by PROCESS POLARITY, not by venue luck. Three
 * need a root euid — staging a loose Ed25519 key file owned by a FOREIGN uid is a
 * root-only `chown()`, so `Ed25519KeyManagerTest` refuses to run them otherwise.
 * Three need a NON-root euid — only an unprivileged process is denied a mode-0000
 * file it owns, which is the fixture the TLS-material and previous-key sidecar
 * arms stage. One PHPUnit process has exactly one euid, so the `phpunit` job
 * (always the unprivileged runner account) can never execute the root half: those
 * arms have skipped on every CI run since they were written, and two of them were
 * never recorded in `ALLOWED_SKIPS` in `scripts/assert-integration-tests-ran.php`
 * — which made the S173 zero-skip gate red the whole build and blame the MySQL
 * service for a uid problem.
 *
 * The arms themselves are the SSOT of what belongs to which venue:
 * {@see \Phlix\Hub\Tests\Support\Permission\PermissionArms}. This script reads
 * that map and demands the venue's arms by exact class + name, so it cannot drift
 * from what the tests actually do; `PermissionArmsCiWiringTest` reconciles the map
 * against the real methods, against each method's own polarity guard, and against
 * the `--filter` of the steps that run them.
 *
 * ## What this script asserts, and why each half exists
 *
 * The shape is `scripts/assert-mcp-e2e-ran.php` (S329) deliberately — a named-arm
 * gate exists to refuse the failure modes that a bare "0 skipped" count does not:
 *
 *  1. **The venue argument is one of the known venues.** A typo'd venue would
 *     otherwise select an empty required set and pass.
 *  2. **The report exists, is non-empty and parses.** A gate that cannot measure
 *     must not report success — no `|| exit 0`, no silent degradation.
 *  3. **The run contains test cases at all**, and the number is PRINTED. A
 *     `--filter` that matches nothing makes PHPUnit exit 0 having executed
 *     nothing: this gate refuses that vacuity rather than reporting it as a pass.
 *  4. **Every named arm is PRESENT by exact class + name.** Substring matching is
 *     used nowhere here, so a sibling name cannot absorb a renamed one.
 *  5. **No named arm was SKIPPED**, with the case name quoted and the polarity the
 *     step was supposed to provide named beside it.
 *  6. **Every named arm recorded at least one assertion.** A case that executes and
 *     asserts nothing proves exactly as much as one that skipped.
 *
 * A named arm that FAILED is deliberately NOT an error here: the PHPUnit step
 * already reds for that, and this gate answering "yes, it ran, and it failed" on
 * the same run is the useful reading. That is why the workflow gives these steps
 * `if: always()`.
 *
 * Usage: php scripts/assert-permission-arms-ran.php <venue> [path/to/junit.xml]
 *
 * @package Phlix\Hub
 */

declare(strict_types=1);

use Phlix\Hub\Tests\Support\Permission\PermissionArms;

$autoload = __DIR__ . '/../vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "::error::hub-tunnel-054 permission-arm gate: vendor/autoload.php is missing; "
        . "run composer install.\n");
    exit(1);
}
require_once $autoload;

$venue = $argv[1] ?? '';
$reportPath = $argv[2] ?? (dirname(__DIR__) . '/junit-permission.xml');

/** Every failure path ends here; there is no fallback that returns success. */
$fail = static function (string $message): never {
    fwrite(STDERR, '::error::hub-tunnel-054 permission-arm gate: ' . $message . "\n");
    exit(1);
};

if (!PermissionArms::isVenue($venue)) {
    $fail(sprintf(
        'unknown venue "%s". Expected one of [%s]. The venue selects WHICH arms the run is required '
        . 'to contain, so an unrecognised one must fail rather than demand nothing.',
        $venue,
        implode(', ', PermissionArms::venues()),
    ));
}

$requiredCount = PermissionArms::armCount($venue);
if ($requiredCount === 0) {
    $fail(sprintf(
        'venue "%s" demands zero arms, so this gate could not fail. Arms are removed from '
        . 'PermissionArms::ARMS_BY_VENUE only by deleting the permission law they pin.',
        $venue,
    ));
}

if (!is_file($reportPath)) {
    $fail(sprintf(
        'the JUnit report %s was not produced. The PHPUnit step for venue "%s" must pass '
        . '`--log-junit <file>`; without the report this gate cannot tell a run that executed the '
        . 'permission arms from one that skipped all of them. Do NOT make this exit 0 when the file '
        . 'is missing.',
        $reportPath,
        $venue,
    ));
}

if (filesize($reportPath) === 0) {
    $fail(sprintf('%s exists but is empty (0 bytes).', $reportPath));
}

if (!class_exists('DOMDocument') || !class_exists('DOMXPath')) {
    $fail(
        'PHP is missing ext-dom (DOMDocument/DOMXPath), so the JUnit report cannot be parsed. Add '
        . '`dom` to the setup-php extensions list — do not add a branch that skips this gate when its '
        . 'parser is absent.',
    );
}

$document = new DOMDocument();
$previous = libxml_use_internal_errors(true);
$loaded = $document->load($reportPath);
$xmlErrors = libxml_get_errors();
libxml_clear_errors();
libxml_use_internal_errors($previous);

if ($loaded === false) {
    $messages = array_map(static fn (LibXMLError $e): string => trim($e->message), $xmlErrors);
    $fail(sprintf(
        '%s is not parseable XML (%s).',
        $reportPath,
        $messages === [] ? 'no libxml detail' : implode('; ', $messages),
    ));
}

$xpath = new DOMXPath($document);

$allCases = $xpath->query('//testcase');
$totalCases = $allCases === false ? 0 : $allCases->length;
if ($totalCases === 0) {
    $fail(sprintf(
        '%s contains no <testcase> elements. An empty run is not a pass: a `--filter` that matches '
        . 'nothing makes PHPUnit exit 0 having executed nothing.',
        $reportPath,
    ));
}

/**
 * The whole-run skip census, by name — always PRINTED, required arms or not.
 *
 * @var list<string> $skipped
 */
$skipped = [];
$skippedNodes = $xpath->query('//testcase[skipped]');
if ($skippedNodes !== false) {
    foreach ($skippedNodes as $node) {
        if (!$node instanceof DOMElement) {
            continue;
        }
        $class = $node->getAttribute('class');
        $name = $node->getAttribute('name');
        $skipped[] = ($class === '' ? '?' : $class) . '::' . ($name === '' ? '?' : $name);
    }
}

/**
 * Exact-match lookup: `@class` and `@name` are compared for equality, never with
 * `contains()`, so a data-provider variant or a sibling test whose name merely
 * starts the same way cannot stand in for the arm being demanded.
 *
 * @return array{assertions: int, time: float, status: string}|null
 */
$findCase = static function (DOMXPath $xpath, string $class, string $method): ?array {
    $nodes = $xpath->query(sprintf(
        '//testcase[@class = "%s" and @name = "%s"]',
        $class,
        $method,
    ));
    if ($nodes === false || $nodes->length === 0) {
        return null;
    }
    $node = $nodes->item(0);
    if (!$node instanceof DOMElement) {
        return null;
    }

    $status = 'executed';
    foreach (['skipped', 'error', 'failure'] as $child) {
        if ($node->getElementsByTagName($child)->length > 0) {
            $status = $child;
            break;
        }
    }

    return [
        'assertions' => (int) $node->getAttribute('assertions'),
        'time' => (float) $node->getAttribute('time'),
        'status' => $status,
    ];
};

/** @var list<string> $missing */
$missing = [];
/** @var list<string> $wereSkipped */
$wereSkipped = [];
/** @var list<string> $assertedNothing */
$assertedNothing = [];
/** @var list<string> $lines */
$lines = [];
$wallClock = 0.0;
$demanded = 0;

foreach (PermissionArms::armsFor($venue) as $class => $required) {
    $lines[] = (string) $class;
    foreach ($required as $method) {
        $demanded++;
        $case = $findCase($xpath, (string) $class, $method);
        if ($case === null) {
            $missing[] = $class . '::' . $method;
            continue;
        }

        $wallClock += $case['time'];
        $lines[] = sprintf(
            '  %-72s %-8s assertions=%d  %.1fs',
            $method,
            $case['status'],
            $case['assertions'],
            $case['time'],
        );

        if ($case['status'] === 'skipped') {
            $wereSkipped[] = $class . '::' . $method;
            continue;
        }

        if ($case['assertions'] < 1) {
            $assertedNothing[] = $class . '::' . $method;
        }
    }
}

if ($demanded !== $requiredCount) {
    $fail(sprintf(
        'internal accounting error: %d arms were demanded but the venue declares %d. The map '
        . 'changed shape under the loop — read PermissionArms::ARMS_BY_VENUE.',
        $demanded,
        $requiredCount,
    ));
}

if ($missing !== []) {
    $fail(sprintf(
        "%d of the %d `%s` arms are ABSENT from %s:\n  %s\nThey were not skipped — they are missing, "
        . "so either the step's --filter no longer names them, or the arm was renamed or deleted. "
        . 'Renaming means renaming it in PermissionArms::ARMS_BY_VENUE and in the ci.yml --filter '
        . 'too; deleting one removes the only evidence that the refuse-adoption / '
        . 'unreadable-material law is enforced anywhere.',
        count($missing),
        $requiredCount,
        $venue,
        basename($reportPath),
        implode("\n  ", $missing),
    ));
}

if ($wereSkipped !== []) {
    $fail(sprintf(
        "%d of the %d `%s` arms were SKIPPED in %s:\n  %s\nA skipped test reads as a pass — PHPUnit "
        . 'exits 0 with "OK, but some tests were skipped!" — so this build proves less than it '
        . 'appears to. These arms skip on ONE condition only, the process polarity: %s. Fix the '
        . 'step, do NOT relax this gate.',
        count($wereSkipped),
        $requiredCount,
        $venue,
        basename($reportPath),
        implode("\n  ", $wereSkipped),
        PermissionArms::VENUE_EXPECTATIONS[$venue],
    ));
}

if ($assertedNothing !== []) {
    $fail(sprintf(
        "%d of the %d `%s` arms executed but recorded ZERO assertions:\n  %s\nA case that asserts "
        . 'nothing proves exactly as much as one that skipped. (If the run is red for another '
        . 'reason, read the PHPUnit output first: a case that errors before its first assertion '
        . 'also lands here.)',
        count($assertedNothing),
        $requiredCount,
        $venue,
        basename($reportPath),
        implode("\n  ", $assertedNothing),
    ));
}

printf(
    "hub-tunnel-054 permission-arm gate OK: %d/%d `%s` arms EXECUTED in %s (%d test cases in the "
    . "run, %d skipped, %.1fs wall clock across the arms).\n",
    $requiredCount,
    $requiredCount,
    $venue,
    basename($reportPath),
    $totalCases,
    count($skipped),
    $wallClock,
);
printf("%s\n", implode("\n", $lines));

if ($skipped === []) {
    fwrite(STDOUT, "No test in this run was skipped.\n");
} else {
    printf(
        "Skips in this run (%d), for the record — none of them a required %s arm:\n",
        count($skipped),
        $venue,
    );
    foreach ($skipped as $case) {
        printf("  %s\n", $case);
    }
}

exit(0);
