<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Auth;

use PDOException;
use Phlix\Hub\Auth\AuthManager;
use Phlix\Hub\Auth\CredentialWriteError;
use Phlix\Hub\Auth\JwtHandler;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\LogChannels;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Console\Commands\UserCreateCommand;
use Phlix\Hub\Tests\Support\RecordingStructuredLogger;
use Phlix\Hub\Tests\Support\TempLoggerCapture;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;
use Workerman\MySQL\Connection;

/**
 * The credential-write error sinks scrub the interpolated statement (finding
 * hub-identity-011, step phlix-hub__identity::S-identity-011).
 *
 * ## The leak this file owns
 *
 * The connection layer renders a query failure as
 * `'SQL:' . $this->lastSQL() . ' ' . $driverMessage` with the SQLSTATE cast
 * into the exception code — both `Workerman\MySQL\Connection::execute()` and
 * the estate's own `PhlixMySQLConnection` rethrow sites build it that way.
 * `lastSQL()` is the statement with every bound value ALREADY interpolated, so
 * on a `users`-row write the message carries the argon2id digest (an
 * offline-cracking target even though the raw password never appears) and the
 * account email. Every sink that recorded `$e->getMessage()` verbatim was
 * therefore persisting a credential artefact into a durable store — the auth
 * log channel (`var/logs` is tailable through the admin log surface and hoarded
 * by every backup and shipper) or operator stdout.
 *
 * ## The shape that replaces it
 *
 * A sink may record the failure's IDENTITY: the exception class, its SQLSTATE,
 * its driver errno, and the driver's own words whenever no statement was
 * echoed (a `db down` with no `SQL:` marker stays `db down` — that rendering is
 * the operator diagnostic, not a secret). So every pin below is a PAIR:
 *
 *  - POSITIVE — `SQLSTATE` and the exception class are actually there, so a
 *    scrub that threw the diagnostic away with the statement reddens here.
 *    `PasswordResetIssuedLogShapeTest` established that a scrubbed line must
 *    keep its correlatable legs, not merely lose its secret.
 *  - NEGATIVE — nothing from the `SQL:` marker onward survives: no `SQL:`
 *    substring, no `$argon2id$` digest, no in-statement email, at any level,
 *    in the message AND in the context.
 *
 * The negative arm is the mutation pin the seat demands: restore any
 * `$e->getMessage()` at the sinks below and the corresponding test reddens on
 * the digest, not on a message-string coincidence.
 *
 * ## Why three capture seams
 *
 * The estate's artefact law (S345 rule 2) is that a log line is something you
 * read back. {@see RecordingStructuredLogger} judges the CALL ARGUMENTS at the
 * logger seam (per-leg inspection is what a shape assertion needs); a real
 * {@see StructuredLogger} writing to a scratch stream re-runs the same drive so
 * the shape holds as BYTES leaving the logger, past the formatter; and
 * {@see TempLoggerCapture} is the only seam that can reach
 * `UserRepository`'s internal `LoggerFactory::get()` call, which takes no
 * injected logger. The CLI sink is judged on the rendered terminal output,
 * which is where that leak actually landed.
 *
 * @package Phlix\Hub\Tests\Unit\Auth
 */
final class CredentialWriteSinkScrubTest extends TestCase
{
    use TempLoggerCapture;

    private const SECRET = 'an-extra-long-test-secret-with-32-bytes-min';

    /** The digest marker the vendor statement echo carries, verbatim. */
    private const DIGEST = '$argon2id$v=19$m=65536,t=4,p=1$c2FsdA$ZGlnZXN0VmFsdWU';

    private const EMAIL = 'alice@example.com';

    /**
     * A non-duplicate SQL failure on a credential INSERT: SQLSTATE 22001
     * (string-data truncation, one of the codes the finding names), rendered
     * exactly the way the connection layer renders it — interpolated statement
     * first, driver text after.
     */
    private static function truncationFailure(): PDOException
    {
        return new PDOException(
            'SQL:INSERT INTO users (`id`, `username`, `email`, `password_hash`)'
            . " VALUES ('u-1', 'alice', '" . self::EMAIL . "', '" . self::DIGEST . "')"
            . " #22001: SQLSTATE[22001]: String data, right truncated: 1406"
            . " Data too long for column 'password_hash' at row 1",
            22001,
        );
    }

