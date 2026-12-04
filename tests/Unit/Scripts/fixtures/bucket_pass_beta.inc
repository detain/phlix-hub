<?php

/**
 * S-tunnel-32 smoke fixture — the PASS bucket "beta".
 *
 * Middle nominal duration. With three shards it stands alone in bucket #1;
 * with two shards LPT moves the gamma fixture onto this bucket, which is what
 * makes the failure-relay scenario name a specific bucket (#1) deterministically.
 *
 * One test case, one assertion.
 *
 * See bucket_pass_alpha.inc for why this is an .inc file that never ends up in
 * the real suite.
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class BucketPassBetaTest extends TestCase
{
    public function testBetaOne(): void
    {
        self::assertSame('beta-1', 'beta-1');
    }
}
