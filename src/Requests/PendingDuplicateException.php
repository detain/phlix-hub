<?php

/**
 * Phlix hub component: Requests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Requests;

use RuntimeException;

/**
 * Thrown by {@see RequestManager::createRequest()} when the INSERT itself
 * was refused by the pending-dedup UNIQUE (migration
 * 078_requests_pending_unique): two concurrent same-target submits raced
 * past the advisory probe and the database picked the winner — the row
 * carried here. The loser's request was NOT created, so the controller
 * answers with the SAME 200 echo frame the pre-probe dedup path gives
 * ("Request already pending."), never a 201 claiming a creation that did
 * not happen and never a second admin notification.
 *
 * This is not an error to the member: it is the race outcome, delivered as
 * data. A 1062 that is NOT this race (a different key, or a winner that
 * left `pending` before the re-read) is never wrapped in this exception —
 * the raw driver failure rethrows untouched.
 *
 * @package Phlix\Hub\Requests
 */
final class PendingDuplicateException extends RuntimeException
{
    /**
     * @param array<string,mixed> $request The hydrated pending row that won
     *        the race — the row the member's submit collided with.
     */
    public function __construct(
        public readonly array $request,
        ?\Throwable $previous = null,
    ) {
        parent::__construct('Request already pending.', 0, $previous);
    }
}