    /**
     * A duplicate-key failure whose index the hub has no model for — the arm
     * that must keep failing LOUD (never laundered into a client answer) while
     * still being scrubbed on the way to the log.
     */
    private static function unmappedDuplicateFailure(): PDOException
    {
        return new PDOException(
            'SQL:INSERT INTO users (`id`, `username`, `email`, `password_hash`)'
            . " VALUES ('u-1', 'alice', '" . self::EMAIL . "', '" . self::DIGEST . "')"
            . " #23000: SQLSTATE[23000]: Integrity constraint violation: 1062"
            . " Duplicate entry 'x' for key 'users.uk_users_display_name'",
            23000,
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    private static function assertScrubbed(array $context, string $where): void
    {
        $haystack = $where . ' ' . (string) json_encode($context);

        foreach (['SQL:', self::DIGEST, 'argon2id', self::EMAIL] as $forbidden) {
            self::assertStringNotContainsString(
                $forbidden,
                $haystack,
                'hub-identity-011: ' . $where . ' recorded the interpolated statement '
                . '(found ' . $forbidden . ") — a credential-write sink may carry the failure's"
                . " identity and nothing from the 'SQL:' marker onward",
            );
        }
    }

    private function manager(StructuredLogger $logger, UserRepository $repo): AuthManager
    {
        return new AuthManager(
            $repo,
            new JwtHandler(self::SECRET),
            $this->createMock(AuditLogger::class),
            $logger,
            new RateLimiter(windowSeconds: 900, maxAttempts: 5, cap: 1000),
        );
    }

    /**
     * A register-path repository whose INSERT dies on the given failure.
     *
     * @param callable(): Throwable $onCreate
     */
    private function driveRegister(callable $onCreate): UserRepository
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('usernameExists')->willReturn(false);
        $repo->method('emailExists')->willReturn(false);
        $repo->method('create')->willThrowException($onCreate());

        return $repo;
    }

    public function testRegisterGenericFailureLogsIdentityNotStatement(): void
    {
        $recorder = new RecordingStructuredLogger();
        $repo = $this->driveRegister(static fn (): PDOException => self::truncationFailure());

        try {
            $this->manager($recorder, $repo)->register('alice', self::EMAIL, 'longenough');
            self::fail('the vendor failure must surface to the caller unchanged');
        } catch (PDOException $e) {
            self::assertSame(22001, $e->getCode(), 'the SQLSTATE still rides the rethrow');
        }

        $errors = $recorder->recordsFor('error');
        self::assertCount(1, $errors, 'exactly one error line: the registration failure');
        self::assertStringContainsString('User registration failed', $errors[0]['message']);

        // POSITIVE arm: the identity is present, exactly.
        self::assertSame(
            'PDOException SQLSTATE[22001] driver_code=1406',
            $errors[0]['context']['error'] ?? null,
            'the recorded error leg is the scrubbed identity — class + SQLSTATE + driver errno',
        );
        self::assertSame(PDOException::class, $errors[0]['context']['exception'] ?? null);
        self::assertSame('22001', $errors[0]['context']['sqlstate'] ?? null);
        self::assertSame(1406, $errors[0]['context']['driver_code'] ?? null);
        self::assertSame('alice', $errors[0]['context']['username'] ?? null);

        // NEGATIVE arm (the mutation pin).
        self::assertScrubbed($errors[0]['context'], 'the register error context');
    }

    public function testTheScrubbedRegisterLineHoldsAsEmittedBytes(): void
    {
        // The same drive through a REAL handler writing to a scratch stream:
        // the shape must hold as bytes leaving the logger, past the formatter
        // that interpolates {error} — not only as the array a double received.
        $capture = (string) tempnam(sys_get_temp_dir(), 'phlix-hub-id011-emit-');
        $logger = new StructuredLogger('auth', [
            'handlers' => ['stream' => ['type' => 'stream', 'path' => $capture, 'level' => 'debug']],
            'processors' => [],
        ]);

        try {
            $repo = $this->driveRegister(static fn (): PDOException => self::truncationFailure());
            try {
                $this->manager($logger, $repo)->register('alice', self::EMAIL, 'longenough');
                self::fail('the vendor failure must surface to the caller unchanged');
            } catch (PDOException) {
                // expected
            }

            $log = (string) file_get_contents($capture);
            self::assertStringContainsString('User registration failed', $log);
            self::assertStringContainsString('SQLSTATE[22001]', $log, 'POSITIVE: SQLSTATE reached the stream');
            self::assertStringContainsString('PDOException', $log, 'POSITIVE: the class reached the stream');
            self::assertStringContainsString('driver_code=1406', $log);

            foreach (['SQL:', self::DIGEST, self::EMAIL] as $forbidden) {
                self::assertStringNotContainsString(
                    $forbidden,
                    $log,
                    'hub-identity-011: the emitted register line carries ' . $forbidden,
                );
            }
        } finally {
            unlink($capture);
        }
    }

    public function testAnUnmappedDuplicateStillFailsLoudAndIsStillScrubbed(): void
    {
        // The mapping arm must not widen: an index the hub has no model for is
        // a server fault, and it reaches the caller untouched — but the log
        // line about it is scrubbed the same way.
        $recorder = new RecordingStructuredLogger();
        $repo = $this->driveRegister(static fn (): PDOException => self::unmappedDuplicateFailure());

        try {
            $this->manager($recorder, $repo)->register('alice', self::EMAIL, 'longenough');
            self::fail('an unmodelled duplicate must not be laundered into a client answer');
        } catch (PDOException $e) {
            self::assertStringContainsString('uk_users_display_name', $e->getMessage());
        }

        $errors = $recorder->recordsFor('error');
        self::assertCount(1, $errors);
        self::assertSame(
            'PDOException SQLSTATE[23000] driver_code=1062',
            $errors[0]['context']['error'] ?? null,
        );
        self::assertScrubbed($errors[0]['context'], 'the unmapped-duplicate context');
    }

    public function testRollbackSecondaryOnTheAdminMutationPathIsScrubbed(): void
    {
        // UserRepository takes no injected logger — it speaks through
        // LoggerFactory::get(LogChannels::AUTH) — so this is the one sink that
        // can only be judged on the real channel.
        $this->startLoggerCapture();
        LoggerFactory::get(LogChannels::AUTH);

        $secondary = self::truncationFailure();
        $original = new RuntimeException('db down');

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);
        $db->method('rollBackTrans')->willThrowException($secondary);

        try {
            try {
                (new UserRepository($db))->mutateRemovingAdmin('u-1', static function () use ($original): void {
                    throw $original;
                });
                self::fail('the original persist failure must survive the throwing rollback');
            } catch (RuntimeException $e) {
                self::assertSame($original, $e, 'the ORIGINAL failure surfaces, not the secondary');
            }

            $capture = $this->capturedLoggerOutput();
        } finally {
            $this->stopLoggerCapture();
        }

        self::assertStringContainsString('roll back of a failed', $capture);
        self::assertStringContainsString(
            'SQLSTATE[22001]',
            $capture,
            'POSITIVE: the secondary still announces its SQLSTATE on the AUTH channel',
        );
        self::assertStringContainsString('PDOException', $capture);
        foreach (['SQL:', self::DIGEST, self::EMAIL] as $forbidden) {
            self::assertStringNotContainsString(
                $forbidden,
                $capture,
                'hub-identity-011: the rollback-secondary line carries ' . $forbidden,
            );
        }
    }

