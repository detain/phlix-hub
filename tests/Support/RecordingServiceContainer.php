<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Support;

use Psr\Container\ContainerInterface;
use RuntimeException;
use stdClass;

/**
 * PSR-11 stand-in that records every service id it was asked for and serves
 * preset instances, declared failing ids, or a wrong-type default.
 *
 * Used by boot-isolation suites (e.g. ApplicationWorkerStartIsolationTest)
 * that must prove WHICH legs a guarded bootstrap attempted even when earlier
 * legs throw — the request log is the witness.
 *
 * @package Phlix\Hub\Tests\Support
 */
final class RecordingServiceContainer implements ContainerInterface
{
    /** @var list<string> */
    private array $requested = [];

    /**
     * @param array<string, object> $services  ids to serve verbatim
     * @param list<string>          $throwIds  ids whose get() raises
     */
    public function __construct(
        private array $services = [],
        private array $throwIds = [],
    ) {
    }

    #[\Override]
    public function get(string $id): mixed
    {
        $this->requested[] = $id;

        if (in_array($id, $this->throwIds, true)) {
            throw new RuntimeException('RecordingServiceContainer refuses: ' . $id);
        }

        return $this->services[$id] ?? new stdClass();
    }

    #[\Override]
    public function has(string $id): bool
    {
        return true;
    }

    /**
     * Service ids asked for, in order, duplicates preserved.
     *
     * @return list<string>
     */
    public function requestedIds(): array
    {
        return $this->requested;
    }
}
