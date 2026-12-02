<?php

/**
 * Phlix Hub component: Unit.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Http\Controllers;

use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Http\Controllers\AdminOAuthClientController;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Http\Response;
use Phlix\Hub\OAuth\OAuthClientRegistry;
use Phlix\Hub\Tests\Unit\Http\RouteRegistration\AdminOAuthClientRoutesTest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

use function array_key_exists;
use function array_map;
use function array_values;
use function hash;
use function is_string;
use function json_encode;
use function preg_match;
use function str_contains;

/**
 * S-hub-once-17 — the admin OAuth-client controller against a fake `oauth_clients`
 * table that PROJECTS like MySQL (the shape ClientRegistryListAllTest pioneered:
 * a fixed-return mock would let a smuggled secret-hash column pass unnoticed).
 *
 * The contract under test is the CLI lifted onto HTTP, so the pins ride the same
 * laws the shell trio enforces:
 *
 *  - list is the registry's seven-key operator projection, secrets absent by
 *    construction — and still absent after this controller wraps it;
 *  - a GENERATED secret exists in exactly two places ever: the 201 body (once)
 *    and its SHA-256 hash in the INSERT params — the plaintext must appear in
 *    no SQL, no audit context, nothing else;
 *  - a SUPPLIED secret is never echoed back (the caller holds it; repeating it
 *    would cache a credential for zero benefit);
 *  - an unknown scope is refused loudly, never dropped silently;
 *  - every field problem answers in ONE validation_failed 400 with field_errors
 *    (the admin family's SH-078 law, same as AdminUserController);
 *  - disable is idempotent, says `tokens_revoked:false` rather than implying
 *    more, and answers the byte-identical not_found 404 frame for a client that
 *    was never provisioned — the one documented divergence from the CLI (see
 *    AdminOAuthClientRoutesTest for the middleware gate and
 *    docs/oauth-client-admin.md for the parity table).
 *
 * @package Phlix\Hub\Tests\Unit\Http\Controllers
 */
#[AllowMockObjectsWithoutExpectations]
final class AdminOAuthClientControllerTest extends TestCase
{
    /** Same sentinel law as the registry suite: a leak names its source row. */
    private const HASH_ALEXA = 'f4a1e2c3d5b6a7c8e9f0a1b2c3d4e5f6' . '0718293a4b5c6d7e8f90a1b2c3d4e5f6';
    private const HASH_RETIRED = '0bdc9e8f7a6b5c4d3e2f10918273645f' . 'aebfdcfeddcbcba9876543210fedcba9';