    public function testUserCreateCommandStopsPrintingTheStatementToStdout(): void
    {
        // The fourth sink is operator stdout — shell history, CI artefacts,
        // whatever is attached to stderr. Same law, same shape.
        $repo = $this->createMock(UserRepository::class);
        $repo->method('usernameExists')->willReturn(false);
        $repo->method('emailExists')->willReturn(false);
        $repo->method('create')->willThrowException(self::truncationFailure());

        $application = new Application();
        $application->add(new UserCreateCommand(static fn (): UserRepository => $repo));
        $tester = new CommandTester($application->find('user:create'));

        $exit = $tester->execute(
            ['username' => 'alice', '--email' => self::EMAIL, '--password' => 'longenough'],
            ['decorated' => false],
        );

        self::assertSame(Command::FAILURE, $exit);
        $display = $tester->getDisplay();

        self::assertStringContainsString(
            'User creation failed: PDOException SQLSTATE[22001] driver_code=1406',
            $display,
            'POSITIVE: stdout keeps the identity an operator can act on',
        );
        foreach (['SQL:', self::DIGEST, self::EMAIL] as $forbidden) {
            self::assertStringNotContainsString(
                $forbidden,
                $display,
                'hub-identity-011: user:create printed ' . $forbidden . ' to stdout',
            );
        }
    }

