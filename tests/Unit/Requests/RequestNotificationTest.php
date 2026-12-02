<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Requests;

use PHPUnit\Framework\TestCase;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Hub\AuditLogRepository;
use Phlix\Hub\Requests\RequestNotification;
use RuntimeException;

/**
 * Unit tests for {@see RequestNotification}.
 *
 * @package Phlix\Hub\Tests\Unit\Requests
 */
final class RequestNotificationTest extends TestCase
{
    public function testNotifySubmittedLogsMessage(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::once())
            ->method('info')
            ->with(
                'Request submitted — recorded, not pushed',
                self::callback(static fn (array $ctx) => $ctx['user_id'] === 'u1' && $ctx['title'] === 'My Movie'),
            );

        (new RequestNotification($logger))->notifySubmitted('u1', 'My Movie');
    }

    public function testNotifyApprovedLogsMessage(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::once())
            ->method('info')
            ->with('Request approved — recorded, not pushed', self::isArray());

        (new RequestNotification($logger))->notifyApproved('u1', 'My Movie');
    }

    public function testNotifyRejectedAppendsReasonToMessage(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::once())
            ->method('info')
            ->with(
                'Request rejected — recorded, not pushed',
                self::callback(static function (array $ctx) {
                    return $ctx['reason'] === 'not appropriate'
                        && str_contains((string) $ctx['message'], 'not appropriate');
                }),
            );

        (new RequestNotification($logger))->notifyRejected('u1', 'My Movie', 'not appropriate');
    }

    public function testNotifyAvailableLogsMessage(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::once())
            ->method('info')
            ->with('Request available — recorded, not pushed', self::isArray());

        (new RequestNotification($logger))->notifyAvailable('u1', 'My Movie');
    }

    /**
     * Major 44: an admin reason written as normal prose ("Not available here.")
     * must not double the sentence terminator in the composed message.
     */
    public function testRejectedReasonEndingInPeriodDoesNotDoubleUp(): void
    {
        $captured = null;
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::once())
            ->method('info')
            ->with(
                'Request rejected — recorded, not pushed',
                self::callback(static function (array $ctx) use (&$captured): bool {
                    $captured = (string) $ctx['message'];

                    return true;
                }),
            );

        (new RequestNotification($logger))->notifyRejected('u1', 'My Movie', 'Not available in your region.');

        self::assertSame(
            "Your request \u{2018}My Movie\u{2019} was rejected: Not available in your region.",
            $captured,
        );
    }

    /**
     * Major 43 (amended by S-hub-once-18): every lifecycle entry must carry
     * the honest delivery status. The note no longer claims "no user was
     * notified" in the old log-only sense — it must name BOTH sinks (hub
     * log + audit_logs row, whose read path is admin-gated per the r1
     * correction) and admit the pull-model posture so a record is
     * never mistaken for active push delivery.
     */
    public function testEveryEntryCarriesTheDeliveryStatusField(): void
    {
        $records = [];
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::exactly(4))
            ->method('info')
            ->with(
                self::matchesRegularExpression('/recorded, not pushed$/'),
                self::callback(static function (array $ctx) use (&$records): bool {
                    $records[] = $ctx;

                    $note = (string) ($ctx['delivery'] ?? '');

                    return is_string($ctx['delivery'] ?? null)
                        && str_contains($note, 'audit')
                        && str_contains($note, 'pull-model');
                }),
            );

        $notifier = new RequestNotification($logger);
        $notifier->notifySubmitted('u1', 'T');
        $notifier->notifyApproved('u1', 'T');
        $notifier->notifyRejected('u1', 'T', 'r');
        $notifier->notifyAvailable('u1', 'T');

        self::assertCount(4, $records);
    }

    /**
     * S-hub-once-18 acceptance (prose corrected by r1): each lifecycle event
     * stamps the audit sink attributed to the REQUESTING member with its
     * event slug, resource id, and the title/message text. The stamp is
     * attribution, not member-visible delivery — the audit read path is
     * admin-gated.
     */
    public function testEachEventStampsTheAuditSinkAttributedToTheMember(): void
    {
        $stamps = [];
        $repo = $this->createMock(AuditLogRepository::class);
        $repo->method('log')
            ->willReturnCallback(
                static function (
                    string $event,
                    ?string $userId = null,
                    ?string $sessionId = null,
                    ?string $deviceId = null,
                    ?string $resource = null,
                    ?string $action = null,
                    bool $success = true,
                    ?string $reason = null,
                    ?string $ipAddress = null,
                    ?string $userAgent = null,
                    array $context = [],
                ) use (&$stamps): void {
                    $stamps[] = ['event' => $event, 'user' => $userId, 'resource' => $resource, 'context' => $context];
                },
            );

        $logger = $this->createMock(StructuredLogger::class);
        $notifier = new RequestNotification($logger, $repo);

        $notifier->notifySubmitted('u1', 'T', 'r1');
        $notifier->notifyApproved('u1', 'T', 'r1');
        $notifier->notifyRejected('u1', 'T', 'because', 'r1');
        $notifier->notifyAvailable('u1', 'T', 'r1');

        self::assertSame(
            ['request.submitted', 'request.approved', 'request.rejected', 'request.available'],
            array_column($stamps, 'event'),
        );
        foreach ($stamps as $stamp) {
            self::assertSame('u1', $stamp['user'], 'stamps attribute to the requesting member');
            self::assertSame('r1', $stamp['resource'], 'stamps carry the request id as resource');
            self::assertSame('T', $stamp['context']['title']);
            self::assertIsString($stamp['context']['message']);
            self::assertNotSame('', $stamp['context']['message']);
        }

        self::assertSame('because', $stamps[2]['context']['reason']);
    }

    /**
     * The availability stamp — the specific law this step exists to enforce:
     * a title becoming available must reach the observable audit sink (not
     * just the hub log). The sink is an audit_logs row attributed to the
     * member; its read path is admin-gated, so the member's own surface is
     * the request list status.
     */
    public function testAvailabilityReachesTheAuditSink(): void
    {
        $repo = $this->createMock(AuditLogRepository::class);
        $repo->expects(self::once())
            ->method('log')
            ->with(
                'request.available',
                'u9',
                self::anything(),
                self::anything(),
                'req-77',
                self::anything(),
                self::anything(),
                self::anything(),
                self::anything(),
                self::anything(),
                self::callback(static fn (array $ctx): bool => ($ctx['title'] ?? '') === 'Dune'
                    && str_contains((string) ($ctx['message'] ?? ''), 'available')),
            );

        $logger = $this->createMock(StructuredLogger::class);

        (new RequestNotification($logger, $repo))->notifyAvailable('u9', 'Dune', 'req-77');
    }

    /**
     * Without a request id (unwired legacy callers) the stamp still lands,
     * just with a null resource — attribution to the member is the point.
     */
    public function testStampWithoutRequestIdKeepsMemberAttribution(): void
    {
        $repo = $this->createMock(AuditLogRepository::class);
        $repo->expects(self::once())
            ->method('log')
            ->with(
                'request.submitted',
                'u1',
                self::anything(),
                self::anything(),
                self::isNull(),
                self::anything(),
                self::anything(),
                self::anything(),
                self::anything(),
                self::anything(),
                self::anything(),
            );

        $logger = $this->createMock(StructuredLogger::class);

        (new RequestNotification($logger, $repo))->notifySubmitted('u1', 'T');
    }

    /**
     * A stamping failure must never break the caller (the hub-log line was
     * already written) — it degrades to a warning, not an exception.
     */
    public function testStampFailureDegradesToWarningWithoutRethrow(): void
    {
        $repo = $this->createMock(AuditLogRepository::class);
        $repo->method('log')->willThrowException(new RuntimeException('audit store down'));

        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::once())
            ->method('warning')
            ->with(
                'Request audit stamp failed — the hub log line stands as the record',
                self::callback(static fn (array $ctx): bool => ($ctx['event'] ?? '') === 'request.approved'
                    && ($ctx['user_id'] ?? '') === 'u1'),
            );

        $notifier = new RequestNotification($logger, $repo);
        $notifier->notifyApproved('u1', 'T', 'r1');
    }

    /**
     * Repo-null posture (tests/unwired hosts): logging keeps working exactly
     * as before — the sink is additive, not required.
     */
    public function testLogOnlyPostureSurvivesWithoutAuditRepo(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::once())
            ->method('info')
            ->with('Request available — recorded, not pushed', self::isArray());
        $logger->expects(self::never())->method('warning');

        (new RequestNotification($logger))->notifyAvailable('u1', 'T', 'r1');
    }
}