    /**
     * @param array<string, array<string, mixed>> $table rows keyed by client_id (mutated by writes)
     * @param list<string>                        $sqlLog every SQL submitted, in order
     * @param list<array<string, mixed>>          $insertParams bound params per INSERT
     * @param list<array<string, mixed>>          $updateParams bound params per disable UPDATE
     *
     * @return Connection&\PHPUnit\Framework\MockObject\MockObject
     */
    private function fakeDb(array &$table, array &$sqlLog, array &$insertParams, array &$updateParams): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (
                string $sql,
                ?array $params = null
            ) use (
                &$table,
                &$sqlLog,
                &$insertParams,
                &$updateParams
            ): array {
                $params = $params ?? [];
                $sqlLog[] = $sql;

                if (str_contains($sql, 'INSERT INTO oauth_clients')) {
                    $insertParams[] = $params;
                    $clientId = (string) $params['client_id'];
                    $table[$clientId] = [
                        'id' => (string) $params['id'],
                        'client_id' => $clientId,
                        'name' => (string) $params['name'],
                        'redirect_uris' => (string) $params['redirect_uris'],
                        'allowed_scopes' => (string) $params['allowed_scopes'],
                        'is_confidential' => (string) $params['is_confidential'],
                        'client_secret_hash' => $params['client_secret_hash'],
                        // The upsert clause itself clears the flag — re-register
                        // RE-ENABLES, pinned as column behaviour here and as SQL
                        // text against production below.
                        'disabled_at' => null,
                    ];

                    return [];
                }

                if (str_contains($sql, 'UPDATE oauth_clients')) {
                    $updateParams[] = $params;
                    $clientId = (string) $params['client_id'];
                    if (isset($table[$clientId]) && $table[$clientId]['disabled_at'] === null) {
                        $table[$clientId]['disabled_at'] = '2026-12-02 00:00:00';
                    }

                    return [];
                }

                if (!str_contains($sql, 'FROM oauth_clients')) {
                    self::fail('fixture saw a query it does not model: ' . $sql);
                }

                $projection = self::projectionColumns($sql);

                if (str_contains($sql, 'WHERE client_id = :client_id')) {
                    /** @var mixed $clientId */
                    $clientId = $params['client_id'] ?? null;
                    $row = is_string($clientId) ? ($table[$clientId] ?? null) : null;
                    if ($row === null || $row['disabled_at'] !== null) {
                        return [];
                    }

                    return [self::project($row, $projection)];
                }

                $out = [];
                foreach ($table as $row) {
                    $out[] = self::project($row, $projection);
                }

                return $out;
            },
        );

        return $db;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function seedTable(): array
    {
        return [
            'alexa-skill' => [
                'id' => '11111111-1111-4111-8111-111111111111',
                'client_id' => 'alexa-skill',
                'name' => 'Phlix for Alexa',
                'redirect_uris' => 'https://example.test/cb',
                'allowed_scopes' => 'phlix:profile:read',
                'is_confidential' => '1',
                'client_secret_hash' => self::HASH_ALEXA,
                'disabled_at' => null,
            ],
            'retired-tv' => [
                'id' => '33333333-3333-4333-8333-333333333333',
                'client_id' => 'retired-tv',
                'name' => 'Retired TV App',
                'redirect_uris' => 'com.example.tv://oauth',
                'allowed_scopes' => 'phlix:profile:read',
                'is_confidential' => '0',
                'client_secret_hash' => self::HASH_RETIRED,
                'disabled_at' => '2026-01-02 03:04:05',
            ],
        ];
    }

    /**
     * @return list<string>
     */
    private static function projectionColumns(string $sql): array
    {
        if (preg_match('/^SELECT\s+(.+?)\s+FROM\s+oauth_clients\b/is', $sql, $m) !== 1) {
            self::fail('cannot parse the projection out of the fixture query: ' . $sql);
        }

        $raw = (array) \explode(',', \trim($m[1], " \t\n\r\0\x0B"));

        return array_values(array_map(static fn (string $column): string => trim($column), $raw));
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $columns
     *
     * @return array<string, mixed>
     */
    private static function project(array $row, array $columns): array
    {
        $out = [];
        foreach ($columns as $column) {
            if (!array_key_exists($column, $row)) {
                self::fail('the oauth_clients query selects the unknown column ' . $column);
            }

            $out[$column] = $row[$column];
        }

        return $out;
    }

    /**
     * @param array<string, array<string, mixed>> $table        seeded oauth_clients rows keyed by client_id
     * @param list<string>                        $sqlLog       every SQL string the fake connection executes
     * @param list<array<string, mixed>>          $insertParams bound parameter sets of captured INSERT statements
     * @param list<array<string, mixed>>          $updateParams bound parameter sets of captured UPDATE statements
     * @param list<array{0: string, 1: string, 2: string, 3: array<string, mixed>}> $audits
     */
    private function controller(
        array &$table,
        array &$sqlLog,
        array &$insertParams,
        array &$updateParams,
        array &$audits
    ): AdminOAuthClientController {
        $audit = $this->createMock(AuditLogger::class);
        $audit->method('logAdminAction')->willReturnCallback(
            /** @param array<string, mixed> $context */
            static function (
                string $userId,
                string $action,
                string $resource,
                array $context = []
            ) use (&$audits): void {
                $audits[] = [$userId, $action, $resource, $context];
            },
        );

        return new AdminOAuthClientController(
            new OAuthClientRegistry($this->fakeDb($table, $sqlLog, $insertParams, $updateParams)),
            $audit,
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private function request(array $body): Request
    {
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/admin/oauth-clients';
        $request->userId = 'admin-1';
        $request->body = $body;

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        $payload = json_decode((string) $response->body, true);
        self::assertIsArray($payload);
        /** @var array<string, mixed> $payload */
        return $payload;
    }

    public function testListIsTheSevenKeyOperatorProjectionWithNoSecretMaterial(): void
    {
        $table = self::seedTable();
        $sqlLog = $inserts = $updates = $audits = [];
        $controller = $this->controller($table, $sqlLog, $inserts, $updates, $audits);

        $response = $controller->list($this->request([]));
        self::assertSame(200, $response->statusCode);

        $payload = $this->decode($response);
        /** @var list<array<string, mixed>> $clients */
        $clients = $payload['clients'];
        self::assertCount(2, $clients);
        foreach ($clients as $row) {
            self::assertSame(
                ['client_id', 'name', 'redirect_uris', 'allowed_scopes', 'is_confidential', 'disabled', 'usable'],
                \array_keys($row),
            );
        }

        self::assertTrue($clients[0]['usable'], 'the healthy confidential row must list as usable');
        self::assertFalse($clients[0]['disabled'], 'the healthy row is not disabled');
        self::assertTrue($clients[1]['disabled'], 'the listing keeps disabled rows visible');
        self::assertFalse($clients[1]['usable']);

        $body = (string) $response->body;
        self::assertStringNotContainsString('client_secret', $body);
        self::assertStringNotContainsString(self::HASH_ALEXA, $body);
        self::assertStringNotContainsString(self::HASH_RETIRED, $body);
    }

    public function testRegisterPublicClientAnswers201CarryingNoSecretFieldAtAll(): void
    {
        $table = self::seedTable();
        $sqlLog = $inserts = $updates = $audits = [];
        $controller = $this->controller($table, $sqlLog, $inserts, $updates, $audits);

        $response = $controller->create($this->request([
            'client_id' => 'mcp-desktop',
            'name' => 'Desktop MCP',
            'redirect_uris' => ['https://mcp.example.test/callback'],
            'allowed_scopes' => ['phlix:profile:read'],
        ]));
        self::assertSame(201, $response->statusCode);

        $payload = $this->decode($response);
        self::assertSame('mcp-desktop', $payload['client_id']);
        self::assertSame('Desktop MCP', $payload['name']);
        self::assertSame(['https://mcp.example.test/callback'], $payload['redirect_uris']);
        self::assertSame(['phlix:profile:read'], $payload['allowed_scopes']);
        self::assertFalse($payload['is_confidential']);
        self::assertArrayNotHasKey('client_secret', $payload);

        self::assertCount(1, $inserts);
        self::assertNull($inserts[0]['client_secret_hash']);
        $publicConfidentialFlag = $inserts[0]['is_confidential'];
        self::assertIsInt($publicConfidentialFlag);
        self::assertSame(0, $publicConfidentialFlag);

        self::assertCount(1, $audits);
        self::assertSame('admin-1', $audits[0][0]);
        self::assertSame('oauth_client.register', $audits[0][1]);
        self::assertSame('mcp-desktop', $audits[0][2]);
        self::assertSame(['name' => 'Desktop MCP', 'is_confidential' => false], $audits[0][3]);
    }

    public function testGeneratedSecretRidesTheResponseOnceAndItsHashAloneReachesTheDatabase(): void
    {
        $table = self::seedTable();
        $sqlLog = $inserts = $updates = $audits = [];
        $controller = $this->controller($table, $sqlLog, $inserts, $updates, $audits);

        $response = $controller->create($this->request([
            'client_id' => 'conf-app',
            'name' => 'Confidential App',
            'redirect_uris' => ['https://conf.example.test/cb'],
            'allowed_scopes' => ['phlix:profile:read'],
            'confidential' => true,
        ]));
        self::assertSame(201, $response->statusCode);

        $payload = $this->decode($response);
        /** @var mixed $secret */
        $secret = $payload['client_secret'] ?? null;
        self::assertIsString($secret);
        self::assertSame(
            1,
            preg_match('/^[0-9a-f]{64}$/', $secret),
            'generated secret is 32 bytes of hex — CLI parity',
        );
        $secretNote = $payload['secret_note'] ?? null;
        self::assertIsString($secretNote);
        self::assertStringContainsString('ONE time', $secretNote);

        self::assertCount(1, $inserts);
        self::assertSame(
            hash('sha256', $secret),
            $inserts[0]['client_secret_hash'],
            'only the hash reaches the database',
        );
        $confidentialFlag = $inserts[0]['is_confidential'];
        self::assertIsInt($confidentialFlag);
        self::assertSame(1, $confidentialFlag);

        $sqlEcho = (string) json_encode([$sqlLog, $inserts, $updates, $audits]);
        self::assertStringNotContainsString($secret, $sqlEcho, 'the plaintext never appears in SQL, params, or audit');
    }

    public function testSuppliedSecretIsStoredButNeverEchoedBack(): void
    {
        $table = self::seedTable();
        $sqlLog = $inserts = $updates = $audits = [];
        $controller = $this->controller($table, $sqlLog, $inserts, $updates, $audits);

        $response = $controller->create($this->request([
            'client_id' => 'held-secret-app',
            'name' => 'Holds Its Own Secret',
            'redirect_uris' => ['https://held.example.test/cb'],
            'allowed_scopes' => ['phlix:profile:read'],
            'client_secret' => 'a-dictated-secret-value',
        ]));
        self::assertSame(201, $response->statusCode);

        $body = (string) $response->body;
        self::assertStringNotContainsString(
            'a-dictated-secret-value',
            $body,
            'a secret the caller supplied is never repeated back',
        );
        self::assertArrayNotHasKey('client_secret', $this->decode($response));

        // CLI parity: supplying --secret makes the client confidential whether
        // or not --confidential was passed; the registry derives the flag from
        // the presence of the hash.
        self::assertCount(1, $inserts);
        self::assertSame(hash('sha256', 'a-dictated-secret-value'), $inserts[0]['client_secret_hash']);
        self::assertTrue($this->decode($response)['is_confidential']);
    }

    public function testUnknownScopeIsRefusedLoudlyWithTheKnownList(): void
    {
        $table = self::seedTable();
        $sqlLog = $inserts = $updates = $audits = [];
        $controller = $this->controller($table, $sqlLog, $inserts, $updates, $audits);

        $response = $controller->create($this->request([
            'client_id' => 'typo-app',
            'name' => 'Typo App',
            'redirect_uris' => ['https://typo.example.test/cb'],
            'allowed_scopes' => ['phlix:profile:read', 'phlix:profile:admin'],
        ]));
        self::assertSame(400, $response->statusCode);

        $payload = $this->decode($response);
        self::assertSame('validation_failed', $payload['code']);
        /** @var array<string, string> $fieldErrors */
        $fieldErrors = $payload['field_errors'];
        self::assertStringContainsString('Unknown scope(s): phlix:profile:admin', $fieldErrors['allowed_scopes']);
        self::assertStringContainsString(
            'phlix:profile:read',
            $fieldErrors['allowed_scopes'],
            'the refusal names the known set, like the CLI',
        );

        self::assertSame([], $inserts, 'a refused scope must not reach the database');
    }

    public function testEveryMissingFieldSurfacesTogetherInOne400(): void
    {
        $table = self::seedTable();
        $sqlLog = $inserts = $updates = $audits = [];
        $controller = $this->controller($table, $sqlLog, $inserts, $updates, $audits);

        $response = $controller->create($this->request([]));
        self::assertSame(400, $response->statusCode);

        $payload = $this->decode($response);
        self::assertSame(
            ['error' => 'Validation failed', 'code' => 'validation_failed'],
            \array_slice($payload, 0, 2, true),
        );
        /** @var array<string, string> $fieldErrors */
        $fieldErrors = $payload['field_errors'];
        self::assertSame(['client_id', 'name', 'redirect_uris', 'allowed_scopes'], \array_keys($fieldErrors));
    }

    public function testEmptySuppliedSecretIsRefusedRatherThanDowngradingToPublic(): void
    {
        $table = self::seedTable();
        $sqlLog = $inserts = $updates = $audits = [];
        $controller = $this->controller($table, $sqlLog, $inserts, $updates, $audits);

        $response = $controller->create($this->request([
            'client_id' => 'empty-secret-app',
            'name' => 'Empty Secret App',
            'redirect_uris' => ['https://empty.example.test/cb'],
            'allowed_scopes' => ['phlix:profile:read'],
            'confidential' => true,
            'client_secret' => '',
        ]));
        self::assertSame(400, $response->statusCode);
        /** @var array<string, string> $fieldErrors */
        $fieldErrors = $this->decode($response)['field_errors'];
        self::assertStringContainsString('empty client_secret', $fieldErrors['client_secret']);
        self::assertSame([], $inserts);
    }

    public function testNonStringSecretIsATypeRefusalNotAQuietCast(): void
    {
        $table = self::seedTable();
        $sqlLog = $inserts = $updates = $audits = [];
        $controller = $this->controller($table, $sqlLog, $inserts, $updates, $audits);

        $response = $controller->create($this->request([
            'client_id' => 'bool-secret-app',
            'name' => 'Bool Secret App',
            'redirect_uris' => ['https://bool.example.test/cb'],
            'allowed_scopes' => ['phlix:profile:read'],
            'client_secret' => true,
        ]));
        self::assertSame(400, $response->statusCode);
        /** @var array<string, string> $fieldErrors */
        $fieldErrors = $this->decode($response)['field_errors'];
        self::assertStringContainsString('must be a string', $fieldErrors['client_secret']);
        self::assertSame([], $inserts, 'a literal cast to "1" must never be stored as a credential');
    }

    public function testNewlineInRedirectUriSurfacesTheRegistryRefusalFrame(): void
    {
        $table = self::seedTable();
        $sqlLog = $inserts = $updates = $audits = [];
        $controller = $this->controller($table, $sqlLog, $inserts, $updates, $audits);

        $response = $controller->create($this->request([
            'client_id' => 'split-app',
            'name' => 'Split Uri App',
            'redirect_uris' => ["https://split.example.test/cb\nhttps://evil.example.test/"],
            'allowed_scopes' => ['phlix:profile:read'],
        ]));
        self::assertSame(400, $response->statusCode);

        $payload = $this->decode($response);
        self::assertSame(
            'invalid_request',
            $payload['code'],
            'registered code; the delimiter law is the registry voice',
        );
        $errorText = $payload['error'] ?? null;
        self::assertIsString($errorText);
        self::assertStringContainsString('must not contain a newline', $errorText);
        self::assertSame([], $inserts);
    }

    public function testReRegisterIsTheUpsertThatClearsDisabledAt(): void
    {
        $table = self::seedTable();
        $sqlLog = $inserts = $updates = $audits = [];
        $controller = $this->controller($table, $sqlLog, $inserts, $updates, $audits);

        $response = $controller->create($this->request([
            'client_id' => 'retired-tv',
            'name' => 'TV App (revived)',
            'redirect_uris' => ['com.example.tv://oauth'],
            'allowed_scopes' => ['phlix:profile:read'],
        ]));
        self::assertSame(201, $response->statusCode);

        $replacedClientId = $inserts[0]['client_id'];
        self::assertIsString($replacedClientId);
        self::assertSame('retired-tv', $replacedClientId, 'the replace targets the same client_id');
        $replacedName = $inserts[0]['name'];
        self::assertIsString($replacedName);
        self::assertSame('TV App (revived)', $replacedName);
        $sqlEcho = (string) json_encode($sqlLog);
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $sqlEcho);
        self::assertStringContainsString(
            'disabled_at = NULL',
            $sqlEcho,
            're-register re-enables — the CLI replacement law',
        );
        self::assertNull($table['retired-tv']['disabled_at'], 'the upserted row is live again');
    }

    public function testDisableIssuesTheGuardedUpdateAndSaysPlainlyThatTokensSurvive(): void
    {
        $table = self::seedTable();
        $sqlLog = $inserts = $updates = $audits = [];
        $controller = $this->controller($table, $sqlLog, $inserts, $updates, $audits);

        $request = $this->request([]);
        $response = $controller->disable($request, ['id' => 'alexa-skill']);
        self::assertSame(200, $response->statusCode);

        $payload = $this->decode($response);
        self::assertSame('alexa-skill', $payload['client_id']);
        self::assertTrue($payload['disabled']);
        self::assertFalse($payload['tokens_revoked']);
        $disableMessage = $payload['message'] ?? null;
        self::assertIsString($disableMessage);
        self::assertStringContainsString('--revoke-tokens', $disableMessage);

        self::assertCount(1, $updates);
        $updateSql = (string) \end($sqlLog);
        self::assertStringContainsString(
            'AND disabled_at IS NULL',
            $updateSql,
            'the guard that keeps disable idempotent',
        );
        self::assertNotNull($table['alexa-skill']['disabled_at']);

        self::assertCount(1, $audits);
        self::assertSame('oauth_client.disable', $audits[0][1]);
        self::assertSame([], $audits[0][3]);
    }

    public function testDisablingAnAlreadyDisabledClientIsAnIdempotentSuccess(): void
    {
        $table = self::seedTable();
        $sqlLog = $inserts = $updates = $audits = [];
        $controller = $this->controller($table, $sqlLog, $inserts, $updates, $audits);

        $response = $controller->disable($this->request([]), ['id' => 'retired-tv']);
        self::assertSame(200, $response->statusCode);
        self::assertSame(
            '2026-01-02 03:04:05',
            $table['retired-tv']['disabled_at'],
            'the guarded UPDATE must not move the stamp',
        );
    }

    public function testDisableUnknownClientIsTheByteIdenticalNotFoundFrame(): void
    {
        $table = self::seedTable();
        $sqlLog = $inserts = $updates = $audits = [];
        $controller = $this->controller($table, $sqlLog, $inserts, $updates, $audits);

        $response = $controller->disable($this->request([]), ['id' => 'never-provisioned']);
        self::assertSame(404, $response->statusCode);
        self::assertSame(
            '{"error":"OAuth client not found","code":"not_found","message":"OAuth client not found"}',
            (string) $response->body,
        );
        self::assertSame([], $updates, 'nothing may be written for a client that has no row');
    }

    public function testEmptyIdSegmentRefusesBeforeTouchingTheRegistry(): void
    {
        $table = self::seedTable();
        $sqlLog = $inserts = $updates = $audits = [];
        $controller = $this->controller($table, $sqlLog, $inserts, $updates, $audits);

        $response = $controller->disable($this->request([]), ['id' => '  ']);
        self::assertSame(404, $response->statusCode);
        self::assertSame([], $sqlLog, 'a blank id must not even be looked up');
    }

    public function testTheGatePinsLiveOnTheRouteRegistrationSuite(): void
    {
        // Structural pointer: 401/403 byte identity is proven through the REAL
        // middleware chain, not a controller-level stub — see the referenced
        // suite. This assertion exists so renaming it without updating both
        // sides goes red.
        self::assertTrue(
            \class_exists(AdminOAuthClientRoutesTest::class),
            'the middleware gate suite for these routes must exist alongside this controller suite',
        );
    }
}
