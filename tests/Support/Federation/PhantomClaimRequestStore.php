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
 * Request store that reads NOTHING but hands out a claim anyway — the mirror of
 * {@see LostRaceRequestStore}.
 *
 * The consent door consults the store twice for one decision, and the two
 * answers carry different authority: the READ decides whether there is anything
 * to decide (it is also what supplies the audit scope), and the CLAIM decides
 * who gets to decide it. A store that disagrees about both is not a store any
 * real schema produces — `DELETE ... WHERE id = :id` cannot affect a row that
 * `SELECT ... WHERE id = :id` did not find — which is precisely why this
 * decorator is the only way to prove the read guard is a precondition and not a
 * redundant fast path. Without a leg that drives it, the guard is dead code
 * wearing the costume of a safety check: delete it and every other test stays
 * green.
 *
 * @package Phlix\Hub\Tests\Support\Federation
 */
final class PhantomClaimRequestStore extends FederationAdminDelegationRequestRepository
{
    /** @psalm-suppress MissingParentConstructorCall Intentional: wraps nothing, stores nothing. */
    public function __construct()
    {
    }

    #[\Override]
    public function getRequestById(string $id): ?array
    {
        return null;
    }

    #[\Override]
    public function listRequests(): array
    {
        return [];
    }

    #[\Override]
    public function claim(string $id): bool
    {
        return true;
    }

    #[\Override]
    public function recordRequest(string $id, string $peerId, string $userId, string $action): void
    {
    }

    #[\Override]
    public function dropRequestsFor(string $peerId, string $userId): int
    {
        return 0;
    }
}