    public function testUserCreateCommandKeepsAStatementFreeDiagnoseVerbatim(): void
    {
        // The other half of describe(): a failure with no echoed statement is
        // NOT rewritten. 'db down' is the operator diagnostic, and scrubbing it
        // away would trade a leak for an outage nobody can debug.
        $repo = $this->createMock(UserRepository::class);
        $repo->method('usernameExists')->willReturn(false);
        $repo->method('emailExists')->willReturn(false);
        $repo->method('create')->willThrowException(new RuntimeException('db down'));

        $application = new Application();
        $application->add(new UserCreateCommand(static fn (): UserRepository => $repo));
        $tester = new CommandTester($application->find('user:create'));

        $exit = $tester->execute(
            ['username' => 'alice', '--email' => self::EMAIL, '--password' => 'longenough'],
            ['decorated' => false],
        );

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('User creation failed: db down', $tester->getDisplay());
    }

    public function testDescribeIsIdentityOnlyAndNeverEatsAStatementFreeMessage(): void
    {
        // The seam itself, pinned as a pure function, so a caller that reaches
        // for describe() directly (a future sink) has its contract here too.
        self::assertSame(
            'PDOException SQLSTATE[22001] driver_code=1406',
            CredentialWriteError::describe(self::truncationFailure()),
        );
        self::assertSame('db down', CredentialWriteError::describe(new RuntimeException('db down')));

        // A message that merely MENTIONS the marker inside driver text still
        // loses everything from the marker onward — the marker is the statement
        // boundary by construction, and a partial read is a leak.
        self::assertSame(
            'PDOException',
            CredentialWriteError::describe(new PDOException('SQL: SELECT 1', 0)),
        );

        $context = CredentialWriteError::logContext(self::truncationFailure(), ['user_id' => 'u-1']);
        self::assertScrubbed($context, 'logContext() output');
        self::assertSame('u-1', $context['user_id'], 'caller legs survive the merge');

        // A caller cannot re-arm the leak by handing back its own raw message:
        // the identity legs are on the LEFT of the merge.
        $hostile = CredentialWriteError::logContext(self::truncationFailure(), ['error' => 'kept']);
        self::assertSame('PDOException SQLSTATE[22001] driver_code=1406', $hostile['error']);
    }

    public function testTheTypedExceptionCarriesNoStatementEither(): void
    {
        // The mapping arm's own output is a sink surface too: it travels to
        // whoever catches it, so it names the FIELD and never the statement.
        $dupe = new PDOException(
            'SQL:UPDATE users SET email = \'' . self::EMAIL . '\' WHERE id = \'u-1\''
            . " #23000: SQLSTATE[23000]: Integrity constraint violation: 1062"
            . " Duplicate entry '" . self::EMAIL . "' for key 'users.uk_users_email'",
            23000,
        );

        self::assertSame('email', CredentialWriteError::duplicateRegistrationKey($dupe));
        self::assertStringNotContainsString('SQL:', CredentialWriteError::describe($dupe));
    }
}
