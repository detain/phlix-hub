<?php

/**
 * Phlix hub test: Support\Federation.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Support\Federation;

use Phlix\Hub\Federation\FederationAdminDelegationRepository;

/**
 * Row-holding double of {@see FederationAdminDelegationRepository} — the
 * PRIVILEGE table, modelled as data rather than as an expectation.
 *
 * S-tunnel-011 exists to stop a wire push from writing an admin claim, and the
 * honest way to prove that is to hold the claims and read them back: a test
 * can assert `isUserAdminOnPeer() === false` at the moment of the refusal,
 * which is the state an authorization decision would consume. A bare
 * `expects(self::never())->method('grant')` proves only that one named method
 * was not called — it stays green if the code grows a second write path that
 * lands the same privilege, and it says nothing about what a reader sees. This
 * double makes the end state the assertion and keeps the call log alongside it
 * so a failure can say which half broke.
 *
 * Semantics mirror the real repository exactly: `grant()` is an upsert keyed by
 * (peer_id, user_id) that un-revokes an existing row (028's
 * `uq_delegation_peer_user` + the `ON DUPLICATE KEY UPDATE ... revoked_at =
 * NULL` clause), `revoke()` soft-deletes by id, and every read filters
 * `revoked_at IS NULL`.
 *
 * Deliberately NOT a PHPUnit mock: the class it doubles is non-final with no
 * final methods, so subclassing keeps the real signatures — a drift in the
 * parent's shape is a compile error here, not a silently unused double.
 *
 * @package Phlix\Hub\Tests\Support\Federation
 */
final class InMemoryAdminDelegationStore extends FederationAdminDelegationRepository
{
    /**
     * Every row ever written, keyed by delegation id — including soft-revoked
     * ones, because "what did the write actually do" and "what does a reader
     * see" are different questions worth being able to ask separately.
     *
     * @var array<string, array{
     *     id: string,
     *     peer_id: string,
     *     user_id: string,
     *     granted_at: int,
     *     revoked_at: int|null
     * }>
     */
    public array $rows = [];

    /** @var list<array{0: string, 1: string, 2: string}> grant() calls, in order. */
    public array $grantCalls = [];

    /** @var list<string> revoke() calls, in order. */
    public array $revokeCalls = [];

    /**
     * Deliberately does NOT call parent::__construct(): the real one takes the
     * DBAL connection, and this double never opens one.
     */
    public function __construct()
    {
    }

    #[\Override]
    public function grant(string $id, string $peerId, string $userId): void
    {
        $this->grantCalls[] = [$id, $peerId, $userId];

        foreach ($this->rows as $row) {
            // The unique key is (peer_id, user_id), not id: a re-grant of the
            // same pair refreshes the existing row, exactly as the upsert does.
            if ($row['peer_id'] === $peerId && $row['user_id'] === $userId) {
                $this->rows[$row['id']]['revoked_at'] = null;

                return;
            }
        }

        $this->rows[$id] = [
            'id' => $id,
            'peer_id' => $peerId,
            'user_id' => $userId,
            'granted_at' => time(),
            'revoked_at' => null,
        ];
    }

    #[\Override]
    public function revoke(string $id): void
    {
        $this->revokeCalls[] = $id;

        if (isset($this->rows[$id])) {
            $this->rows[$id]['revoked_at'] = time();
        }
    }

    #[\Override]
    public function getActiveDelegationsForUser(string $userId): array
    {
        return $this->active(static fn (array $row): bool => $row['user_id'] === $userId);
    }

    #[\Override]
    public function getActiveDelegationsForPeer(string $peerId): array
    {
        return $this->active(static fn (array $row): bool => $row['peer_id'] === $peerId);
    }

    #[\Override]
    public function getDelegationById(string $id): ?array
    {
        return $this->rows[$id] ?? null;
    }

    #[\Override]
    public function isUserAdminOnPeer(string $peerId, string $userId): bool
    {
        return $this->firstActiveMatching(
            static fn (array $row): bool => $row['peer_id'] === $peerId
                && $row['user_id'] === $userId,
        ) !== null;
    }

    /**
     * How many ACTIVE (unrevoked) privilege rows exist in the whole table —
     * the blunt "nothing was granted" probe.
     */
    public function activeCount(): int
    {
        return count($this->activeRows());
    }

    /**
     * @param callable(array<string, mixed>): bool $filter
     *
     * @return list<array<string, mixed>>
     */
    private function active(callable $filter): array
    {
        $out = [];
        foreach ($this->activeRows() as $row) {
            /** @var array<string, mixed> $row */
            if ($filter($row)) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function activeRows(): array
    {
        $out = [];
        foreach ($this->rows as $row) {
            if ($row['revoked_at'] === null) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * @param callable(array<string, mixed>): bool $filter
     *
     * @return array<string, mixed>|null
     */
    private function firstActiveMatching(callable $filter): ?array
    {
        foreach ($this->activeRows() as $row) {
            /** @var array<string, mixed> $row */
            if ($filter($row)) {
                return $row;
            }
        }

        return null;
    }
}
