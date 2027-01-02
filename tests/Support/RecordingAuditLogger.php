<?php

/**
 * Phlix hub test: Support.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Support;

use Phlix\Hub\Common\Logger\AuditLogger;

/**
 * Recording {@see AuditLogger} double: keeps the delegation-family and
 * auth-failure calls as data so a test can assert on the TRAIL, not just on
 * whether a named method fired.
 *
 * S-tunnel-011's acceptance clause is "before/after state is audit-logged",
 * which is a statement about the CONTENT of a log line — the pair of booleans
 * that distinguishes "confirming this changed something" from "confirming a
 * hub that already held the privilege". A PHPUnit mock expectation can pin the
 * arguments of one call; it cannot easily express "exactly one consent line,
 * and no consent line at all on the loser of a race". Recording the calls makes
 * both assertions ordinary array reads.
 *
 * Overrides only the methods these tests exercise, and never calls parent: the
 * real ones need a StructuredLogger and optionally a DB-backed repository, and
 * a recording double that also wrote a log line would make the two channels'
 * evidence indistinguishable.
 *
 * @package Phlix\Hub\Tests\Support
 */
final class RecordingAuditLogger extends AuditLogger
{
    /**
     * Every consent decision, in order: peer_id, user_id, requested_action,
     * action ('confirmed'|'rejected'), admin_before, admin_after, decided_by.
     *
     * @var list<array<string, mixed>>
     */
    public array $consentLines = [];

    /** @var list<array{peer_id: string, user_id: string, requested_action: string}> */
    public array $requestedLines = [];

    /** @var list<array{peer_id: string, user_id: string, action: string}> */
    public array $delegationLines = [];

    /** @var list<array{reason: string, context: array<string, mixed>}> */
    public array $failedAuthLines = [];

    /**
     * Deliberately does NOT call parent::__construct(): the real one requires a
     * StructuredLogger, and this double records instead of emitting.
     *
     * @psalm-suppress MissingParentConstructorCall
     */
    public function __construct()
    {
    }

    #[\Override]
    public function logAdminDelegation(string $peerId, string $userId, string $action): void
    {
        $this->delegationLines[] = ['peer_id' => $peerId, 'user_id' => $userId, 'action' => $action];
    }

    #[\Override]
    public function logAdminDelegationRequested(string $peerId, string $userId, string $requestedAction): void
    {
        $this->requestedLines[] = [
            'peer_id' => $peerId,
            'user_id' => $userId,
            'requested_action' => $requestedAction,
        ];
    }

    #[\Override]
    public function logAdminDelegationConsent(
        string $peerId,
        string $userId,
        string $requestedAction,
        string $decision,
        bool $adminBefore,
        bool $adminAfter,
        string $decidedBy,
    ): void {
        $this->consentLines[] = [
            'peer_id' => $peerId,
            'user_id' => $userId,
            'requested_action' => $requestedAction,
            'action' => $decision,
            'admin_before' => $adminBefore,
            'admin_after' => $adminAfter,
            'decided_by' => $decidedBy,
        ];
    }

    #[\Override]
    public function logFailedAuth(
        string $reason,
        array $context = [],
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): void {
        $this->failedAuthLines[] = ['reason' => $reason, 'context' => $context];
    }

    /**
     * Every refusal reason this logger was handed, in order.
     *
     * @return list<string>
     */
    public function failedAuthReasons(): array
    {
        return array_column($this->failedAuthLines, 'reason');
    }
}
