<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Hub;

use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Hub\HubSettingsRepository;
use Phlix\Hub\Http\Controllers\HubSettingsController;
use Phlix\Hub\Http\Request;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;
use Phlix\Hub\Tests\Support\Narrow;

/**
 * Unit tests for {@see HubSettingsController}.
 *
 * @package Phlix\Hub\Tests\Unit\Hub
 */
final class HubSettingsControllerTest extends TestCase
{
    private HubSettingsController $controller;
    private HubSettingsRepository $repository;
    private string $tmpDir;

    /**
     * Every {@see AuditLogger::logAdminAction()} call the controller made,
     * recorded as [userId, action, resource, context] tuples (the recording
     * double the S-edge-006 acceptance names).
     *
     * @var list<array{0: string, 1: string, 2: string, 3: array<string, mixed>}>
     */
    private array $audits = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/phlix-hub-hubsettings-test-' . uniqid();
        mkdir($this->tmpDir, 0700, true);

        // Create a temporary config directory with minimal config files for testing.
        $configDir = $this->tmpDir . '/config';
        mkdir($configDir, 0700, true);

        // Minimal server.php with the allow-listed keys for getDefault().
        file_put_contents($configDir . '/server.php', '<?php return [
            "enrollment_ttl" => 604800,
        ];');

        // Minimal auth.php. NOTE the key names: `access_ttl`/`refresh_ttl` are
        // what AuthServicesProvider reads, and therefore what the dotted
        // allow-list keys must address.
        file_put_contents($configDir . '/auth.php', '<?php return [
            "access_ttl" => 3600,
            "refresh_ttl" => 604800,
        ];');

