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
use Phlix\Hub\Auth\DuplicateUserFieldException;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Http\Controllers\AdminUserController;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use Workerman\MySQL\Connection;

/**
 * `UserRepository::update()` gains the duplicate-key mapping `register()`
 * already had, and the admin update surface answers it as a 409 (finding
 * hub-identity-011, step phlix-hub__identity::S-identity-011).
 *
 * ## The gap
 *
 * `register()` knew that its read-before-write probes are TOCTOU by nature and
 * that the UNIQUE indexes are the real arbiters, so a signup that loses the
 * race was mapped onto the same 400 its probe would have produced. `update()`
 * had no equivalent arm: a username/email collision the pre-check could not
 * see (another transaction commits between the probe and the UPDATE) escaped
 * as the vendor `PDOException` and surfaced as an unmapped 500 — one
 * error-handling layer away from the log exposure the sibling step scrubs,
 * because that vendor message IS the fully interpolated statement.
 *
 * ## What each arm pins
 *
 *  1. MAPPED — a 23000 naming `uk_users_username` / `uk_users_email` becomes a
 *     {@see DuplicateUserFieldException} carrying only the field name. The
 *     exception's own message must hold no statement: it travels to whoever
 *     catches it, so it is a sink surface too.
 *  2. NOT MAPPED — a 23000 on an index the hub has no model for, and any other
 *     code, rethrow the vendor exception UNTOUCHED. Refusing to guess is what
 *     keeps an unmodelled state from being laundered into a client answer.
 *  3. THE WIRE — the controller's race arm answers 409 in the probe's own
 *     frame: registered `validation_failed` code, `field_errors` byte-ident to
 *     what the probe would have said. Only the status moves (a collision the
 *     index arbitrated is a conflict with current state, not a malformed
 *     request — SH-078's law for this surface), and no new wire code is minted
 *     because the registry has none for a taken user field and a new one is
 *     owner-gated.
 *  4. NO PARTIAL WRITE — the race arm writes nothing, so the audit leg must
 *     not fire.
 *
 * @package Phlix\Hub\Tests\Unit\Auth
 */
final class UserRepositoryDuplicateKeyMappingTest extends TestCase
{
    private const TARGET_ID = 'u-target';
    private const OTHER_ID = 'u-other';
    private const TAKEN_EMAIL = 'taken@example.com';
    private const DIGEST = '$argon2id$v=19$m=65536,t=4,p=1$c2FsdA$ZGlnZXN0VmFsdWU';

    /** @var list<string> SQL the fake connection was asked to run. */
    private array $queries = [];

    /** @return array<string, mixed> */
    private function targetRow(): array
    {
        return [
            'id' => self::TARGET_ID,
            'username' => 'me',
            'email' => 'me@example.com',
            'password_hash' => self::DIGEST,
            'is_admin' => 0,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ];
    }

    /**
     * The vendor re-wrap for a lost UNIQUE race on an UPDATE: interpolated
     * statement (new digest + new email inlined) first, driver text after,
     * SQLSTATE cast into the code — byte-for-byte the shape
     * `Workerman\MySQL\Connection::execute()` builds.
     */
    private static function duplicateKeyViolation(string $index): PDOException
    {
        return new PDOException(
            'SQL:UPDATE users SET email = \'' . self::TAKEN_EMAIL . '\','
            . ' password_hash = \'' . self::DIGEST . '\' WHERE id = \'' . self::TARGET_ID . '\''
            . " #23000: SQLSTATE[23000]: Integrity constraint violation: 1062"
            . " Duplicate entry '" . self::TAKEN_EMAIL . "' for key 'users." . $index . "'",
            23000,
        );
    }

    /**
     * A fake connection that lets every read through and dies on the UPDATE
     * with `$failure`.
     */
    private function dbThrowingOnUpdate(Throwable $failure): Connection
    {
        $this->queries = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param array<string, mixed>|null $params */
            function (string $sql, mixed $params = null) use ($failure): array {
                $this->queries[] = $sql;

                if (str_starts_with($sql, 'UPDATE users SET')) {
                    throw $failure;
                }
                if (str_contains($sql, 'WHERE id = :id')) {
                    return [$this->targetRow()];
                }
                // The read-before-write probes: both CLEAR, which is what makes
                // this a race rather than a probe catch.
                return [];
            },
        );

