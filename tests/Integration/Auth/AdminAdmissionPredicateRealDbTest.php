<?php

/**
 * Phlix hub test: Auth.
 *
 * hub-identity-003 (phlix-hub__identity::S-identity-003) at the real-DB layer:
 * `UserRepository::findAdminById()` IS the hub's admin admission predicate — the
 * `AND is_admin = 1` arm is what turns "a user who exists" into "an admin" for
 * every admin surface (`AdminMiddleware`, the controllers' own requireAdmin
 * reads, the health readiness gate). Before this file nothing ever put a real
 * row to that arm: every other test in the estate STUBS the repository
 * (`->method('findAdminById')->willReturn(...)`), so the mock answered the
 * question the code under test was supposed to put to MySQL, and deleting the
 * predicate from the SQL shipped green.
 *
 * ## Four legs, two layers
 *
 *  1. testFindAdminByIdReadsASeededAdminRow() — an `is_admin = 1` row seeded on
 *     the real schema comes back. The positive control: without it, leg 2 would
 *     pass just as happily on a table nothing can read.
 *  2. testFindAdminByIdRefusesASeededNonAdminRow() — an `is_admin = 0` row does
 *     not, and findById() on the very same id proves the row is there, so the
 *     null is attributable to the admin arm and to nothing else.
 *  3. testTheAdminRouteServesARealAdminThroughTheRealStack() — the admin is
 *     served 200 through the production registrar, the real Router, a real
 *     HS256 token minted by the container's JwtHandler, the real AuthMiddleware
 *     and the real AdminMiddleware.
 *  4. testTheAdminRouteRefusesARealNonAdminThroughTheRealStack() — the same
 *     route, the same token shape and the same connection, refused 403
 *     `auth.not_admin` because only the seeded `is_admin` bit differs from leg 3.
 *
 * ## Mutation law (the seat's acceptance)
 *
 * Strip ` AND is_admin = 1` from `UserRepository::findAdminById()` and legs 2
 * and 4 both go red — leg 2 because the non-admin row now comes back, leg 4
 * because the non-admin walks past the gate and is served. The Unit twin
 * (`tests/Unit/Auth/UserRepositoryTest`) pins the statement text; this file
 * pins its behaviour where the rows are real, so the arm can no longer be
 * deleted and shipped green.
 *
 * Skipped when `HUB_TEST_DB_*` env vars are not set, like every case in this
 * corpus; `scripts/assert-integration-tests-ran.php` reds the build on that
 * skip, so a green CI run means these legs actually executed.
 *
 * @package Phlix\Hub\Tests\Integration\Auth
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Auth;

use Phlix\Hub\Application;
use Phlix\Hub\Auth\JwtHandler;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Container\ContainerFactory;
use Phlix\Hub\Common\Logger\LoggerFactory;
use Phlix\Hub\Common\Support\Ids;
use Phlix\Hub\Http\Middleware\AuthMiddleware;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;
use Phlix\Hub\Http\Router;
use Phlix\Hub\Tests\Support\Container\FixedConnectionProvider;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionMethod;

/**
 * Real-database evidence for the admin admission predicate.
 *
 * @copyright Copyright (c) 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */
#[Group('integration')]
final class AdminAdmissionPredicateRealDbTest extends RealDatabaseTestCase
{
    /** A >=32-byte HS256 secret so the real JwtHandler accepts it. */
    private const JWT_SECRET = 'S-identity-003-admin-admission-secret-0123456789';

    /**
     * The admin-gated route the middleware legs dispatch through. Mounted by
     * the production `Application::registerAuditLogRoutes()` with exactly
     * `[AuthMiddleware, AdminMiddleware]`, so the stack under test is the one
     * that ships rather than a restatement of it.
     */
    private const ADMIN_PATH = '/api/v1/me/audit-logs';

    private string $tmpDir = '';

    private ContainerInterface $container;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        AuthMiddleware::resetCache();

