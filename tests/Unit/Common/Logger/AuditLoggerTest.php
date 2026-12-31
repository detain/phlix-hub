<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Common\Logger;

use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Hub\AuditLogRepository;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for {@see AuditLogger}.
 *
 * @package Phlix\Hub\Tests\Unit\Common\Logger
 */
final class AuditLoggerTest extends TestCase
{
    public function testLogLoginSuccessUsesInfoLevel(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::once())
            ->method('info')
            ->with('User login attempt', [
                'event'     => 'login',
                'user_id'   => 'u-1',
                'device_id' => 'dev',
                'success'   => true,
                'reason'    => null,
            ]);

        (new AuditLogger($logger))->logLogin('u-1', 'dev', true);
    }

    public function testLogLoginFailureCarriesReason(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::once())
            ->method('info')
            ->with('User login attempt', self::callback(static function ($context): bool {
                return is_array($context)
                    && ($context['success'] ?? null) === false
                    && ($context['reason'] ?? null) === 'bad_password';
            }));

        (new AuditLogger($logger))->logLogin('u-1', 'dev', false, 'bad_password');
    }

    public function testLogLogoutEmitsInfo(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::once())
            ->method('info')
            ->with('User logout', [
                'event'      => 'logout',
                'user_id'    => 'u-2',
                'session_id' => 'sess-9',
            ]);

        (new AuditLogger($logger))->logLogout('u-2', 'sess-9');
    }

    public function testLogFailedAuthEmitsWarningWithPiiRedacted(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        // S-hub-once-08 flipped law: this pin previously asserted the
        // plaintext username 'attacker' reached the audit channel — that was
        // the defect. The redaction net now fingerprints it at the boundary.
        $logger->expects(self::once())
            ->method('warning')
            ->with('Authentication failure', self::callback(static function ($context): bool {
                return is_array($context)
                    && ($context['event'] ?? null) === 'auth_failure'
                    && ($context['reason'] ?? null) === 'rate_limited'
                    && ($context['username_fp'] ?? null) === AuditLogger::identifierFingerprint('attacker')
                    && !array_key_exists('username', $context)
                    && !in_array('attacker', $context, true);
            }));

        (new AuditLogger($logger))->logFailedAuth('rate_limited', ['username' => 'attacker']);
    }

    public function testLogPermissionDeniedEmitsWarning(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::once())
            ->method('warning')
            ->with('Permission denied', [
                'event'    => 'permission_denied',
                'user_id'  => 'u-3',
                'resource' => 'admin',
                'action'   => 'access',
            ]);

        (new AuditLogger($logger))->logPermissionDenied('u-3', 'admin', 'access');
    }

    public function testLogSignupEmitsInfoWithFingerprintedIdentifiers(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        // S-hub-once-08 flipped law: signup context reaches the audit channel
        // only as correlation fingerprints — never plaintext username/email.
        $logger->expects(self::once())
            ->method('info')
            ->with('User signup', [
                'event'       => 'signup',
                'user_id'     => 'u-4',
                'username_fp' => AuditLogger::identifierFingerprint('dave'),
                'email_fp'    => AuditLogger::identifierFingerprint('d@example.com'),
            ]);

        (new AuditLogger($logger))->logSignup('u-4', 'dave', 'd@example.com');
    }

    public function testIdentifierFingerprintIsTheEstateTruncatedSha256Idiom(): void
    {
        self::assertSame(
            substr(hash('sha256', 'alice'), 0, 16),
            AuditLogger::identifierFingerprint('alice')
        );
        self::assertSame(16, strlen(AuditLogger::identifierFingerprint('alice')));
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', AuditLogger::identifierFingerprint('alice'));
        // Deterministic correlation key, never the plaintext.
        self::assertSame(AuditLogger::identifierFingerprint('alice'), AuditLogger::identifierFingerprint('alice'));
        self::assertNotSame('alice', AuditLogger::identifierFingerprint('alice'));
    }

    /**
     * Adapts an assertion closure to {@see AuditLogRepository::log()}'s
     * signature so the mock binds PHPUnit's reconstructed arguments reliably
     * (named production calls arrive at mock callbacks positionally); the
     * assertion receives the full row as a name-keyed array.
     *
     * @param \Closure(array<string, mixed>): void $assert
     */
    private static function onRepoLog(\Closure $assert): \Closure
    {
        return static function (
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
        ) use ($assert): void {
            $assert(compact(
                'event',
                'userId',
                'sessionId',
                'deviceId',
                'resource',
                'action',
                'success',
                'reason',
                'ipAddress',
                'userAgent',
                'context',
            ));
        };
    }

    public function testSignupPersistsOnlyFingerprintedResourceAndContextToRepository(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $repo = $this->createMock(AuditLogRepository::class);

        $repo->expects(self::once())
            ->method('log')
            ->willReturnCallback(self::onRepoLog(static function (array $row): void {
                self::assertSame('signup', $row['event']);
                self::assertSame('u-4', $row['userId']);
                self::assertSame(
                    AuditLogger::identifierFingerprint('dave'),
                    $row['resource'],
                    'resource column must carry the username fingerprint'
                );
                self::assertSame([
                    'username_fp' => AuditLogger::identifierFingerprint('dave'),
                    'email_fp'    => AuditLogger::identifierFingerprint('d@example.com'),
                ], $row['context'], 'context must carry only *_fp fingerprints');

                // The step's "never lands" pin: no plaintext identifier is
                // present anywhere in what the repository receives.
                $received = json_encode($row, JSON_THROW_ON_ERROR);
                self::assertStringNotContainsString('dave', $received);
                self::assertStringNotContainsString('d@example.com', $received);
            }));

        (new AuditLogger($logger, $repo))->logSignup('u-4', 'dave', 'd@example.com');
    }

    public function testFailedAuthRedactsPlaintextContextIntoRepository(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $repo = $this->createMock(AuditLogRepository::class);

        $repo->expects(self::once())
            ->method('log')
            ->willReturnCallback(self::onRepoLog(static function (array $row): void {
                self::assertSame('auth_failure', $row['event']);
                self::assertSame([
                    'identifier_fp' => AuditLogger::identifierFingerprint('ghost'),
                    'email_fp'      => AuditLogger::identifierFingerprint('ghost@example.org'),
                    'device_id'     => 'dev-1',
                ], $row['context']);

                $received = json_encode($row, JSON_THROW_ON_ERROR);
                self::assertStringNotContainsString('ghost@example.org', $received);
                // 'ghost' as a bare plaintext identifier value is gone; only
                // its 16-hex fingerprint remains.
                self::assertStringNotContainsString('"ghost"', $received);
            }));

        (new AuditLogger($logger, $repo))->logFailedAuth('unknown_user', [
            'identifier' => 'ghost',
            'email'      => 'ghost@example.org',
            'device_id'  => 'dev-1',
        ]);
    }

    /**
     * phlix-hub-once-010 (S-once-012): logAdminAction() is the fourth writer to
     * the audit sinks and, until this step, the only one that did NOT route its
     * context through redactPii() — the logFailedAuth/logSignup/logCliAction
     * writers all fingerprint a plaintext username/email/identifier before
     * EITHER sink sees it, while an admin action carrying a username-shaped key
     * reached both the audit file channel and the `audit_logs` context column in
     * the clear. This pins the parity: one call, both sinks, the redacted form.
     */
    public function testAdminActionRedactsPlaintextContextIntoBothSinks(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::once())
            ->method('info')
            ->with('Admin action', self::callback(static function ($context): bool {
                return is_array($context)
                    && ($context['event'] ?? null) === 'admin_action'
                    && ($context['username_fp'] ?? null) === AuditLogger::identifierFingerprint('mallory')
                    && ($context['is_admin'] ?? null) === true
                    && !array_key_exists('username', $context)
                    && !in_array('mallory', $context, true);
            }));

        $repo = $this->createMock(AuditLogRepository::class);
        $repo->expects(self::once())
            ->method('log')
            ->willReturnCallback(self::onRepoLog(static function (array $row): void {
                self::assertSame('admin_action', $row['event']);
                self::assertSame('admin-1', $row['userId']);
                self::assertSame([
                    'username_fp' => AuditLogger::identifierFingerprint('mallory'),
                    'is_admin'    => true,
                ], $row['context'], 'context must carry only the *_fp fingerprint, never the plaintext');

                // The "never lands" pin: no plaintext identifier survives
                // anywhere in what the repository receives.
                $received = json_encode($row, JSON_THROW_ON_ERROR);
                self::assertStringNotContainsString('mallory', $received);
            }));

        (new AuditLogger($logger, $repo))->logAdminAction('admin-1', 'user.set_admin', 'u-7', [
            'username' => 'mallory',
            'is_admin' => true,
        ]);
    }

    public function testFailedAuthPersistsIpAndUserAgentWhenAvailable(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::once())
            ->method('warning')
            ->with('Authentication failure', self::callback(static function ($context): bool {
                return is_array($context)
                    && ($context['ip_address'] ?? null) === '1.2.3.4'
                    && ($context['user_agent'] ?? null) === 'curl/8.5.0';
            }));

        $repo = $this->createMock(AuditLogRepository::class);
        $repo->expects(self::once())
            ->method('log')
            ->willReturnCallback(self::onRepoLog(static function (array $row): void {
                self::assertSame('1.2.3.4', $row['ipAddress']);
                self::assertSame('curl/8.5.0', $row['userAgent']);
            }));

        (new AuditLogger($logger, $repo))->logFailedAuth(
            'rate_limited',
            ['user_id' => 'u-9'],
            '1.2.3.4',
            'curl/8.5.0'
        );
    }

    public function testLoginPersistsIpAndUserAgentWhenAvailable(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::once())
            ->method('info')
            ->with('User login attempt', [
                'event'      => 'login',
                'user_id'    => 'u-1',
                'device_id'  => 'dev',
                'success'    => true,
                'reason'     => null,
                'ip_address' => '9.9.9.9',
                'user_agent' => 'Firefox/145',
            ]);

        $repo = $this->createMock(AuditLogRepository::class);
        $repo->expects(self::once())
            ->method('log')
            ->willReturnCallback(self::onRepoLog(static function (array $row): void {
                self::assertSame('9.9.9.9', $row['ipAddress']);
                self::assertSame('Firefox/145', $row['userAgent']);
            }));

        (new AuditLogger($logger, $repo))->logLogin('u-1', 'dev', true, null, '9.9.9.9', 'Firefox/145');
    }

    public function testClientFactsAreNotPersistedWhenAbsentOrEmpty(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects(self::exactly(2))
            ->method('info')
            ->willReturnCallback(static function (string $message, array $context = []): void {
                self::assertArrayNotHasKey('ip_address', $context);
                self::assertArrayNotHasKey('user_agent', $context);
            });

        $repo = $this->createMock(AuditLogRepository::class);
        $repo->expects(self::exactly(2))
            ->method('log')
            ->willReturnCallback(self::onRepoLog(static function (array $row): void {
                // Explicit null — not a missing key, not an empty string:
                // '' must normalize to null before reaching the repository.
                self::assertArrayHasKey('ipAddress', $row);
                self::assertArrayHasKey('userAgent', $row);
                self::assertNull($row['ipAddress'], 'empty-string/absent IP must normalize to null');
                self::assertNull($row['userAgent'], 'empty-string/absent UA must normalize to null');
            }));

        // Omitted entirely…
        (new AuditLogger($logger, $repo))->logLogin('u-1', 'dev', true);
        // …and present-but-empty (controllers hand '' when the socket has no peer).
        (new AuditLogger($logger, $repo))->logSignup('u-4', 'dave', 'd@example.com', '', '');
    }

    /**
     * hub-tunnel-069 (S-tunnel-049): the grant event's durable row shape —
     * event slug, actor, resource, action tag, and the full correlation
     * context. This is what makes `GET /api/v1/me/audit-logs?event=…` able to
     * answer "who got access to what" after the fact.
     */
    public function testLibraryShareGrantPersistsDurableRow(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $repo = $this->createMock(AuditLogRepository::class);

        $repo->expects(self::once())
            ->method('log')
            ->willReturnCallback(self::onRepoLog(static function (array $row): void {
                self::assertSame('library_share_grant', $row['event']);
                self::assertSame('owner-1', $row['userId']);
                self::assertSame('share-9', $row['resource']);
                self::assertSame('grant', $row['action']);
                self::assertTrue($row['success']);
                self::assertSame([
                    'collaborator_id' => 'collab-1',
                    'server_id' => 'server-1',
                    'library_id' => 'lib-1',
                    'permission' => 'read',
                ], $row['context']);
            }));

        (new AuditLogger($logger, $repo))->logLibraryShareGrant(
            'owner-1',
            'share-9',
            'collab-1',
            'server-1',
            'lib-1',
            'read',
        );
    }

    public function testLibraryShareRevokePersistsDurableRow(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $repo = $this->createMock(AuditLogRepository::class);

        $repo->expects(self::once())
            ->method('log')
            ->willReturnCallback(self::onRepoLog(static function (array $row): void {
                self::assertSame('library_share_revoke', $row['event']);
                self::assertSame('owner-1', $row['userId']);
                self::assertSame('share-9', $row['resource']);
                self::assertSame('revoke', $row['action']);
            }));

        (new AuditLogger($logger, $repo))->logLibraryShareRevoke('owner-1', 'share-9');
    }

    /**
     * The deregister actor is the server (enrollment JWT), not a hub user, so
     * the row names the server as the resource and leaves user_id NULL — the
     * same no-FK system-event posture `logCliAction()` documents.
     */
    public function testServerDeregisterPersistsDurableRow(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $repo = $this->createMock(AuditLogRepository::class);

        $repo->expects(self::once())
            ->method('log')
            ->willReturnCallback(self::onRepoLog(static function (array $row): void {
                self::assertSame('server_deregister', $row['event']);
                self::assertNull($row['userId']);
                self::assertSame('server-1', $row['resource']);
                self::assertSame('deregister', $row['action']);
            }));

        (new AuditLogger($logger, $repo))->logServerDeregister('server-1');
    }

    /**
     * hub-tunnel-013: the disconnect reason is PEER-SUPPLIED and rides into
     * `audit_logs.action`, a VARCHAR(128) column. Uncapped it raised MySQL
     * 1406 on strict servers (and silently poisoned forensics on non-strict
     * ones); the clamp must happen AT this boundary, measured in characters.
     */
    public function testHubDisconnectClampsPeerReasonToTheActionColumnWidth(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $repo = $this->createMock(AuditLogRepository::class);

        $longReason = str_repeat('x', 500);

        $repo->expects(self::once())
            ->method('log')
            ->willReturnCallback(self::onRepoLog(static function (array $row): void {
                self::assertSame('hub_disconnect', $row['event']);
                // The exact expected string pins both halves of the contract
                // at once: the 128-char ceiling (the VARCHAR(128) width) and
                // that the clamp keeps the LEADING characters of the reason.
                self::assertSame(
                    str_repeat('x', AuditLogger::MAX_AUDITED_ACTION_CHARS),
                    $row['action'],
                    'action column must carry the peer reason clamped to the VARCHAR(128) width',
                );
                self::assertSame(['peer_name' => 'Leaf'], $row['context']);
            }));

        (new AuditLogger($logger, $repo))->logHubDisconnect('peer-1', 'Leaf', $longReason);
    }

    /**
     * The clamp is a ceiling, not a rewrite: a machine reason that already
     * fits the column lands byte-identical.
     */
    public function testHubDisconnectPassesShortReasonThroughUnchanged(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $repo = $this->createMock(AuditLogRepository::class);

        $repo->expects(self::once())
            ->method('log')
            ->willReturnCallback(self::onRepoLog(static function (array $row): void {
                self::assertSame('session_expired', $row['action']);
            }));

        (new AuditLogger($logger, $repo))->logHubDisconnect('peer-1', 'Leaf', 'session_expired');
    }
}
