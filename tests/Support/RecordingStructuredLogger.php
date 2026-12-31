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
 * A {@see StructuredLogger} that RECORDS every (level, message, context)
 * triple and writes nothing.
 *
 * ## Why this exists
 *
 * The estate's artefact law (S345 rule 2) is that a log line is something you
 * read back, not something you hope the code produced. Two capture seams
 * already serve that law: {@see TempLoggerCapture} points the real factory at
 * a scratch stream (bytes on the wire), and this class captures the CALL
 * ARGUMENTS at the logger seam — which is what a shape assertion needs,
 * because a context array is inspected leg by leg (`no value is a 64-hex
 * token`, `the raw secret appears nowhere`), a job a stream file does badly.
 *
 * Same posture as {@see CountingStructuredLogger}: inherit the real
 * constructor with an empty handler config so the double cannot drift into
 * standing in for something the shipped logger no longer is, and emit nothing
 * — the capture IS the assertion input.
 *
 * @package Phlix\Hub\Tests\Support
 */
final class RecordingStructuredLogger extends StructuredLogger
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    private array $records = [];

    public function __construct()
    {
        parent::__construct('recording-test', []);
    }

    /**
     * Every recorded line, in call order.
     *
     * @return list<array{level: string, message: string, context: array<string, mixed>}>
     */
    public function all(): array
    {
        return $this->records;
    }

    /**
     * Recorded lines of one level, in call order.
     *
     * @return list<array{level: string, message: string, context: array<string, mixed>}>
     */
    public function recordsFor(string $level): array
    {
        return array_values(array_filter(
            $this->records,
            static fn (array $record): bool => $record['level'] === $level,
        ));
    }

    #[\Override]
    public function debug(string $message, array $context = []): void
    {
        $this->records[] = ['level' => 'debug', 'message' => $message, 'context' => $context];
    }

    #[\Override]
    public function info(string $message, array $context = []): void
    {
        $this->records[] = ['level' => 'info', 'message' => $message, 'context' => $context];
    }

    #[\Override]
    public function notice(string $message, array $context = []): void
    {
        $this->records[] = ['level' => 'notice', 'message' => $message, 'context' => $context];
    }

    #[\Override]
    public function warning(string $message, array $context = []): void
    {
        $this->records[] = ['level' => 'warning', 'message' => $message, 'context' => $context];
    }

    #[\Override]
    public function error(string $message, array $context = []): void
    {
        $this->records[] = ['level' => 'error', 'message' => $message, 'context' => $context];
    }
}
