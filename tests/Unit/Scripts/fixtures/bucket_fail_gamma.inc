<?php

/**
 * S-tunnel-32 smoke fixture — the FAIL bucket "gamma".
 *
 * Shortest nominal duration, so LPT packs it onto beta's bucket when there are
 * two shards and nowhere when there are three (this fixture is only installed
 * in the failure scenario). Its red case is the exit-status relay under test:
 * the worker must exit non-zero, drive() must record it, mergeJunit() must land
 * the failure node, and the digest must name Class::method.
 *
 * Two test cases, two assertions (one passes, one fails — totals the harness
 * pins so a silently dropped case shows up as a count drift, not silence).
 *
 * See bucket_pass_alpha.inc for why this is an .inc file that never ends up in
 * the real suite.
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class BucketFailGammaTest extends TestCase
{
    public function testGammaOk(): void
    {
        self::assertSame('gamma-ok', 'gamma-ok');
    }

    public function testGammaFail(): void
    {
        self::assertTrue(false);
    }
}
