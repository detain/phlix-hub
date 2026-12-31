<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Auth;

use PHPUnit\Framework\TestCase;
use Phlix\Hub\Auth\AuthManager;
use Phlix\Hub\Auth\JwtHandler;
use Phlix\Hub\Auth\PasswordResetService;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Common\Support\Ids;
use Phlix\Hub\Tests\Support\RecordingStructuredLogger;

/**
 * Pinned shape of the password-reset ISSUED log line (finding
 * phlix-hub-identity-009, hub-identity-009).
 *
 * ## The law this file owns
 *
 * `AuthManager::requestPasswordReset()` announces its mint on the auth log
 * channel. That channel is a durable store — `var/logs` is tailable through
 * the admin log surface and hoarded by every backup and shipper — so the line
 * may carry a CORRELATION HANDLE and never the spendable secret. Two arms,
 * both required by the acceptance:
 *
 *  - POSITIVE: the handle is actually there and actually exact — `user_id`,
 *    `token_fp` (the leading 16 hex chars of the SHA-256 the store persists as
 *    `token_hash`, so an investigator pins the DB row from the line),
 *    `handoff_file` and `ttl_seconds` — with those values.
 *  - NEGATIVE: no 64-hex token value appears anywhere in the recorded
 *    context, at any level, and the raw token string itself is absent. The
 *    raw secret is minted by {@see Ids::token()} as exactly 64 lowercase hex
 *    chars, so the shape test is not a hypothetical: a logged real token IS a
 *    64-hex string, and a context that grew a `token` leg reddens here by
 *    name.
 *
 * ## Why a recording logger and not a re-derived guess
 *
 * The estate's artefact law (S345 rule 2): a log line is something you read
 * back. {@see RecordingStructuredLogger} captures the ACTUAL (level, message,
 * context) triples AuthManager hands the logger — the negative arm then
 * judges what the code really emitted rather than a fingerprint the test
 * re-computes and hopes matches. The stream-file leg re-runs the same drive
 * through a real handler writing to scratch, so the shape is also pinned as
 * bytes leaving the logger, not just as a PHP array.
 *
 * No raw-token-to-log opt-in dial exists and none is wanted here: the seat
 * forbids one unless the owner asks, and the operator door is the CLI
 * (`bin/phlix reset:peek`, pinned in `ResetPeekCommandTest`).
 *
 * @package Phlix\Hub\Tests\Unit\Auth
 */
final class PasswordResetIssuedLogShapeTest extends TestCase
{
    private const SECRET = 'an-extra-long-test-secret-with-32-bytes-min';
    private const IP = '203.0.113.7';

    /** A real mint shape: 32 CSPRNG bytes hex-encoded, i.e. 64 hex chars. */
    private string $rawToken = '';

    /** Scratch hand-off dir, so the mint never writes into the checkout. */
    private string $handoffDir = '';

    #[\Override]
    protected function setUp(): void
    {
        $this->rawToken = Ids::token(32);
        self::assertSame(64, strlen($this->rawToken), 'the fixture must be the real 64-hex mint shape');

        $dir = sys_get_temp_dir() . '/phlix-hub-id009-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0700, true), 'the hand-off scratch dir must be creatable');
        $this->handoffDir = $dir;
        putenv('HUB_RESET_HANDOFF_DIR=' . $dir);
    }

    #[\Override]
    protected function tearDown(): void
    {
        putenv('HUB_RESET_HANDOFF_DIR');
        foreach (glob($this->handoffDir . '/*') ?: [] as $leftover) {
            unlink($leftover);
        }
        @rmdir($this->handoffDir);
        $this->handoffDir = '';
    }

    private function manager(StructuredLogger $logger): AuthManager
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findByEmail')->with('member@example.test')->willReturn(['id' => 'u-1']);

        $resets = $this->createMock(PasswordResetService::class);
        $resets->method('issue')->with('u-1')->willReturn($this->rawToken);
        $resets->expects(self::once())->method('revokeOutstandingFor')->with('u-1');

