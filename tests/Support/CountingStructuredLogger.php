<?php

/**
 * Phlix hub component: Support.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Support;

use Phlix\Hub\Common\Logger\StructuredLogger;

/**
 * A {@see StructuredLogger} that counts `error()` calls and writes nothing.
 *
 * Some hub laws are "shout exactly once" laws — a per-worker wiring fault is
 * logged one time, however often the refusal it explains repeats. That is a
 * counting property, and the shipped logger offers no readable-back sink:
 * `php://memory` is owned by Monolog's handler instance, not by the test.
 * Counting at the seam keeps the assertion on the class under test rather than
 * on Monolog's plumbing, and inherits the real constructor so a future handler
 * change cannot make the double stop being a stand-in for the real thing.
 *
 * @package Phlix\Hub\Tests\Support
 */
final class CountingStructuredLogger extends StructuredLogger
{
    /** How many times {@see error()} has been called on this instance. */
    public int $errorCount = 0;

    public function __construct()
    {
        parent::__construct('counting-test', []);
    }

    #[\Override]
    public function error(string $message, array $context = []): void
    {
        $this->errorCount++;
    }
}