        $this->tmpDir = sys_get_temp_dir() . '/phlix-hub-s-identity-003-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0700, true);

        // php://memory rather than the repo's .logs/: AdminMiddleware audits
        // every 403 it emits through the container's AuditLogger, and PHPUnit
        // runs with beStrictAboutOutputDuringTests, so the channel must go
        // nowhere visible.
        file_put_contents(
            $this->tmpDir . '/logger.php',
            "<?php return ['default' => 'mem', 'handlers' => ['mem' => "
            . "['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]];",
        );
        LoggerFactory::reset();
        LoggerFactory::init($this->tmpDir . '/logger.php');

        // AuthServicesProvider::resolveSecret() THROWS in a non-dev environment
        // when no secret is configured, so give it a real one via the same
        // config path production uses rather than setting a dev-fallback env var.
        file_put_contents(
            $this->tmpDir . '/auth.php',
            "<?php\n\nreturn ['secret' => '" . self::JWT_SECRET . "'];\n",
        );

        $this->container = ContainerFactory::create(
            [
                'auth_config_path' => $this->tmpDir . '/auth.php',
                'logger_config_path' => $this->tmpDir . '/logger.php',
                'public_root' => dirname(__DIR__, 3) . '/public',
            ],
            [...ContainerFactory::defaultProviders(), new FixedConnectionProvider($this->db)],
        );
    }

    #[\Override]
    protected function tearDown(): void
    {
        AuthMiddleware::resetCache();
        LoggerFactory::reset();
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);

        parent::tearDown();
    }

    /**
     * Leg 1 — the positive control at the repository seam: a real admin row is
     * admitted.
     */
    public function testFindAdminByIdReadsASeededAdminRow(): void
    {
        $adminId = $this->insertUser('identity-003-admin', true);

        $row = (new UserRepository($this->db))->findAdminById($adminId);

        self::assertIsArray(
            $row,
            'A real is_admin = 1 row must be admitted by findAdminById(). If this leg is red, '
            . 'the negative legs below prove nothing: they would pass just as well on a table '
            . 'that cannot be read at all.',
        );
        self::assertSame($adminId, $row['id'] ?? null);
        self::assertSame('identity-003-admin', $row['username'] ?? null);
    }

    /**
     * Leg 2 — the negative arm against a real row: `is_admin = 0` is refused.
     *
     * This is the leg the seat's mutation reddens: with ` AND is_admin = 1` gone
     * from the statement, the seeded non-admin row comes straight back and the
     * assertion below fails by name.
     */
    public function testFindAdminByIdRefusesASeededNonAdminRow(): void
    {
        $userId = $this->insertUser('identity-003-user', false);

        $repo = new UserRepository($this->db);

        // Attributability: the row provably EXISTS on this very connection, so
        // the null below can only come from the admin arm of the predicate —
        // never from a missing row, a mistyped id or an unreadable table.
        self::assertIsArray(
            $repo->findById($userId),
            'the non-admin row must exist for the refusal below to mean anything',
        );

        self::assertNull(
            $repo->findAdminById($userId),
            'findAdminById() admitted a user whose is_admin is 0. The admission predicate '
            . '(" AND is_admin = 1") is the only thing standing between a signed-in non-admin '
            . 'and every admin surface in the hub.',
        );
    }

    /**
     * Leg 3 — the positive control at the HTTP seam: the admin is served.
     */
    public function testTheAdminRouteServesARealAdminThroughTheRealStack(): void
    {
        $adminId = $this->insertUser('identity-003-stack-admin', true);

        $response = $this->dispatchAdminRoute($adminId);

        self::assertSame(
            200,
            $response->statusCode,
            'Expected the admin to be served 200 by ' . self::ADMIN_PATH . ', got '
            . $response->statusCode . ' with body: ' . $response->body
            . '. The refusal in the next leg is about the admin bit only while this leg is green.',
        );
    }

    /**
     * Leg 4 — the negative arm at the HTTP seam: the non-admin is refused 403.
     *
     * Same route, same registrar, same container, same token shape, same
     * connection as leg 3; the ONLY difference is the seeded `is_admin` value,
     * so this 403 is the predicate's doing. Strip the arm, the non-admin is
     * served, and this leg reddens alongside leg 2.
     */
    public function testTheAdminRouteRefusesARealNonAdminThroughTheRealStack(): void
    {
        $userId = $this->insertUser('identity-003-stack-user', false);

        $response = $this->dispatchAdminRoute($userId);

        self::assertSame(
            403,
            $response->statusCode,
            'A non-admin reached ' . self::ADMIN_PATH . ' with status ' . $response->statusCode
            . ' (body: ' . $response->body . '). AdminMiddleware gates on '
            . 'UserRepository::findAdminById(), so any status but 403 here means the admission '
            . 'predicate stopped refusing is_admin = 0 rows.',
        );
        self::assertStringContainsString(
            'auth.not_admin',
            $response->body,
            'the 403 must be AdminMiddleware\'s privilege refusal, not some other 403 on the wire',
        );
    }

    /**
     * Build the route table with the REAL production registrar against the real
     * container, so the path string and the middleware chain are the shipped
     * ones rather than a restatement of them.
     */
    private function adminRouter(): Router
    {
        $router = new Router();

        $reflection = new ReflectionClass(Application::class);
        $app = $reflection->newInstanceWithoutConstructor();
        foreach (['router' => $router, 'container' => $this->container, 'config' => []] as $name => $value) {
            $property = $reflection->getProperty($name);
            $property->setValue($app, $value);
        }

        $registrar = new ReflectionMethod(Application::class, 'registerAuditLogRoutes');
        $registrar->invoke($app);

        // The registrar must have produced exactly the path the legs dispatch
        // against; a renamed route would otherwise 404 into a confusing "not
        // 403" instead of saying what moved.
        $paths = [];
        foreach ($router->getRoutes()['GET'] ?? [] as $route) {
            $paths[] = (string) $route['path'];
        }
        self::assertContains(self::ADMIN_PATH, $paths);

        return $router;
    }

    /**
     * Dispatch `GET /api/v1/me/audit-logs` as $userId through the real router,
     * with a real HS256 token minted by the container's JwtHandler, so
     * AuthMiddleware and AdminMiddleware both run for real.
     */
    private function dispatchAdminRoute(string $userId): Response
    {
        $jwt = $this->container->get(JwtHandler::class);
        self::assertInstanceOf(JwtHandler::class, $jwt);
        $token = $jwt->createAccessToken($userId);

        $request = new Request();
        $request->method = 'GET';
        $request->path = self::ADMIN_PATH;
        $request->headers['AUTHORIZATION'] = 'Bearer ' . $token;
        $request->bearerToken = $token;

        return $this->adminRouter()->dispatch($request);
    }

    /**
     * Seed a real `users` row at a chosen admin level. Written here rather than
     * through `UserRepository::create()` because that path cannot set the flag:
     * the column arrives at its schema default and only `setAdmin()` moves it,
     * so the two arms this file needs would cost a second statement each.
     */
    private function insertUser(string $username, bool $isAdmin): string
    {
        $id = Ids::uuidV4();
        $this->db->query(
            'INSERT INTO users (id, username, email, password_hash, display_name, is_admin)'
            . ' VALUES (:id, :username, :email, :hash, :displayName, :flag)',
            [
                'id' => $id,
                'username' => $username,
                'email' => $username . '@example.test',
                'hash' => password_hash('identity-003-password', PASSWORD_DEFAULT),
                'displayName' => 'S-identity-003 ' . ($isAdmin ? 'Admin' : 'User'),
                'flag' => $isAdmin ? 1 : 0,
            ],
        );

        return $id;
    }
}
