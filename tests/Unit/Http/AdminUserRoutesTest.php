<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http;

use Phlix\Hub\Auth\AuthManager;
use Phlix\Hub\Auth\JwtHandler;
use Phlix\Hub\Auth\TokenSessionRepository;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\RateLimit\RateLimiter;
use Phlix\Hub\Http\Controllers\AdminUserController;
use Phlix\Hub\Http\Middleware\AdminMiddleware;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;
use Phlix\Hub\Http\Router;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * Contract tests for the shared-admin-console user routes wired by
 * {@see \Phlix\Hub\Application::registerAdminUserRoutes()}.
 *
 * These verify the `/api/v1/admin/users*` paths the redesigned `@phlix/ui`
 * `AdminUsersApi` calls dispatch to the right {@see AdminUserController}
 * method, are gated `[auth, admin]` (401 with no user, 403 for a non-admin,
 * 200/201 for an admin), and return the exact envelopes the shared client
 * unwraps. The routes are registered onto a fresh {@see Router} with the same
 * group/middleware shape Application uses, exercising the *real*
 * {@see AdminMiddleware}, {@see AdminUserController} and {@see UserRepository}
 * over a mocked {@see Connection} whose `query()` answers each repo call by SQL
 * fragment.
 *
 * The admin gate is driven by a *separate* mocked UserRepository (its
 * `findAdminById()` is stubbed via {@see self::asAdmin()}); the controller's
 * own repository is real, so the mocked Connection only ever sees the
 * controller's queries.
 *
 * @package Phlix\Hub\Tests\Unit\Http
 */
final class AdminUserRoutesTest extends TestCase
{
    /** @var UserRepository&\PHPUnit\Framework\MockObject\MockObject */
    private UserRepository $gateUsers;

    /** @var AuditLogger&\PHPUnit\Framework\MockObject\MockObject */
    private AuditLogger $audit;

    private AdminMiddleware $admin;

    /** @var callable(Request): ?Response */
    private $auth;

    /** @var list<string> SQL strings the mocked Connection saw this test. */
    private array $queries = [];

    /** @var list<array{sql: string, params: mixed}> every query with its binds. */
    private array $calls = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->gateUsers = $this->createMock(UserRepository::class);
        $this->audit = $this->createMock(AuditLogger::class);
        $this->admin = new AdminMiddleware($this->gateUsers, $this->audit);

