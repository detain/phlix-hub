<?php

/**
 * Phlix hub component: Requests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Requests;

use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Hub\AuditLogRepository;
use Throwable;

/**
 * Notification side-channel for request lifecycle events.
 *
 * DELIVERY TRUTH (review hub Major 43 / phlix-hub-once-005, as amended by
 * S-hub-once-18 and corrected by its r1 review): every event writes to TWO
 * sinks, and neither is a push. (1) The `HUB` log keeps the full record —
 * operator-visible only. (2) When the audit repository is wired (it is, in
 * the container), each event also stamps an `audit_logs` row ATTRIBUTED TO
 * the requesting member (`user_id`). The read path —
 * `GET /api/v1/me/audit-logs` — is registered with auth AND admin
 * middleware, so the trail is ADMIN-queryable, not member-queryable: a
 * member who opens that route gets a 403. What the member can actually
 * observe is the request list itself — an 'available' row. That replaced
 * the old posture where the hub log was the only sink and "no user ever
 * receives the message text" was literally true. This is PULL-model
 * visibility: a lifecycle record exists for whoever looks; a member who
 * does not open their requests sees nothing — the hub still has no
 * email/push/WebSocket fan-out. Every record therefore says "recorded, not
 * pushed" and carries a `delivery` field spelling that out; the `message`
 * is the sentence a future push channel WOULD send. Do not treat either
 * sink as proof a member was actively notified.
 *
 * @package Phlix\Hub\Requests
  *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
class RequestNotification
{
    /**
     * Honest delivery status stamped on every record (Major 43 law, kept
     * intact: a lifecycle line is never evidence of active notification).
     */
    private const string DELIVERY_NOTE =
        'recorded — written to the hub log and stamped into an audit_logs row attributed to the '
        . 'requesting member (audit read path GET /api/v1/me/audit-logs is admin-gated; the '
        . 'member-visible surface is the request list status) when the audit store is wired. '
        . 'The hub still has no email/push/WebSocket fan-out: this is pull-model visibility, not '
        . 'active delivery. The message field is the text a future push channel WOULD send.';

    private StructuredLogger $logger;

    /**
     * @param StructuredLogger|null    $logger    Optional logger; defaults to the HUB channel.
     * @param AuditLogRepository|null  $auditRepo Optional audit-log sink (S-hub-once-18; the
     *        read path is admin-gated — see class docblock). Null keeps the
     *        log-only posture for tests and unwired hosts.
     */
    public function __construct(
        ?StructuredLogger $logger = null,
        private readonly ?AuditLogRepository $auditRepo = null,
    ) {
        $this->logger = $logger ?? LoggerFactory::get(LogChannels::HUB);
    }

    /**
     * Record that a user's requested media became available in their library.
     *
     * @param string $userId    User UUID the request belongs to.
     * @param string $title     Title of the now-available media.
     * @param string $requestId Request UUID, stamped as the audit resource.
     */
    public function notifyAvailable(string $userId, string $title, string $requestId = ''): void
    {
        $message = "Your request \u{2018}{$title}\u{2019} is now available in your library.";

        $this->logger->info('Request available — recorded, not pushed', [
            'user_id'  => $userId,
            'title'    => $title,
            'delivery' => self::DELIVERY_NOTE,
            'message'  => $message,
        ]);
        $this->stamp('request.available', $userId, $requestId, [
            'title'   => $title,
            'message' => $message,
        ]);
    }

    /**
     * Record that a user's request was rejected.
     *
     * @param string $userId    User UUID the request belongs to.
     * @param string $title     Title of the rejected media.
     * @param string $reason    Rejection reason (admin-supplied free text from the wire).
     * @param string $requestId Request UUID, stamped as the audit resource.
     */
    public function notifyRejected(string $userId, string $title, string $reason, string $requestId = ''): void
    {
        // Major 44: reasons are normal prose and routinely end with a
        // period; appending one here produced "…rejected: …region..".
        // Trim the trailing sentence terminator (and stray whitespace)
        // before adding our own, so the sentence ends exactly once.
        $trimmedReason = rtrim(trim($reason), '.');
        $reasonText = $trimmedReason !== '' ? ": {$trimmedReason}" : '';
        $message = "Your request \u{2018}{$title}\u{2019} was rejected{$reasonText}.";

        $this->logger->info('Request rejected — recorded, not pushed', [
            'user_id'  => $userId,
            'title'    => $title,
            'reason'   => $reason,
            'delivery' => self::DELIVERY_NOTE,
            'message'  => $message,
        ]);
        $this->stamp('request.rejected', $userId, $requestId, [
            'title'   => $title,
            'reason'  => $reason,
            'message' => $message,
        ]);
    }

    /**
     * Record that a user's request was approved and entered the
     * download/transcode pipeline.
     *
     * @param string $userId    User UUID the request belongs to.
     * @param string $title     Title of the approved media.
     * @param string $requestId Request UUID, stamped as the audit resource.
     */
    public function notifyApproved(string $userId, string $title, string $requestId = ''): void
    {
        $message = "Your request \u{2018}{$title}\u{2019} has been approved and is being processed.";

        $this->logger->info('Request approved — recorded, not pushed', [
            'user_id'  => $userId,
            'title'    => $title,
            'delivery' => self::DELIVERY_NOTE,
            'message'  => $message,
        ]);
        $this->stamp('request.approved', $userId, $requestId, [
            'title'   => $title,
            'message' => $message,
        ]);
    }

    /**
     * Record that a request was submitted and is pending review.
     *
     * @param string $userId    User UUID that submitted the request.
     * @param string $title     Title of the requested media.
     * @param string $requestId Request UUID, stamped as the audit resource.
     */
    public function notifySubmitted(string $userId, string $title, string $requestId = ''): void
    {
        $message = "Your request for \u{2018}{$title}\u{2019} has been submitted and is pending review.";

        $this->logger->info('Request submitted — recorded, not pushed', [
            'user_id'  => $userId,
            'title'    => $title,
            'delivery' => self::DELIVERY_NOTE,
            'message'  => $message,
        ]);
        $this->stamp('request.submitted', $userId, $requestId, [
            'title'   => $title,
            'message' => $message,
        ]);
    }

    /**
     * Audit-log stamp for one lifecycle event (S-hub-once-18, prose
     * corrected by r1 — the sink that adds a durable read-side record to
     * the hub log; that record is read back through the ADMIN-gated audit
     * route, so this is not a member-visible delivery).
     *
     * A stamp failure must never break a caller whose state transition (or
     * response) is already committed, so it degrades to a hub warning: the
     * hub-log record written immediately before is the durable fallback.
     *
     * @param string               $event     Audit event slug (request.<lifecycle>).
     * @param string               $userId    Attributed member UUID.
     * @param string               $requestId Request UUID or '' when unknown.
     * @param array<string, mixed> $context   Title/message (+ reason) recorded on the row.
     */
    private function stamp(string $event, string $userId, string $requestId, array $context): void
    {
        $repo = $this->auditRepo;
        if ($repo === null) {
            return;
        }

        try {
            $repo->log(
                event: $event,
                userId: $userId,
                resource: $requestId !== '' ? $requestId : null,
                context: $context,
            );
        } catch (Throwable $e) {
            $this->logger->warning('Request audit stamp failed — the hub log line stands as the record', [
                'event'     => $event,
                'user_id'   => $userId,
                'exception' => $e->getMessage(),
            ]);
        }
    }
}
