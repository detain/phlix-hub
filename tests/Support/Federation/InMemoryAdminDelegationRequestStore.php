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
 * Row-holding double of {@see FederationAdminDelegationRequestRepository} — the
 * PENDING-ASK table, modelled as data rather than as an expectation.
 *
 * The consent gate's whole claim is about which table ends up with a row, so
 * the test needs both tables to be inspectable: the privilege side is
 * {@see InMemoryAdminDelegationStore}, this is the request side. Asserting
 * "a pending row exists here and none exists there" is the assertion that
 * survives a refactor of HOW the push is landed, where a
 * `expects(self::once())->method('recordRequest')` only pins today's call
 * graph.
 *
 * `claim()` reproduces the real one-shot semantics rather than faking them: it
 * removes the row and returns whether a row was there to remove, so a test can
 * drive two responders against the same ask and watch exactly one of them win.
 *
 * @package Phlix\Hub\Tests\Support\Federation
 */
final class InMemoryAdminDelegationRequestStore extends FederationAdminDelegationRequestRepository
{
    /**
     * Unanswered asks, keyed by request id. A decided or withdrawn ask is gone
     * from this map — that removal IS the decision, per migration 080.
     *
     * @var array<string, array{
     *     id: string,
     *     peer_id: string,
     *     user_id: string,
     *     action: string,
     *     requested_at: int
     * }>
     */
    public array $rows = [];

    /** @var list<array{0: string, 1: string, 2: string, 3: string}> recordRequest() calls, in order. */
    public array $recordCalls = [];

    /** @var list<string> claim() calls, in order. */
    public array $claimCalls = [];

    /** @var list<array{0: string, 1: string}> dropRequestsFor() calls, in order. */
    public array $dropCalls = [];

    /**
     * Deliberately does NOT call parent::__construct(): the real one takes the
     * DBAL connection and this double never opens one.
     *
     * @psalm-suppress MissingParentConstructorCall
     */
    public function __construct()
    {
    }

    #[\Override]
    public function recordRequest(string $id, string $peerId, string $userId, string $action): void
    {
        $this->recordCalls[] = [$id, $peerId, $userId, $action];

        // The real store's UNIQUE KEY (peer_id, user_id) means a re-push
        // refreshes the ask's payload instead of stacking a second row — and it
        // refreshes `action` ONLY, which is why the id and the timestamp of the
        // original ask survive.
        foreach ($this->rows as $row) {
            if ($row['peer_id'] === $peerId && $row['user_id'] === $userId) {
                $this->rows[$row['id']]['action'] = $action;

                return;
            }
        }

        $this->rows[$id] = [
            'id' => $id,
            'peer_id' => $peerId,
            'user_id' => $userId,
            'action' => $action,
            'requested_at' => time(),
        ];
    }

    #[\Override]
    public function getRequestById(string $id): ?array
    {
        return $this->rows[$id] ?? null;
    }

    #[\Override]
    public function listRequests(): array
    {
        $rows = array_values($this->rows);
        usort($rows, static fn (array $a, array $b): int => $a['requested_at'] <=> $b['requested_at']);

        return $rows;
    }

    #[\Override]
    public function claim(string $id): bool
    {
        $this->claimCalls[] = $id;

        if (!isset($this->rows[$id])) {
            return false;
        }

        unset($this->rows[$id]);

        return true;
    }

    #[\Override]
    public function dropRequestsFor(string $peerId, string $userId): int
    {
        $this->dropCalls[] = [$peerId, $userId];

        $removed = 0;
        foreach ($this->rows as $id => $row) {
            if ($row['peer_id'] === $peerId && $row['user_id'] === $userId) {
                unset($this->rows[$id]);
                $removed++;
            }
        }

        return $removed;
    }

    /** How many asks are still unanswered. */
    public function pendingCount(): int
    {
        return count($this->rows);
    }

    /**
     * The single pending ask's action, or null when there is none — the shape a
     * gate test asks after one push.
     */
    public function pendingActionFor(string $peerId, string $userId): ?string
    {
        foreach ($this->rows as $row) {
            if ($row['peer_id'] === $peerId && $row['user_id'] === $userId) {
                return $row['action'];
            }
        }

        return null;
    }
}