        // Stand-in for AuthMiddleware: copy `X-Test-User` into Request::$userId
        // so the admin gate downstream sees the same populated field it would
        // in production. Keeps the test focused on the admin gate + path
        // mapping + controller envelope.
        $this->auth = static function (Request $request): ?Response {
            $header = $request->getHeader('X-Test-User');
            if ($header !== null && $header !== '') {
                $request->userId = $header;
            }
            return null;
        };
    }

    /**
     * Build a fresh Router with the admin-users group wired exactly the way
     * {@see \Phlix\Hub\Application::registerAdminUserRoutes()} does, over a
     * controller backed by a real UserRepository on the given Connection.
     *
     * S-edge-015: the controller also carries a REAL AuthManager whose
     * session-family store is a real TokenSessionRepository over the SAME
     * recording Connection — so the account-wide `admin_reset` cut the
     * reset door must fire lands in {@see self::$calls} as observable SQL
     * plus binds, exactly like the repository's own writes.
     */
    private function buildRouter(Connection $db): Router
    {
        $authManager = new AuthManager(
            new UserRepository($db),
            new JwtHandler('an-extra-long-test-secret-with-32-bytes-min'),
            $this->createMock(AuditLogger::class),
            $this->createMock(StructuredLogger::class),
            new RateLimiter(windowSeconds: 900, maxAttempts: 5, cap: 1000),
            tokenSessions: new TokenSessionRepository($db),
        );
        $controller = new AdminUserController(new UserRepository($db), $this->audit, $authManager);
        $auth = $this->auth;
        $admin = $this->admin;

        $router = new Router();
        $router->group('/api/v1/admin/users', static function (Router $r) use ($controller): void {
            $r->get('', static fn (Request $req): Response => $controller->list($req));
            $r->post('', static fn (Request $req): Response => $controller->create($req));
            $r->get('/{id}', static function (Request $req, array $params) use ($controller): Response {
                /** @var array<string, string> $p */
                $p = $params;
                return $controller->get($req, $p);
            });
            $r->put('/{id}', static function (Request $req, array $params) use ($controller): Response {
                /** @var array<string, string> $p */
                $p = $params;
                return $controller->update($req, $p);
            });
            $r->delete('/{id}', static function (Request $req, array $params) use ($controller): Response {
                /** @var array<string, string> $p */
                $p = $params;
                return $controller->delete($req, $p);
            });
            $r->post('/{id}/set-admin', static function (Request $req, array $params) use ($controller): Response {
                /** @var array<string, string> $p */
                $p = $params;
                return $controller->setAdmin($req, $p);
            });
            $r->post('/{id}/reset-password', static function (Request $req, array $params) use ($controller): Response {
                /** @var array<string, string> $p */
                $p = $params;
                return $controller->resetPassword($req, $p);
            });
            $r->get('/{id}/profiles', static function (Request $req, array $params) use ($controller): Response {
                /** @var array<string, string> $p */
                $p = $params;
                return $controller->listProfiles($req, $p);
            });
        }, [$auth, $admin]);

        return $router;
    }

    /**
     * A Connection mock whose `query()` answers the controller's SQL by
     * fragment. Finder results come from `$opts`; mutating queries
     * (INSERT/UPDATE/DELETE) return true. Every SQL string is recorded in
     * {@see self::$queries} so tests can assert (e.g.) that a set-admin
     * UPDATE was issued.
     *
     * @param array{
     *     findAll?: list<array<string, mixed>>,
     *     findById?: array<string, mixed>|null,
     *     findByUsername?: array<string, mixed>|null,
     *     findByEmail?: array<string, mixed>|null,
     *     emailExists?: bool,
     *     usernameExists?: bool,
     *     adminCount?: int,
     *     lockAdminIds?: list<string>
     * } $opts
     */
    private function makeDb(array $opts = []): Connection
    {
        $this->queries = [];
        $this->calls = [];
        $db = $this->createMock(Connection::class);
        // NB: Workerman\MySQL\Connection::query()'s second arg defaults to
        // null, and PHPUnit forwards that resolved default to the callback for
        // single-arg repo calls (findAll/countAdmins) — so accept null here.
        $db->method('query')->willReturnCallback(
            function (string $sql, mixed $params = null) use ($opts): array|bool {
                $this->queries[] = $sql;
                $this->calls[] = ['sql' => $sql, 'params' => $params];

                // S-hub-identity-07: the locked admin-set read of the guarded
                // repository primitives; served from lockAdminIds so the
                // last-admin decision is made on the same row set the test
                // intends (the FOR UPDATE lock is a read here — the recorder
                // already serialises through single-threaded dispatch).
                if (str_contains($sql, 'FOR UPDATE')) {
                    return array_map(
                        static fn (string $adminId): array => ['id' => $adminId],
                        $opts['lockAdminIds'] ?? []
                    );
                }
                if (str_contains($sql, 'COUNT(*) AS c')) {
                    return [['c' => $opts['adminCount'] ?? 2]];
                }
                if (str_contains($sql, 'SELECT 1 FROM users WHERE email')) {
                    return ($opts['emailExists'] ?? false) ? [['1' => 1]] : [];
                }
                if (str_contains($sql, 'SELECT 1 FROM users WHERE username')) {
                    return ($opts['usernameExists'] ?? false) ? [['1' => 1]] : [];
                }
                if (str_contains($sql, 'SELECT id, username, email, password_hash')) {
                    // Full-row UserRepository finder projection (M31).
                    if (str_contains($sql, 'WHERE username')) {
                        $row = $opts['findByUsername'] ?? null;
                        return $row === null ? [] : [$row];
                    }
                    if (str_contains($sql, 'WHERE email')) {
                        $row = $opts['findByEmail'] ?? null;
                        return $row === null ? [] : [$row];
                    }
                    $row = $opts['findById'] ?? null;
                    return $row === null ? [] : [$row];
                }
                if (str_contains($sql, 'SELECT id, username, email')) {
                    return $opts['findAll'] ?? [];
                }
                // INSERT / UPDATE / DELETE.
                return true;
            },
        );
        return $db;
    }

    /** A Connection mock that must never be queried (gate / pure-validation paths). */
    private function neverDb(): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('query');
        return $db;
    }

    /** Configure the gate's mocked repo so `$userId` is (not) an admin. */
    private function asAdmin(string $userId, bool $isAdmin): void
    {
        $this->gateUsers->method('findAdminById')
            ->willReturn($isAdmin ? ['id' => $userId, 'is_admin' => 1] : null);
    }

    /**
     * Build a request, optionally authenticated as a given user id.
     *
     * @param array<string, mixed> $body
     */
    private function request(string $method, string $path, ?string $userId = null, array $body = []): Request
    {
        $req = new Request();
        $req->method = $method;
        $req->path = $path;
        $req->body = $body;
        if ($userId !== null) {
            $req->headers['X-TEST-USER'] = $userId;
        }
        return $req;
    }

    /**
     * Decode a JSON response body to an array (fails the test if it is not).
     *
     * @return array<string, mixed>
     */
    private function decode(Response $res): array
    {
        $payload = json_decode((string) $res->body, true);
        self::assertIsArray($payload);
        /** @var array<string, mixed> $payload */
        return $payload;
    }

    /** Whether any recorded query contained the given fragment. */
    private function queriedFragment(string $fragment): bool
    {
        foreach ($this->queries as $sql) {
            if (str_contains($sql, $fragment)) {
                return true;
            }
        }
        return false;
    }

    // ── Auth gate ────────────────────────────────────────────────────────────

    public function testListRequires401WhenUnauthenticated(): void
    {
        $router = $this->buildRouter($this->neverDb());
        $res = $router->dispatch($this->request('GET', '/api/v1/admin/users'));
        self::assertSame(401, $res->statusCode);
    }

    public function testListRequires403WhenNotAdmin(): void
    {
        $this->asAdmin('u-plain', false);
        $router = $this->buildRouter($this->neverDb());
        $res = $router->dispatch($this->request('GET', '/api/v1/admin/users', 'u-plain'));
        self::assertSame(403, $res->statusCode);
    }

    public function testCreateRequires401WhenUnauthenticated(): void
    {
        $router = $this->buildRouter($this->neverDb());
        $res = $router->dispatch($this->request('POST', '/api/v1/admin/users', null, [
            'username' => 'newbie',
            'email'    => 'new@example.com',
            'password' => 'password123',
        ]));
        self::assertSame(401, $res->statusCode);
    }

    public function testProfilesRequires403WhenNotAdmin(): void
    {
        $this->asAdmin('u-plain', false);
        $router = $this->buildRouter($this->neverDb());
        $res = $router->dispatch($this->request('GET', '/api/v1/admin/users/u-1/profiles', 'u-plain'));
        self::assertSame(403, $res->statusCode);
    }

    // ── list ───────────────────────────────────────────────────────────────────

    public function testListReturnsPublicUsersForAdmin(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['findAll' => [
            [
                'id'            => 'u-1',
                'username'      => 'alice',
                'email'         => 'alice@example.com',
                'is_admin'      => '1',
                'password_hash' => 'secret-should-not-leak',
                'created_at'    => '2026-01-01 00:00:00',
                'updated_at'    => '2026-01-02 00:00:00',
            ],
            [
                'id'         => 'u-2',
                'username'   => 'bob',
                'email'      => 'bob@example.com',
                'is_admin'   => 0,
                'created_at' => '2026-02-01 00:00:00',
                'updated_at' => '2026-02-01 00:00:00',
            ],
        ]]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('GET', '/api/v1/admin/users', 'admin-1'));
        self::assertSame(200, $res->statusCode);

        $payload = $this->decode($res);
        self::assertArrayHasKey('users', $payload);
        $users = $payload['users'];
        self::assertIsArray($users);
        self::assertCount(2, $users);

        $first = $users[0];
        self::assertIsArray($first);
        self::assertSame('u-1', $first['id']);
        self::assertSame('alice', $first['username']);
        self::assertSame(1, $first['is_admin']); // coerced from the '1' string
        self::assertArrayNotHasKey('password_hash', $first); // whitelist must strip it
        self::assertArrayHasKey('created_at', $first);
        self::assertArrayHasKey('updated_at', $first);

        $second = $users[1];
        self::assertIsArray($second);
        self::assertSame(0, $second['is_admin']);
    }

    // ── get ────────────────────────────────────────────────────────────────────

    public function testGetReturnsSingleUserForAdmin(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['findById' => [
            'id'            => 'u-9',
            'username'      => 'carol',
            'email'         => 'carol@example.com',
            'is_admin'      => 1,
            'password_hash' => 'nope',
            'created_at'    => '2026-03-01 00:00:00',
            'updated_at'    => '2026-03-01 00:00:00',
        ]]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('GET', '/api/v1/admin/users/u-9', 'admin-1'));
        self::assertSame(200, $res->statusCode);

        $payload = $this->decode($res);
        self::assertArrayHasKey('user', $payload);
        $user = $payload['user'];
        self::assertIsArray($user);
        self::assertSame('u-9', $user['id']);
        self::assertSame('carol', $user['username']);
        self::assertSame(1, $user['is_admin']);
        self::assertArrayNotHasKey('password_hash', $user);
    }

    public function testGetReturns404ForMissingUser(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['findById' => null]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('GET', '/api/v1/admin/users/ghost', 'admin-1'));
        self::assertSame(404, $res->statusCode);

        $payload = $this->decode($res);
        self::assertSame('user_not_found', $payload['code'] ?? null);
    }

    public function testGetCoercesNonStringColumnValues(): void
    {
        // Exercises the driver-type-variance coercions in publicUser():
        // an int id -> string, a bool is_admin -> 0|1, a non-scalar -> ''.
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['findById' => [
            'id'         => 42,
            'username'   => 'dave',
            'email'      => 'dave@example.com',
            'is_admin'   => true,
            'created_at' => ['weird'],
            'updated_at' => '2026-04-01 00:00:00',
        ]]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('GET', '/api/v1/admin/users/42', 'admin-1'));
        self::assertSame(200, $res->statusCode);

        $payload = $this->decode($res);
        $user = $payload['user'];
        self::assertIsArray($user);
        self::assertSame('42', $user['id']);       // int -> string
        self::assertSame(1, $user['is_admin']);    // bool -> 1
        self::assertSame('', $user['created_at']); // non-scalar -> ''
    }

    // ── create ───────────────────────────────────────────────────────────────────

    public function testCreateRejectsShortUsername(): void
    {
        $this->asAdmin('admin-1', true);
        $router = $this->buildRouter($this->neverDb());

        $res = $router->dispatch($this->request('POST', '/api/v1/admin/users', 'admin-1', [
            'username' => 'ab',
            'email'    => 'ab@example.com',
            'password' => 'password123',
        ]));
        self::assertSame(400, $res->statusCode);

        $payload = $this->decode($res);
        self::assertArrayHasKey('field_errors', $payload);
        $fieldErrors = $payload['field_errors'];
        self::assertIsArray($fieldErrors);
        self::assertArrayHasKey('username', $fieldErrors);
    }

    public function testCreateRejectsNonAlphanumericUsername(): void
    {
        $this->asAdmin('admin-1', true);
        $router = $this->buildRouter($this->neverDb());

        $res = $router->dispatch($this->request('POST', '/api/v1/admin/users', 'admin-1', [
            'username' => 'bad name!',
            'email'    => 'bad@example.com',
            'password' => 'password123',
        ]));
        self::assertSame(400, $res->statusCode);
        $payload = $this->decode($res);
        self::assertSame('validation_failed', $payload['code'] ?? null);
    }

    public function testCreateRejectsInvalidEmail(): void
    {
        $this->asAdmin('admin-1', true);
        $router = $this->buildRouter($this->neverDb());

        $res = $router->dispatch($this->request('POST', '/api/v1/admin/users', 'admin-1', [
            'username' => 'validname',
            'email'    => 'not-an-email',
            'password' => 'password123',
        ]));
        self::assertSame(400, $res->statusCode);
        $payload = $this->decode($res);
        $fieldErrors = $payload['field_errors'] ?? null;
        self::assertIsArray($fieldErrors);
        self::assertArrayHasKey('email', $fieldErrors);
    }

    public function testCreateRejectsShortPassword(): void
    {
        $this->asAdmin('admin-1', true);
        $router = $this->buildRouter($this->neverDb());

        $res = $router->dispatch($this->request('POST', '/api/v1/admin/users', 'admin-1', [
            'username' => 'validname',
            'email'    => 'valid@example.com',
            'password' => 'short',
        ]));
        self::assertSame(400, $res->statusCode);
        $payload = $this->decode($res);
        $fieldErrors = $payload['field_errors'] ?? null;
        self::assertIsArray($fieldErrors);
        self::assertArrayHasKey('password', $fieldErrors);
    }

    public function testCreateRejectsDuplicateEmail(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['emailExists' => true]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('POST', '/api/v1/admin/users', 'admin-1', [
            'username' => 'validname',
            'email'    => 'taken@example.com',
            'password' => 'password123',
        ]));
        self::assertSame(400, $res->statusCode);
        $payload = $this->decode($res);
        $fieldErrors = $payload['field_errors'] ?? null;
        self::assertIsArray($fieldErrors);
        self::assertArrayHasKey('email', $fieldErrors);
    }

    public function testCreateRejectsDuplicateUsername(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['emailExists' => false, 'usernameExists' => true]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('POST', '/api/v1/admin/users', 'admin-1', [
            'username' => 'taken',
            'email'    => 'fresh@example.com',
            'password' => 'password123',
        ]));
        self::assertSame(400, $res->statusCode);
        $payload = $this->decode($res);
        $fieldErrors = $payload['field_errors'] ?? null;
        self::assertIsArray($fieldErrors);
        self::assertArrayHasKey('username', $fieldErrors);
    }

    public function testCreateSucceedsAsPlainUser(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['emailExists' => false, 'usernameExists' => false]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('POST', '/api/v1/admin/users', 'admin-1', [
            'username' => 'freshuser',
            'email'    => 'fresh@example.com',
            'password' => 'password123',
            'is_admin' => false,
        ]));
        self::assertSame(201, $res->statusCode);

        $payload = $this->decode($res);
        self::assertArrayHasKey('user_id', $payload);
        self::assertIsString($payload['user_id']);
        self::assertNotSame('', $payload['user_id']);
        self::assertArrayHasKey('message', $payload);

        self::assertTrue($this->queriedFragment('INSERT INTO users'));
        self::assertFalse($this->queriedFragment('is_admin = :flag')); // not promoted
    }

    public function testCreateSucceedsAndPromotesWhenAdminRequested(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['emailExists' => false, 'usernameExists' => false]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('POST', '/api/v1/admin/users', 'admin-1', [
            'username' => 'adminuser',
            'email'    => 'adminuser@example.com',
            'password' => 'password123',
            'is_admin' => true,
        ]));
        self::assertSame(201, $res->statusCode);

        self::assertTrue($this->queriedFragment('INSERT INTO users'));
        self::assertTrue($this->queriedFragment('is_admin = :flag')); // setAdmin() fired
    }

    // ── update ───────────────────────────────────────────────────────────────────

    public function testUpdateReturns404ForMissingUser(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['findById' => null]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('PUT', '/api/v1/admin/users/ghost', 'admin-1', [
            'username' => 'whatever',
        ]));
        self::assertSame(404, $res->statusCode);
    }

    public function testUpdateChangesUsernameAndEmail(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb([
            'findById'       => ['id' => 'u-1', 'username' => 'old', 'email' => 'old@example.com'],
            'findByUsername' => null,
            'findByEmail'    => null,
        ]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('PUT', '/api/v1/admin/users/u-1', 'admin-1', [
            'username' => 'newname',
            'email'    => 'new@example.com',
        ]));
        self::assertSame(200, $res->statusCode);

        $payload = $this->decode($res);
        self::assertArrayHasKey('message', $payload);
        self::assertTrue($this->queriedFragment('UPDATE users SET'));
    }

    public function testUpdateRejectsDuplicateEmailFromAnotherUser(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb([
            'findById'    => ['id' => 'u-1', 'username' => 'me', 'email' => 'me@example.com'],
            'findByEmail' => ['id' => 'u-2', 'email' => 'taken@example.com'], // a DIFFERENT user
        ]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('PUT', '/api/v1/admin/users/u-1', 'admin-1', [
            'email' => 'taken@example.com',
        ]));
        self::assertSame(400, $res->statusCode);
        $payload = $this->decode($res);
        $fieldErrors = $payload['field_errors'] ?? null;
        self::assertIsArray($fieldErrors);
        self::assertArrayHasKey('email', $fieldErrors);
    }

    public function testUpdateAllowsKeepingOwnEmail(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb([
            'findById'    => ['id' => 'u-1', 'username' => 'me', 'email' => 'me@example.com'],
            'findByEmail' => ['id' => 'u-1', 'email' => 'me@example.com'], // the SAME user
        ]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('PUT', '/api/v1/admin/users/u-1', 'admin-1', [
            'email' => 'me@example.com',
        ]));
        self::assertSame(200, $res->statusCode);
        self::assertTrue($this->queriedFragment('UPDATE users SET'));
    }

    public function testUpdateRejectsShortPassword(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['findById' => ['id' => 'u-1', 'username' => 'me', 'email' => 'me@example.com']]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('PUT', '/api/v1/admin/users/u-1', 'admin-1', [
            'password' => 'short',
        ]));
        self::assertSame(400, $res->statusCode);
        $payload = $this->decode($res);
        $fieldErrors = $payload['field_errors'] ?? null;
        self::assertIsArray($fieldErrors);
        self::assertArrayHasKey('password', $fieldErrors);
    }

    public function testUpdateRejectsInvalidUsername(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['findById' => ['id' => 'u-1', 'username' => 'old', 'email' => 'old@example.com']]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('PUT', '/api/v1/admin/users/u-1', 'admin-1', [
            'username' => 'x', // too short
        ]));
        self::assertSame(400, $res->statusCode);
        $payload = $this->decode($res);
        $fieldErrors = $payload['field_errors'] ?? null;
        self::assertIsArray($fieldErrors);
        self::assertArrayHasKey('username', $fieldErrors);
    }

    public function testUpdateRejectsDuplicateUsernameFromAnotherUser(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb([
            'findById'       => ['id' => 'u-1', 'username' => 'me', 'email' => 'me@example.com'],
            'findByUsername' => ['id' => 'u-2', 'username' => 'taken'], // a DIFFERENT user
        ]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('PUT', '/api/v1/admin/users/u-1', 'admin-1', [
            'username' => 'taken',
        ]));
        self::assertSame(400, $res->statusCode);
        $payload = $this->decode($res);
        $fieldErrors = $payload['field_errors'] ?? null;
        self::assertIsArray($fieldErrors);
        self::assertArrayHasKey('username', $fieldErrors);
    }

    public function testUpdateRejectsInvalidEmail(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['findById' => ['id' => 'u-1', 'username' => 'me', 'email' => 'me@example.com']]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('PUT', '/api/v1/admin/users/u-1', 'admin-1', [
            'email' => 'not-an-email',
        ]));
        self::assertSame(400, $res->statusCode);
        $payload = $this->decode($res);
        $fieldErrors = $payload['field_errors'] ?? null;
        self::assertIsArray($fieldErrors);
        self::assertArrayHasKey('email', $fieldErrors);
    }

    public function testUpdateChangesPasswordWhenValid(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['findById' => ['id' => 'u-1', 'username' => 'me', 'email' => 'me@example.com']]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('PUT', '/api/v1/admin/users/u-1', 'admin-1', [
            'password' => 'brand-new-password',
        ]));
        self::assertSame(200, $res->statusCode);
        self::assertTrue($this->queriedFragment('password_hash = :password_hash'));
    }

    // ── delete ───────────────────────────────────────────────────────────────────

    public function testDeleteReturns404ForMissingUser(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['findById' => null]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('DELETE', '/api/v1/admin/users/ghost', 'admin-1'));
        self::assertSame(404, $res->statusCode);
    }

    public function testDeleteRejectsSelf(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['findById' => ['id' => 'admin-1', 'is_admin' => 1]]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('DELETE', '/api/v1/admin/users/admin-1', 'admin-1'));
        // SH-078 #7: state conflicts answer 409 in the hub's conflict shape
        // ({error:'Conflict', code, message}) — the prose moved to `message`.
        self::assertSame(409, $res->statusCode);
        $payload = $this->decode($res);
        self::assertSame('cannot_delete_self', $payload['code'] ?? null);
        self::assertSame('Conflict', $payload['error'] ?? null);
        self::assertSame('Cannot delete your own account', $payload['message'] ?? null);
    }

    public function testDeleteRejectsLastAdmin(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb([
            'findById' => ['id' => 'u-2', 'is_admin' => 1],
            'adminCount' => 1,
            'lockAdminIds' => ['u-2'],
        ]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('DELETE', '/api/v1/admin/users/u-2', 'admin-1'));
        // SH-078 #7: 409 conflict (see testDeleteRejectsSelf for the law).
        self::assertSame(409, $res->statusCode);
        $payload = $this->decode($res);
        self::assertSame('last_admin', $payload['code'] ?? null);
        self::assertSame('Cannot delete the last admin', $payload['message'] ?? null);
    }

    public function testDeleteSucceedsForPlainUser(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb([
            'findById' => ['id' => 'u-2', 'is_admin' => 0],
            'lockAdminIds' => ['admin-1'],
        ]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('DELETE', '/api/v1/admin/users/u-2', 'admin-1'));
        self::assertSame(200, $res->statusCode);
        self::assertTrue($this->queriedFragment('DELETE FROM users'));
    }

    public function testDeleteSucceedsForAdminWhenOthersExist(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb([
            'findById' => ['id' => 'u-2', 'is_admin' => 1],
            'adminCount' => 3,
            'lockAdminIds' => ['u-2', 'other'],
        ]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('DELETE', '/api/v1/admin/users/u-2', 'admin-1'));
        self::assertSame(200, $res->statusCode);
        self::assertTrue($this->queriedFragment('DELETE FROM users'));
    }

    // ── set-admin ────────────────────────────────────────────────────────────────

    public function testSetAdminReturns404ForMissingUser(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['findById' => null]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('POST', '/api/v1/admin/users/ghost/set-admin', 'admin-1', [
            'is_admin' => true,
        ]));
        self::assertSame(404, $res->statusCode);
    }

    public function testSetAdminPromotesPlainUser(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['findById' => ['id' => 'u-2', 'is_admin' => 0]]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('POST', '/api/v1/admin/users/u-2/set-admin', 'admin-1', [
            'is_admin' => true,
        ]));
        self::assertSame(200, $res->statusCode);
        self::assertTrue($this->queriedFragment('is_admin = :flag'));
    }

    public function testSetAdminRejectsSelfDemote(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['findById' => ['id' => 'admin-1', 'is_admin' => 1]]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('POST', '/api/v1/admin/users/admin-1/set-admin', 'admin-1', [
            'is_admin' => false,
        ]));
        // SH-078 #7: 409 conflict (see testDeleteRejectsSelf for the law).
        self::assertSame(409, $res->statusCode);
        $payload = $this->decode($res);
        self::assertSame('cannot_demote_self', $payload['code'] ?? null);
        self::assertSame('Cannot demote yourself', $payload['message'] ?? null);
    }

    public function testSetAdminRejectsDemotingLastAdmin(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb([
            'findById' => ['id' => 'u-2', 'is_admin' => 1],
            'adminCount' => 1,
            'lockAdminIds' => ['u-2'],
        ]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('POST', '/api/v1/admin/users/u-2/set-admin', 'admin-1', [
            'is_admin' => false,
        ]));
        // SH-078 #7: 409 conflict (see testDeleteRejectsSelf for the law).
        self::assertSame(409, $res->statusCode);
        $payload = $this->decode($res);
        self::assertSame('last_admin', $payload['code'] ?? null);
        self::assertSame('Cannot demote the last admin', $payload['message'] ?? null);
    }

    public function testSetAdminDemotesWhenOtherAdminsExist(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb([
            'findById' => ['id' => 'u-2', 'is_admin' => 1],
            'adminCount' => 2,
            'lockAdminIds' => ['u-2', 'admin-1'],
        ]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('POST', '/api/v1/admin/users/u-2/set-admin', 'admin-1', [
            'is_admin' => false,
        ]));
        self::assertSame(200, $res->statusCode);
        self::assertTrue($this->queriedFragment('is_admin = :flag'));
    }

    // ── reset-password ─────────────────────────────────────────────────────────────

    public function testResetPasswordReturns404ForMissingUser(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['findById' => null]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch(
            $this->request('POST', '/api/v1/admin/users/ghost/reset-password', 'admin-1'),
        );
        self::assertSame(404, $res->statusCode);
    }

    public function testResetPasswordReturnsNewPasswordForAdmin(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['findById' => ['id' => 'u-2', 'username' => 'bob']]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch(
            $this->request('POST', '/api/v1/admin/users/u-2/reset-password', 'admin-1'),
        );
        self::assertSame(200, $res->statusCode);

        $payload = $this->decode($res);
        self::assertArrayHasKey('new_password', $payload);
        self::assertIsString($payload['new_password']);
        self::assertSame(12, strlen($payload['new_password']));
        self::assertTrue($this->queriedFragment('password_hash = :password_hash'));
    }

    /**
     * S-edge-015 (finding phlix-hub-edge-015): the admin reset is the door
     * an operator reaches for precisely when the account is compromised, so
     * the rotation must take every active session family of the TARGET with
     * it — the same account-wide bulk cut the member-facing changePassword
     * fires (AuthManagerPasswordChangeTest pins that door's
     * 'password_changed' cut unchanged), here with reason 'admin_reset'.
     * The recording store is the real TokenSessionRepository over the
     * mocked Connection, so the assertion reads the actual revocation SQL
     * and its binds, not a call-count proxy.
     */
    public function testResetPasswordCutsEveryActiveSessionOfTheTargetUserWithAdminResetReason(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['findById' => ['id' => 'u-2', 'username' => 'bob']]);
        $router = $this->buildRouter($db);

        // The audit row keeps its action string — the seat's pin.
        $this->audit->expects(self::once())->method('logAdminAction')
            ->with('admin-1', 'user.reset_password', 'u-2');

        $res = $router->dispatch(
            $this->request('POST', '/api/v1/admin/users/u-2/reset-password', 'admin-1'),
        );
        self::assertSame(200, $res->statusCode);

        $cuts = array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => str_contains($call['sql'], 'UPDATE auth_token_sessions'),
        ));
        self::assertCount(1, $cuts, 'the reset fires exactly one account-wide session cut');
        // The bulk primitive: keyed on user_id + status='active', no LIMIT —
        // EVERY active family of the target dies, cap-free by construction.
        self::assertStringContainsString("WHERE user_id = :user_id AND status = 'active'", $cuts[0]['sql']);
        self::assertSame(['reason' => 'admin_reset', 'user_id' => 'u-2'], $cuts[0]['params']);

        // Ordered AFTER the credential write (changePassword's law: a write
        // failure must never sign anyone out).
        $writeAt = null;
        $cutAt = null;
        foreach ($this->calls as $i => $call) {
            $isWrite = str_contains($call['sql'], 'UPDATE users SET')
                && str_contains($call['sql'], 'password_hash = :password_hash');
            if ($isWrite) {
                $writeAt ??= $i;
            }
            if (str_contains($call['sql'], 'UPDATE auth_token_sessions')) {
                $cutAt = $i;
            }
        }
        self::assertNotNull($writeAt, 'the rotation write must run');
        self::assertNotNull($cutAt, 'the session cut must run');
        self::assertLessThan($cutAt, $writeAt, 'the cut follows the credential write');
    }

    /**
     * The 404 arm cuts nothing: an unknown target never reaches the
     * rotation, so no revocation may reach the session store either.
     */
    public function testResetPasswordForMissingUserCutsNoSessions(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['findById' => null]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch(
            $this->request('POST', '/api/v1/admin/users/ghost/reset-password', 'admin-1'),
        );
        self::assertSame(404, $res->statusCode);
        self::assertFalse($this->queriedFragment('UPDATE auth_token_sessions'));
    }

    // ── profiles (always empty on the hub) ───────────────────────────────────────

    public function testListProfilesReturnsEmptyForAdmin(): void
    {
        $this->asAdmin('admin-1', true);
        $router = $this->buildRouter($this->neverDb());

        $res = $router->dispatch($this->request('GET', '/api/v1/admin/users/u-2/profiles', 'admin-1'));
        self::assertSame(200, $res->statusCode);

        $payload = $this->decode($res);
        self::assertArrayHasKey('profiles', $payload);
        self::assertSame([], $payload['profiles']);
    }

    // ── SH-078 (review hub__webux #6/#7) — all-problems validation, honest no-op ──

    /**
     * #6: one body with THREE broken fields must land all three details in a
     * single 400 — the old shape reported one problem per round-trip.
     */
    public function testCreateReportsEveryFieldProblemAtOnce(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['emailExists' => false, 'usernameExists' => false]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('POST', '/api/v1/admin/users', 'admin-1', [
            'username' => 'x',
            'email'    => 'not-an-email',
            'password' => 'short',
        ]));

        self::assertSame(400, $res->statusCode);
        $payload = $this->decode($res);
        self::assertSame('validation_failed', $payload['code'] ?? null);
        self::assertSame('Validation failed', $payload['error'] ?? null);
        $fieldErrors = $payload['field_errors'] ?? null;
        self::assertIsArray($fieldErrors);
        self::assertSame(
            ['username', 'email', 'password'],
            array_keys($fieldErrors),
            'every failing field must be reported in the same response',
        );
        // Per-field detail strings are byte-ident to the legacy arms.
        self::assertSame('Username must be 3-50 characters', $fieldErrors['username']);
        self::assertSame('Invalid email format', $fieldErrors['email']);
        self::assertSame('Password must be at least 8 characters', $fieldErrors['password']);
    }

    /**
     * #6: update reports all field problems together too.
     */
    public function testUpdateReportsEveryFieldProblemAtOnce(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['findById' => ['id' => 'u-1', 'username' => 'me', 'email' => 'me@example.com']]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('PUT', '/api/v1/admin/users/u-1', 'admin-1', [
            'username' => 'y',
            'password' => 'tiny',
        ]));

        self::assertSame(400, $res->statusCode);
        $payload = $this->decode($res);
        $fieldErrors = $payload['field_errors'] ?? null;
        self::assertIsArray($fieldErrors);
        self::assertSame(['username', 'password'], array_keys($fieldErrors));
    }

    /**
     * #6: a PUT that names no recognized field no longer claims a successful
     * update (the 200 stays — nothing failed — but the message tells the truth).
     */
    public function testUpdateWithNoRecognizedFieldsSaysSo(): void
    {
        $this->asAdmin('admin-1', true);
        $db = $this->makeDb(['findById' => ['id' => 'u-1', 'username' => 'me', 'email' => 'me@example.com']]);
        $router = $this->buildRouter($db);

        $res = $router->dispatch($this->request('PUT', '/api/v1/admin/users/u-1', 'admin-1', [
            'note' => 'hello',
        ]));

        self::assertSame(200, $res->statusCode);
        $payload = $this->decode($res);
        self::assertSame('No recognized fields to update.', $payload['message'] ?? null);
        self::assertFalse($this->queriedFragment('UPDATE users SET'), 'no-op must not touch the row');
    }
}