        return new AuthManager(
            $repo,
            new JwtHandler(self::SECRET),
            $this->createMock(AuditLogger::class),
            $logger,
            new RateLimiter(windowSeconds: 900, maxAttempts: 5, cap: 1000),
            null,
            null,
            null,
            true,
            null,
            null,
            null,
            $resets,
        );
    }

    public function testTheIssuedContextCarriesTheCorrelationHandleWithExactValues(): void
    {
        $recorder = new RecordingStructuredLogger();
        $this->manager($recorder)->requestPasswordReset('member@example.test', self::IP);

        $issued = $recorder->recordsFor('warning');
        self::assertCount(1, $issued, 'exactly one warning line: the issued announcement');
        self::assertStringContainsString('Password reset token issued', $issued[0]['message']);

        $context = $issued[0]['context'];

        // Positive arm — the handle is present, with the values that make it
        // correlatable. token_fp is EXACT, not arbitrary: PasswordResetService
        // ::issue() persists token_hash = hash('sha256', raw), so the prefix
        // on the line is the prefix of the stored column.
        self::assertSame(
            ['user_id', 'token_fp', 'handoff_file', 'ttl_seconds'],
            array_keys($context),
            'the issued context must carry exactly the correlation handle — no more legs, no fewer',
        );
        self::assertSame('u-1', $context['user_id']);
        self::assertSame(substr(hash('sha256', $this->rawToken), 0, 16), $context['token_fp']);
        self::assertSame(PasswordResetService::RESET_TTL_SECONDS, $context['ttl_seconds']);
        self::assertIsString($context['handoff_file']);
        self::assertStringStartsWith($this->handoffDir . '/', $context['handoff_file']);
        self::assertStringEndsWith(
            '-' . substr(hash('sha256', $this->rawToken), 0, 16) . '.txt',
            $context['handoff_file'],
            'the file name and the log line pair up on the fingerprint, so the operator door is findable '
            . 'from the line without the line carrying the secret',
        );
    }

    public function testNoRecordedContextCarriesA64HexTokenValueOrTheRawToken(): void
    {
        $recorder = new RecordingStructuredLogger();
        $this->manager($recorder)->requestPasswordReset('member@example.test', self::IP);

        $records = $recorder->all();
        self::assertNotEmpty($records, 'the drive must actually have emitted lines to judge');

        foreach ($records as $index => $record) {
            $where = '#' . $index . ' ' . $record['level'] . ' "' . $record['message'] . '"';

            // Negative arm, leg 1: no VALUE in the context is a 64-hex token.
            foreach ($record['context'] as $key => $value) {
                if (!is_string($value)) {
                    continue;
                }
                self::assertSame(
                    0,
                    preg_match('/\A[0-9a-fA-F]{64}\z/', $value),
                    'phlix-hub-identity-009: context leg "' . $key . '" on ' . $where
                    . ' is a 64-hex value — a spendable reset token shape must never enter the log channel',
                );

                // Negative arm, leg 2: the raw secret itself, verbatim, as a
                // substring anywhere in any leg.
                self::assertFalse(
                    str_contains($value, $this->rawToken),
                    'phlix-hub-identity-009: context leg "' . $key . '" on ' . $where
                    . ' contains the raw reset token',
                );
            }

            // And the whole serialised context, so a nested array cannot
            // smuggle the value past the per-leg walk.
            $json = json_encode($record['context']);
            self::assertIsString($json);
            self::assertSame(
                0,
                preg_match('/[0-9a-fA-F]{64}/', $json),
                'phlix-hub-identity-009: the serialised context of ' . $where . ' contains a 64-hex run',
            );
            self::assertStringNotContainsString($this->rawToken, $json, 'raw token in ' . $where);
        }
    }

    public function testTheEmittedLogBytesCarryNo64HexTokenAndStillCarryTheFingerprint(): void
    {
        // The same drive through a REAL handler writing to a scratch stream:
        // the shape must hold as bytes leaving the logger, not only as the
        // array a double received.
        $capture = (string) tempnam(sys_get_temp_dir(), 'phlix-hub-id009-emit-');
        $logger = new StructuredLogger('auth', [
            'handlers' => ['stream' => ['type' => 'stream', 'path' => $capture, 'level' => 'debug']],
            'processors' => [],
        ]);

        try {
            $this->manager($logger)->requestPasswordReset('member@example.test', self::IP);

            $log = (string) file_get_contents($capture);
            self::assertNotSame('', $log, 'the capture must actually hold the emitted lines');
            self::assertStringContainsString('Password reset token issued', $log);
            self::assertStringContainsString(substr(hash('sha256', $this->rawToken), 0, 16), $log);

            self::assertStringNotContainsString($this->rawToken, $log, 'the raw token reached the log file');
            self::assertSame(
                0,
                preg_match('/[0-9a-fA-F]{64}/', $log),
                'phlix-hub-identity-009: a 64-hex token-shaped value was emitted to the log stream',
            );
        } finally {
            unlink($capture);
        }
    }

    public function testTheHandoffFailureLineIsEquallyClean(): void
    {
        // The error arm shouts about a shut door; it must not shout the key.
        $blocker = $this->handoffDir . '/blocker';
        self::assertIsInt(file_put_contents($blocker, ''));
        putenv('HUB_RESET_HANDOFF_DIR=' . $blocker . '/nested');

        $recorder = new RecordingStructuredLogger();
        $this->manager($recorder)->requestPasswordReset('member@example.test', self::IP);

        $errors = $recorder->recordsFor('error');
        self::assertCount(1, $errors, 'the unwritable hand-off door is shouted once');
        self::assertStringContainsString('could not be written', $errors[0]['message']);
        $json = (string) json_encode($errors[0]['context']);
        self::assertSame(
            0,
            preg_match('/[0-9a-fA-F]{64}/', $json),
            'phlix-hub-identity-009: the hand-off failure line carries a 64-hex value',
        );
        self::assertFalse(str_contains($json, $this->rawToken));
    }
}