        // Use an in-memory SQLite-like mock approach via a mock Connection.
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $this->repository = new HubSettingsRepository($db, $configDir);
        $this->controller = new HubSettingsController($this->repository, $this->recordingAudit());
    }

    /**
     * An {@see AuditLogger} double that records instead of persisting: each
     * `logAdminAction()` call appends its arguments to {@see $audits}, so a
     * test can count the rows the controller wrote and read what they name.
     */
    private function recordingAudit(): AuditLogger
    {
        $audit = $this->createMock(AuditLogger::class);
        $audit->method('logAdminAction')->willReturnCallback(
            /** @param array<string, mixed> $context */
            function (string $userId, string $action, string $resource, array $context = []): void {
                $this->audits[] = [$userId, $action, $resource, $context];
            },
        );

        return $audit;
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function putRequest(array $settings, string $userId = 'admin-uuid-1'): Request
    {
        $request = new Request();
        $request->method = 'PUT';
        $request->path = '/api/v1/me/hub-settings';
        $request->userId = $userId;
        $request->body = ['settings' => $settings];

        return $request;
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        $files = glob($this->tmpDir . '/*');
        self::assertIsArray($files);
        foreach ($files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        @rmdir($this->tmpDir . '/config');
        @rmdir($this->tmpDir);
    }

    public function testSuccessfulPutRecordsOneAuditRowNamingTheChangedKeys(): void
    {
        $response = $this->controller->putSettings($this->putRequest([
            'server.enrollment_ttl' => 7200,
            'auth.access_ttl' => 1800,
        ]));

        self::assertSame(200, $response->statusCode);
        self::assertCount(1, $this->audits, 'a successful PUT records exactly one audit row');

        [$userId, $action, $resource, $context] = $this->audits[0];
        self::assertSame('admin-uuid-1', $userId, 'the row names the acting admin');
        self::assertSame('hub.settings_updated', $action);
        self::assertSame('hub-settings', $resource);
        self::assertSame(
            ['server.enrollment_ttl', 'auth.access_ttl'],
            $context['keys'] ?? null,
            'the row names the keys that changed',
        );
    }

    /**
     * S-edge-007 (finding phlix-hub-edge-060): a `server.arr.*.url` write must
     * be DISTINGUISHABLE in the trail from any other setting change — the
     * finding's whole vector is that pointing an arr URL at an attacker host
     * shipped the env API key with zero signal an operator could spot. The
     * cure names the URL change with its OWN action and a dedicated key list,
     * so the row reads "the arr backend moved" without parsing the generic
     * keys context.
     */
    public function testPutNamingAnArrUrlKeyRecordsTheDedicatedUrlChangeAction(): void
    {
        $response = $this->controller->putSettings($this->putRequest([
            'server.arr.sonarr.url' => 'https://arr.example.com:8989',
            'auth.access_ttl' => 1800,
        ]));

        self::assertSame(200, $response->statusCode);
        self::assertCount(1, $this->audits);

        [$userId, $action, $resource, $context] = $this->audits[0];
        self::assertSame('admin-uuid-1', $userId);
        self::assertSame(
            'hub.settings_updated.arr_url',
            $action,
            'a change that touches an arr URL gets its own action name, not the generic one',
        );
        self::assertSame('hub-settings', $resource);
        self::assertSame(
            ['server.arr.sonarr.url'],
            $context['url_keys'] ?? null,
            'the row names exactly which URL keys moved',
        );
        self::assertSame(
            ['server.arr.sonarr.url', 'auth.access_ttl'],
            $context['keys'] ?? null,
            'the full changed-key list still rides the row',
        );
    }

    /**
     * A PUT that changes NO arr URL must keep the generic action — the
     * dedicated name is the discriminator, so an ordinary settings write can
     * never be mistaken for the credential-bearing URL move (and vice versa).
     */
    public function testPutWithoutAnArrUrlKeyKeepsTheGenericAction(): void
    {
        $response = $this->controller->putSettings($this->putRequest([
            'server.enrollment_ttl' => 7200,
        ]));

        self::assertSame(200, $response->statusCode);
        self::assertCount(1, $this->audits);

        [, $action, , $context] = $this->audits[0];
        self::assertSame('hub.settings_updated', $action);
        self::assertArrayNotHasKey(
            'url_keys',
            $context,
            'no URL keys means no url_keys field — the generic row is untouched',
        );
    }

    public function testPutWithUnknownKeyRecordsNoAuditRow(): void
    {
        $response = $this->controller->putSettings($this->putRequest([
            'server.enrollment_ttl' => 7200,
            'not.a.real.key' => 1,
        ]));

        self::assertSame(400, $response->statusCode);
        self::assertSame([], $this->audits, 'a rejected PUT leaves no audit row');
    }

    public function testPutWithWrongValueTypeRecordsNoAuditRow(): void
    {
        $response = $this->controller->putSettings($this->putRequest([
            'auth.access_ttl' => 'not-an-int',
        ]));

        self::assertSame(400, $response->statusCode);
        self::assertSame([], $this->audits, 'a rejected PUT leaves no audit row');
    }

    public function testPutWithValueOutsideSchemaBoundsRecordsNoAuditRow(): void
    {
        // 299 < the auth.access_ttl minimum of 300 — the bounds law rejects it
        // and the trail must stay silent: events, not attempts.
        $response = $this->controller->putSettings($this->putRequest([
            'auth.access_ttl' => 299,
        ]));

        self::assertSame(400, $response->statusCode);
        self::assertSame([], $this->audits, 'a rejected PUT leaves no audit row');
    }

    public function testPutWithEmptyPayloadRecordsNoAuditRow(): void
    {
        $response = $this->controller->putSettings($this->putRequest([]));

        self::assertSame(400, $response->statusCode);
        self::assertSame([], $this->audits, 'a rejected PUT leaves no audit row');
    }

    public function testGetSettingsContainsMeta(): void
    {
        // Reset the static cache before each test.
        $reflector = new \ReflectionClass(HubSettingsController::class);
        $prop = $reflector->getProperty('schemaMeta');
        $prop->setValue(null, null);

        $request = new Request();
        $response = $this->controller->getSettings($request);

        self::assertSame(200, $response->statusCode);

        $body = json_decode($response->body, true);
        self::assertIsArray($body);
        self::assertTrue($body['success']);
        self::assertArrayHasKey('data', $body);
        $data = Narrow::arr($body['data']);
        self::assertArrayHasKey('meta', $data);
        self::assertIsArray($data['meta']);
    }

    public function testSchemaMetaReturnsNonEmptyMap(): void
    {
        // Reset the static cache.
        $reflector = new \ReflectionClass(HubSettingsController::class);
        $prop = $reflector->getProperty('schemaMeta');
        $prop->setValue(null, null);

        $meta = HubSettingsController::schemaMeta();

        self::addToAssertionCount(1);
        self::assertNotEmpty($meta, 'schemaMeta() must return a non-empty map');
    }

    public function testSchemaMetaForEnrollmentTtlHasRequiredFields(): void
    {
        // Reset the static cache.
        $reflector = new \ReflectionClass(HubSettingsController::class);
        $prop = $reflector->getProperty('schemaMeta');
        $prop->setValue(null, null);

        $meta = HubSettingsController::schemaMeta();

        self::assertArrayHasKey('server.enrollment_ttl', $meta);
        $entry = $meta['server.enrollment_ttl'];

        self::assertArrayHasKey('label', $entry);
        self::assertSame('Enrollment token TTL', $entry['label']);

        self::assertArrayHasKey('helpText', $entry);
        self::assertNotEmpty($entry['helpText']);

        self::assertArrayHasKey('tier', $entry);
        self::assertSame('standard', $entry['tier']);

        self::assertArrayHasKey('group', $entry);
        self::assertSame('server', $entry['group']);

        self::assertArrayHasKey('minimum', $entry);
        self::assertSame(60.0, $entry['minimum']);

        self::assertArrayHasKey('maximum', $entry);
        self::assertSame(2592000.0, $entry['maximum']);

        self::assertArrayHasKey('default', $entry);
        self::assertSame(604800, $entry['default']);

        // LIVE, not boot-only: EnrollmentJwtService::effectiveTtl() calls
        // getEffective('server.enrollment_ttl') on every mint
        // (src/Hub/EnrollmentJwtService.php:73), so an override applies to the
        // next enrollment with no restart. Asserting `true` here would be
        // asserting that we lie to the operator in the UI.
        self::assertArrayHasKey('restart', $entry);
        self::assertFalse($entry['restart']);

        self::assertArrayHasKey('secret', $entry);
        self::assertFalse($entry['secret']);
    }

    /**
     * Every PUT-settable key must be renderable.
     *
     * `SettingsPage.vue` builds its tabs and field list EXCLUSIVELY from the
     * `meta` block (`tabs`/`tabKeys` are computed from `serverMeta`), so an
     * allow-listed key with no schema entry — or with no `group` — is settable
     * over the API yet invisible in the UI. Replaces the old single-key
     * `logger.level` enum assertion with the general contract, which also
     * catches allow-list ↔ schema drift.
     */
    public function testEveryAllowedKeyHasRenderableSchemaMeta(): void
    {
        // Reset the static cache.
        $reflector = new \ReflectionClass(HubSettingsController::class);
        $prop = $reflector->getProperty('schemaMeta');
        $prop->setValue(null, null);

        $meta = HubSettingsController::schemaMeta();

        foreach (array_keys(HubSettingsRepository::ALLOWED_KEYS) as $key) {
            self::assertArrayHasKey($key, $meta, "allow-listed key '{$key}' has no schema meta");

            $entry = $meta[$key];
            self::assertIsString($entry['group'] ?? null, "'{$key}' needs a group or it renders on no tab");
            self::assertNotSame('', $entry['group'], "'{$key}' needs a non-empty group");
            self::assertIsString($entry['label'] ?? null, "'{$key}' needs a label");
            self::assertNotEmpty($entry['helpText'] ?? null, "'{$key}' needs helpText (§3.4 per-option help)");
            self::assertContains($entry['tier'] ?? null, ['standard', 'advanced'], "'{$key}' needs a valid tier");
        }
    }
}
