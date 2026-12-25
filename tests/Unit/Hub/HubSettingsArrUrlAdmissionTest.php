<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Hub;

use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Hub\HubSettingsRepository;
use Phlix\Hub\Http\Controllers\HubSettingsController;
use Phlix\Hub\Http\Request;
use Phlix\Hub\Tests\Support\InMemoryHubSettingsConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Admission pins for the *arr base-URL settings (finding phlix-hub-edge-044,
 * step S-hub-edge-35).
 *
 * The law these pins hold: scheme + structural validation at the store
 * choke ({@see HubSettingsRepository::set()} via
 * {@see HubSettingsRepository::arrUrlAdmissionError()}), fail-loud with a
 * machine code and constant-citing prose; the host itself is trusted
 * verbatim so admin-intended-local (the boot defaults
 * `http://localhost:8989` / `http://localhost:7878`) and RFC1918/LAN
 * deployments keep working — which arm landed is recorded in the policy
 * docblock and re-asserted here by the accepted shapes below.
 *
 * @package Phlix\Hub\Tests\Unit\Hub
 */
final class HubSettingsArrUrlAdmissionTest extends TestCase
{
    private const SONARR = 'server.arr.sonarr.url';

    private const RADARR = 'server.arr.radarr.url';

    private InMemoryHubSettingsConnection $db;