        return $db;
    }

    public function testUpdateEmailCollisionMapsToTheTypedDuplicate(): void
    {
        $repo = new UserRepository($this->dbThrowingOnUpdate(self::duplicateKeyViolation('uk_users_email')));

        try {
            $repo->update(self::TARGET_ID, ['email' => self::TAKEN_EMAIL]);
            self::fail('a lost UNIQUE race must not escape as the vendor exception');
        } catch (DuplicateUserFieldException $e) {
            self::assertSame('email', $e->field);
            self::assertSame('Email already registered', $e->getMessage());
        }
    }

    public function testUpdateUsernameCollisionMapsToTheTypedDuplicate(): void
    {
        $repo = new UserRepository($this->dbThrowingOnUpdate(self::duplicateKeyViolation('uk_users_username')));

        try {
            $repo->update(self::TARGET_ID, ['username' => 'someone_elses_handle']);
            self::fail('a lost UNIQUE race must not escape as the vendor exception');
        } catch (DuplicateUserFieldException $e) {
            self::assertSame('username', $e->field);
            self::assertSame('Username already taken', $e->getMessage());
        }
    }

    public function testTheTypedExceptionCarriesNoStatementNoDigestNoEmail(): void
    {
        // The mapped exception is itself a sink surface: whatever catches it may
        // print or log getMessage(), so the statement must be gone AT THE MAP.
        $repo = new UserRepository($this->dbThrowingOnUpdate(self::duplicateKeyViolation('uk_users_email')));

        try {
            $repo->update(self::TARGET_ID, ['email' => self::TAKEN_EMAIL]);
            self::fail('expected the mapped duplicate');
        } catch (DuplicateUserFieldException $e) {
            foreach (['SQL:', self::DIGEST, self::TAKEN_EMAIL, 'UPDATE users'] as $forbidden) {
                self::assertStringNotContainsString(
                    $forbidden,
                    $e->getMessage(),
                    'hub-identity-011: the typed duplicate leaked ' . $forbidden . ' into its message',
                );
            }
        }
    }

    public function testAnUnmodelledIndexOnTheSameSqlstateRethrowsUntouched(): void
    {
        // The mapping arm must not widen: a 23000 the hub cannot name is a
        // server fault, and it fails loud rather than becoming a client answer.
        $failure = self::duplicateKeyViolation('uk_users_display_name');
        $repo = new UserRepository($this->dbThrowingOnUpdate($failure));

        try {
            $repo->update(self::TARGET_ID, ['email' => self::TAKEN_EMAIL]);
            self::fail('an unmodelled duplicate must not be mapped');
        } catch (DuplicateUserFieldException) {
            self::fail('an unmodelled duplicate must not surface as the typed duplicate');
        } catch (Throwable $e) {
            self::assertInstanceOf(PDOException::class, $e, 'the vendor exception class survives the rethrow');
            self::assertSame($failure, $e, 'the vendor exception survives untouched');
        }
    }

    public function testANonIntegrityFailureRethrowsUntouched(): void
    {
        $failure = new PDOException(
            'SQL:UPDATE users SET email = \'' . self::TAKEN_EMAIL . '\' WHERE id = \'' . self::TARGET_ID . '\''
            . ' #40001: SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock',
            40001,
        );
        $repo = new UserRepository($this->dbThrowingOnUpdate($failure));

        try {
            $repo->update(self::TARGET_ID, ['email' => self::TAKEN_EMAIL]);
            self::fail('a deadlock is not a duplicate');
        } catch (DuplicateUserFieldException $e) {
            self::fail('a deadlock must not be mapped onto the duplicate arm');
        } catch (Throwable $e) {
            self::assertInstanceOf(PDOException::class, $e, 'a deadlock keeps its own exception class');
            self::assertSame($failure, $e);
        }
    }

    public function testANonPdoFailureRethrowsUntouched(): void
    {
        $failure = new RuntimeException('db down');
        $repo = new UserRepository($this->dbThrowingOnUpdate($failure));

        try {
            $repo->update(self::TARGET_ID, ['email' => self::TAKEN_EMAIL]);
            self::fail('expected the original failure');
        } catch (RuntimeException $e) {
            self::assertSame($failure, $e);
            self::assertSame('db down', $e->getMessage());
        }
    }

    public function testTheNoOpArmStillIssuesNoQueryAndMapsNothing(): void
    {
        // The pre-existing no-recognised-key contract: no statement, so no
        // collision, so nothing to map.
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');

        (new UserRepository($db))->update(self::TARGET_ID, ['nickname' => 'ignored']);
    }

    // ── The wire arm ────────────────────────────────────────────────────────

    /** @param array<string, mixed> $body */
    private function putRequest(array $body): Request
    {
        $request = new Request();
        $request->method = 'PUT';
        $request->path = '/api/v1/admin/users/' . self::TARGET_ID;
        $request->userId = 'admin-1';
        $request->body = $body;

        return $request;
    }

    /**
     * The controller under test, wired over a connection that dies on the
     * UPDATE with `$failure` (so the probes pass and the index arbitrates).
     */
    private function controllerOver(Throwable $failure): AdminUserController
    {
        /** @var AuditLogger&MockObject $audit */
        $audit = $this->createMock(AuditLogger::class);
        // The race arm writes nothing, so the mutation audit leg must not fire.
        $audit->expects(self::never())->method('logAdminAction');

        return new AdminUserController(
            new UserRepository($this->dbThrowingOnUpdate($failure)),
            $audit,
            $this->createMock(AuthManager::class),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function bodyOf(Response $response): array
    {
        $payload = json_decode((string) $response->body, true);
        self::assertIsArray($payload);
        /** @var array<string, mixed> $payload */
        return $payload;
    }

    public function testAdminUpdateAnswersTheLostRaceAsAMappedConflict(): void
    {
        $controller = $this->controllerOver(self::duplicateKeyViolation('uk_users_email'));

        $response = $controller->update($this->putRequest(['email' => self::TAKEN_EMAIL]), ['id' => self::TARGET_ID]);

        self::assertSame(409, $response->statusCode, 'a collision the INDEX arbitrated is a conflict');

        $payload = self::bodyOf($response);
        self::assertSame('validation_failed', $payload['code'] ?? null, 'a registered code, not a new one');
        self::assertSame('Validation failed', $payload['error'] ?? null);

        $fieldErrors = $payload['field_errors'] ?? null;
        self::assertIsArray($fieldErrors);
        self::assertSame(
            ['email'],
            array_keys($fieldErrors),
            'the frame names the field the index rejected, and only that field',
        );
        self::assertSame('This email is already registered', $fieldErrors['email']);

        // The wire is the leak-free surface it always was — and the statement
        // must not have smuggled itself into the human legs either.
        foreach (['SQL:', self::DIGEST, self::TAKEN_EMAIL, 'UPDATE users'] as $forbidden) {
            self::assertStringNotContainsString(
                $forbidden,
                (string) $response->body,
                'hub-identity-011: the 409 body carries ' . $forbidden,
            );
        }
    }

    public function testTheRaceFrameIsTheProbesOwnFrameAtOneDifferentStatus(): void
    {
        // Byte-identity law: the shared client parses ONE shape for a taken
        // value, whichever arm discovered it. Only the status moves.
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql): array {
                if (str_contains($sql, 'WHERE email = :email')) {
                    // The probe CATCHES it this time: same collision, read side.
                    // array_merge, not `+`: the override has to WIN.
                    return [array_merge($this->targetRow(), ['id' => self::OTHER_ID, 'email' => self::TAKEN_EMAIL])];
                }
                if (str_contains($sql, 'WHERE id = :id')) {
                    return [$this->targetRow()];
                }
                return [];
            },
        );

        /** @var AuditLogger&MockObject $audit */
        $audit = $this->createMock(AuditLogger::class);
        $probeController = new AdminUserController(
            new UserRepository($db),
            $audit,
            $this->createMock(AuthManager::class),
        );

        $probe = $probeController->update(
            $this->putRequest(['email' => self::TAKEN_EMAIL]),
            ['id' => self::TARGET_ID],
        );

        self::assertSame(400, $probe->statusCode, 'the probe arm keeps its 400');

        $race = $this->controllerOver(self::duplicateKeyViolation('uk_users_email'))
            ->update($this->putRequest(['email' => self::TAKEN_EMAIL]), ['id' => self::TARGET_ID]);

        self::assertSame(409, $race->statusCode);

        $probeBody = self::bodyOf($probe);
        $raceBody = self::bodyOf($race);
        unset($probeBody['field_errors'], $raceBody['field_errors']);
        self::assertSame($probeBody, $raceBody, 'every leg but field_errors is the same envelope');
        self::assertSame(
            self::bodyOf($probe)['field_errors'] ?? null,
            self::bodyOf($race)['field_errors'] ?? null,
            'the per-field copy is byte-ident between the probe arm and the race arm',
        );
    }

    public function testTheRaceArmLeavesNothingForTheAuditTrail(): void
    {
        // Covered by the never() on logAdminAction in controllerOver(); this
        // test states the law where a reader looks for it and proves the drive
        // actually reached the UPDATE (so the never() is not vacuous).
        $failure = self::duplicateKeyViolation('uk_users_username');
        $controller = $this->controllerOver($failure);

        $response = $controller->update(
            $this->putRequest(['username' => 'someone_elses_handle']),
            ['id' => self::TARGET_ID],
        );

        self::assertSame(409, $response->statusCode);
        self::assertStringContainsString('UPDATE users SET username', implode("\n", $this->queries));
    }
}
