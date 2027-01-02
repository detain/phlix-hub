<?php

/**
 * Phlix hub test: Support\Federation.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Support\Federation;

use Phlix\Hub\Federation\FederationAdminDelegationRequestRepository;

/**
 * Request store that LOSES every claim race — the read succeeds, the consume
 * does not.
 *
 * S-tunnel-011's one-shot law has two loser doors and they are not the same
 * code: a responder that arrives after the row is gone hits the "no such
 * request" guard, while a responder that read the row and was then beaten to it
 * by another admin hits the claim's false return. The second one is what
 * concurrency actually produces, and a single-threaded test cannot reach it
 * through the public surface — so this decorator injects it. It exists to make
 * the claim arm non-vacuous: an implementation that audited its consent line
 * BEFORE deciding whether it won the row is caught here and nowhere else.
 *
 * Everything but {@see self::claim()} delegates to the wrapped store, so the
 * only lie this tells the door is the one it is for.
 *
 * @package Phlix\Hub\Tests\Support\Federation
 */
final class LostRaceRequestStore extends FederationAdminDelegationRequestRepository
{
    /** @var list<string> ids this store refused to hand over. */
    public array $refusedClaims = [];

    public function __construct(
        private readonly FederationAdminDelegationRequestRepository $inner,
    ) {
    }

    #[\Override]
    public function getRequestById(string $id): ?array
    {
        return $this->inner->getRequestById($id);
    }

    #[\Override]
    public function listRequests(): array
    {
        return $this->inner->listRequests();
    }

    #[\Override]
    public function claim(string $id): bool
    {
        $this->refusedClaims[] = $id;

        return false;
    }

    #[\Override]
    public function recordRequest(string $id, string $peerId, string $userId, string $action): void
    {
        $this->inner->recordRequest($id, $peerId, $userId, $action);
    }

    #[\Override]
    public function dropRequestsFor(string $peerId, string $userId): int
    {
        return $this->inner->dropRequestsFor($peerId, $userId);
    }
}