    private HubSettingsRepository $repo;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->db   = new InMemoryHubSettingsConnection();
        $this->repo = new HubSettingsRepository($this->db);
    }

    // ----------------------------------------------------- policy constants

    public function testArrUrlSettingKeysAreExactlyTheTwoUrlKnobs(): void
    {
        self::assertSame(
            [self::SONARR, self::RADARR],
            HubSettingsRepository::ARR_URL_SETTING_KEYS,
            'the admission key list must cover exactly the url knobs — adding one'
            . ' for an enabled/other key would police non-URL values',
        );
        foreach (HubSettingsRepository::ARR_URL_SETTING_KEYS as $key) {
            self::assertArrayHasKey(
                $key,
                HubSettingsRepository::ALLOWED_KEYS,
                "ARR_URL_SETTING_KEYS entry {$key} must stay allow-listed",
            );
            self::assertSame(
                'string',
                HubSettingsRepository::ALLOWED_KEYS[$key],
                "{$key} is admitted by the URL policy on top of its plain string type",
            );
        }
    }

    public function testArrUrlAllowedSchemesAreHttpAndHttps(): void
    {
        self::assertSame(['http', 'https'], HubSettingsRepository::ARR_URL_ALLOWED_SCHEMES);
    }

    // --------------------------------------------------- policy: accepted

    /**
     * @return array<string, array{string}>
     */
    public static function admittedUrlProvider(): array
    {
        return [
            // The config/server.php boot defaults — the primary use-case.
            'loopback sonarr'        => ['http://localhost:8989'],
            'loopback radarr'        => ['http://localhost:7878'],
            // The arm we deliberately do NOT block: private LAN addressing.
            'rfc1918 with path'      => ['http://192.168.1.50:8989/sonarr'],
            'link-local'             => ['http://100.64.0.5:8989'],
            'ipv6 loopback bracketed' => ['http://[::1]:8989'],
            // Scheme comparison is case-insensitive (parse_url does not lowercase).
            'uppercase scheme'       => ['HTTP://Localhost:8989'],
            'https public host'      => ['https://arr.example.com'],
            // Path and query are operator business; admitted verbatim.
            'path and query'         => ['https://host.example/sub?q=1'],
            'no port'                => ['http://host'],
        ];
    }

    #[DataProvider('admittedUrlProvider')]
    public function testPolicyAdmitsIntendedShapes(string $value): void
    {
        self::assertNull(
            HubSettingsRepository::arrUrlAdmissionError(self::SONARR, $value),
            "intended arr URL shape must be admitted: {$value}",
        );
    }

    // --------------------------------------------------- policy: rejected

    /**
     * @return array<string, array{string, string}>
     */
    public static function rejectedUrlProvider(): array
    {
        return [
            'file scheme'         => ['file:///etc/passwd', 'arr_url_scheme_not_allowed'],
            'gopher scheme'       => ['gopher://169.254.169.254/x', 'arr_url_scheme_not_allowed'],
            'javascript scheme'   => ['javascript:alert(1)', 'arr_url_scheme_not_allowed'],
            'bare host:port'      => ['localhost:8989', 'arr_url_scheme_not_allowed'],
            'path only'           => ['/just/a/path', 'arr_url_scheme_not_allowed'],
            'bare word'           => ['not-a-url', 'arr_url_scheme_not_allowed'],
            'empty string'        => ['', 'arr_url_invalid'],
            'whitespace only'     => ['   ', 'arr_url_invalid'],
            'trailing whitespace' => ['http://host ', 'arr_url_invalid'],
            'leading whitespace'  => [' http://host', 'arr_url_invalid'],
            'empty host'          => ['http://', 'arr_url_invalid'],
            'unparseable port'    => ['http://host:abc', 'arr_url_invalid'],
            'zero port'           => ['http://host:0', 'arr_url_invalid'],
            'userinfo embedded'   => ['https://user:pass@host', 'arr_url_invalid'],
            'fragment'            => ['http://host#frag', 'arr_url_invalid'],
            // Embedded whitespace/control bytes: parse_url() folds them into
            // the host instead of refusing (verdict S-hub-edge-35-r1 evidence
            // — all four ACCEPTED before the no-whitespace/control arm), so
            // they must convict at admission. Bytes built with chr() so the
            // fixture is explicit, not rendered prose.
            'embedded CRLF'       => ['http://ho' . chr(13) . chr(10) . 'st:8989', 'arr_url_invalid'],
            'embedded LF'         => ['http://local' . chr(10) . 'host:8989', 'arr_url_invalid'],
            'embedded TAB'        => ['http://ho' . chr(9) . 'st', 'arr_url_invalid'],
            'internal space'      => ['http://host' . chr(32) . '123', 'arr_url_invalid'],
        ];
    }

    #[DataProvider('rejectedUrlProvider')]
    public function testPolicyRejectsOffLawShapesWithCodeAndConstantProse(string $value, string $code): void
    {
        $error = HubSettingsRepository::arrUrlAdmissionError(self::RADARR, $value);

        self::assertIsString($error, "off-law arr URL must be refused: {$value}");
        self::assertStringContainsString(
            '[' . $code . ']',
            $error,
            'rejection must carry its machine code, greppable in logs',
        );
        self::assertStringContainsString(self::RADARR, $error, 'rejection must name the key');
        self::assertStringContainsString(
            'ARR_URL',
            $error,
            'rejection prose must cite the governing constants',
        );
    }

    public function testPolicyRejectsNonStringProposals(): void
    {
        // The is_string arm: the PUT controller type-checks first, but the
        // store law stands on its own for direct writers.
        self::assertIsString(
            HubSettingsRepository::arrUrlAdmissionError(self::SONARR, 42),
            'a non-string proposal must be refused by the policy',
        );
        self::assertIsString(
            HubSettingsRepository::arrUrlAdmissionError(self::SONARR, null),
            'null must be refused by the policy',
        );
    }

    // ------------------------------------------------------ set() choke

    public function testSetRefusesInvalidArrUrlBeforeAnyWrite(): void
    {
        $thrown = null;
        try {
            $this->repo->set(self::SONARR, 'file:///etc/passwd', 'string');
        } catch (\InvalidArgumentException $e) {
            $thrown = $e;
        }

        self::assertNotNull($thrown, 'set() must fail loud, not store, an off-law arr URL');
        self::assertStringContainsString('arr_url_scheme_not_allowed', $thrown->getMessage());

        // Nothing reached the store — not even an attempted statement.
        self::assertSame([], $this->db->rows);
        self::assertSame([], $this->db->statements);
    }

    public function testSetPersistsAdmittedArrUrlThroughTheNormalUpsert(): void
    {
        $this->repo->set(self::RADARR, 'http://192.168.1.50:7878', 'string');

        self::assertCount(1, $this->db->statements);
        self::assertStringStartsWith('INSERT INTO hub_settings', $this->db->statements[0]);
        self::assertArrayHasKey(self::RADARR, $this->db->rows);
        self::assertSame('string', $this->db->rows[self::RADARR]['value_type']);
        self::assertStringContainsString(
            'http://192.168.1.50:7878',
            $this->db->rows[self::RADARR]['setting_value'],
        );
    }

    public function testAdjacentArrBoolKeyIsNotUrlPoliced(): void
    {
        // Scope law: exact key match — the enabled twin of the policed key
        // must persist normally.
        $this->repo->set('server.arr.sonarr.enabled', true, 'bool');

        self::assertArrayHasKey('server.arr.sonarr.enabled', $this->db->rows);
    }

    // ---------------------------------------------------- PUT admission

    /** @param array<string, mixed> $settings Raw PUT payload map (junk allowed on purpose). */
    private function put(array $settings): \Phlix\Hub\Http\Response
    {
        $controller    = new HubSettingsController($this->repo, $this->createMock(AuditLogger::class));
        $request       = new Request();
        $request->method = 'PUT';
        $request->path   = '/api/v1/admin/settings';
        $request->userId = 'admin-1';
        $request->body   = ['settings' => $settings];

        return $controller->putSettings($request);
    }

    public function testPutRefusesInvalidArrUrlAtAdmissionAndStoresNothing(): void
    {
        $thrown = null;
        try {
            $this->put([self::SONARR => 'gopher://169.254.169.254/x']);
        } catch (\InvalidArgumentException $e) {
            $thrown = $e;
        }

        self::assertNotNull(
            $thrown,
            'a PUT proposing an off-law arr URL must fail loud at the store choke',
        );
        self::assertStringContainsString('arr_url_scheme_not_allowed', $thrown->getMessage());
        self::assertSame([], $this->db->rows, 'the off-law URL must never reach the store');
    }

    public function testPutAcceptsAdmittedArrUrlAndEchoesIt(): void
    {
        $response = $this->put([self::RADARR => 'http://localhost:7878']);

        self::assertSame(200, $response->statusCode);
        self::assertArrayHasKey(self::RADARR, $this->db->rows);

        $body = json_decode($response->body, true);
        self::assertIsArray($body);
        self::assertArrayHasKey('success', $body);
        self::assertTrue($body['success']);
        $data = $body['data'] ?? null;
        self::assertIsArray($data);
        $settings = $data['settings'] ?? null;
        self::assertIsArray($settings);
        self::assertSame('http://localhost:7878', $settings[self::RADARR]);
    }
}
