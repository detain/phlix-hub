<?php

/**
 * S-tunnel-32 smoke fixture — the PASS bucket "alpha".
 *
 * Installed into the sandbox as tests/BucketPassAlphaTest.php (filename and
 * class short name must match: PHPUnit's TestSuiteLoader derives the expected
 * class from the file's basename). Carries the longest nominal duration in the
 * fixture set, so LPT packing always places it alone in bucket #0.
 *
 * Two test cases, two assertions — the exact totals the smoke harness pins.
 *
 * This file is deliberately NOT named *Test.php and uses the .inc extension:
 * the repo's Unit scan, the runner's inventory walk, phpcs and PHPStan all key
 * off *.php / *Test.php, and none of them must ever see these classes in the
 * real suite. The harness copies it byte-for-byte into a scratch tree where it
 * only ever runs under a child phpunit process.
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class BucketPassAlphaTest extends TestCase
{
    public function testAlphaOne(): void
    {
        self::assertSame('alpha-1', 'alpha-1');
    }

    public function testAlphaTwo(): void
    {
        self::assertSame(2, 1 + 1);
    }
}
