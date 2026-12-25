<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Hub;

use InvalidArgumentException;
use JsonException;
use Phlix\Hub\Hub\HubSettingsRepository;
use Phlix\Hub\Tests\Support\InMemoryHubSettingsConnection;
use Phlix\Hub\Tests\Support\TempLoggerCapture;
use Phlix\Shared\Database\UpsertSyntax;
use Phlix\Shared\Settings\SettingsCodec;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see HubSettingsRepository}.
 *
 * The M-32 suite pins the v0.57 codec adoption: the retired private arms
 * are byte-paired against the shared kernel across the whole grammar
 * (the HUB-JSON-F14 legacy-pin idiom), the kernel keeps the hub's strict
 * posture against the server's silent variant, and the twins' absence
 * from the class is held by tripwires.
 *
 * Rotated at the v0.60.0 re-vendor (S-shared-19, 2026-12-11): off-
 * vocabulary valueTypes now owe the kernel's InvalidArgumentException in
 * both directions, and malformed or beyond-ceiling json decode owes a
 * JsonException where the retired arms nulled. The hub read path accepts
 * that loud-fail posture per the kernel's disclosed relay row; the
 * in-vocabulary byte-pairing law is unchanged.
 *
 * @package Phlix\Hub\Tests\Unit\Hub
 */
final class HubSettingsRepositoryTest extends TestCase
{
    use TempLoggerCapture;

    private function repo(Connection $db, ?string $configDir = null): HubSettingsRepository
    {
        return new HubSettingsRepository($db, $configDir);
    }

    /** A connection whose store holds no override rows at all. */
    private function noRowsDb(): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);
        return $db;
    }

    // ------------------------------------------------------------ getOverride

    public function testGetOverrideReturnsDecodedValueWhenRowExists(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            ['setting_value' => '3600', 'value_type' => 'int'],
        ]);

        $repo = $this->repo($db);
        $result = $repo->getOverride('auth.access_ttl');

        self::assertNotNull($result);
        self::assertSame(3600, $result['value']);
        self::assertSame('int', $result['value_type']);
    }

    public function testGetOverrideReturnsNullWhenNoRow(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = $this->repo($db);
        self::assertNull($repo->getOverride('auth.access_ttl'));
    }

    public function testGetOverrideDecodesBoolTrue(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            ['setting_value' => '1', 'value_type' => 'bool'],
        ]);

        $repo = $this->repo($db);
        $result = $repo->getOverride('some.bool_key');

        self::assertNotNull($result);
        self::assertTrue($result['value']);
    }

    public function testGetOverrideDecodesBoolFalse(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            ['setting_value' => '0', 'value_type' => 'bool'],
        ]);

        $repo = $this->repo($db);
        $result = $repo->getOverride('some.bool_key');

        self::assertNotNull($result);
        self::assertFalse($result['value']);
    }

    public function testGetOverrideDecodesFloat(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            ['setting_value' => '3.14', 'value_type' => 'float'],
        ]);

        $repo = $this->repo($db);
        $result = $repo->getOverride('some.float_key');

        self::assertNotNull($result);
        self::assertSame(3.14, $result['value']);
    }

    public function testGetOverrideDecodesJson(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            ['setting_value' => '{"foo":"bar"}', 'value_type' => 'json'],
        ]);

        $repo = $this->repo($db);
        $result = $repo->getOverride('some.json_key');

        self::assertNotNull($result);
        self::assertSame(['foo' => 'bar'], $result['value']);
    }

    public function testGetOverrideDefaultsToStringType(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            ['setting_value' => 'hello', 'value_type' => null],
        ]);

        $repo = $this->repo($db);
        $result = $repo->getOverride('some.string_key');

        self::assertNotNull($result);
        self::assertSame('hello', $result['value']);
        self::assertSame('string', $result['value_type']);
    }

    // --------------------------------------------------------- getAllOverrides

    public function testGetAllOverridesReturnsKeyedMap(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            ['setting_key' => 'auth.access_ttl', 'setting_value' => '3600', 'value_type' => 'int'],
            ['setting_key' => 'auth.refresh_ttl', 'setting_value' => '86400', 'value_type' => 'int'],
        ]);

        $repo = $this->repo($db);
        $result = $repo->getAllOverrides();

        self::addToAssertionCount(1);
        self::assertSame(3600, $result['auth.access_ttl']);
        self::assertSame(86400, $result['auth.refresh_ttl']);
    }

    public function testGetAllOverridesReturnsEmptyArrayWhenNoRows(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = $this->repo($db);
        self::assertSame([], $repo->getAllOverrides());
    }

    public function testGetAllOverridesSkipsMalformedRows(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            ['setting_key' => 'auth.access_ttl', 'setting_value' => '3600', 'value_type' => 'int'],
            ['setting_key' => null, 'setting_value' => 'x', 'value_type' => 'string'], // malformed
            ['setting_key' => 'auth.refresh_ttl', 'setting_value' => '86400', 'value_type' => 'int'],
        ]);

        $repo = $this->repo($db);
        $result = $repo->getAllOverrides();

        self::assertCount(2, $result);
        self::assertArrayHasKey('auth.access_ttl', $result);
        self::assertArrayHasKey('auth.refresh_ttl', $result);
    }

    // --------------------------------------------------------------- set

    public function testSetUsesUpsert(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())
            ->method('query')
            ->with(
                self::stringStartsWith('INSERT INTO hub_settings'),
                self::isArray()
            );

        $repo = $this->repo($db);
        $repo->set('auth.access_ttl', 3600, 'int');
    }

    // ----------------------------------------------------------- getDefault

    public function testGetDefaultReadsFromConfigFile(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]); // no overrides

        // Use realpath to get correct config path from test file location
        $configDir = realpath(__DIR__ . '/../../../config');
        self::assertNotFalse($configDir, 'config directory should exist');
        $repo = $this->repo($db, $configDir);
        $result = $repo->getDefault('auth.access_ttl');

        // auth.php has access_ttl defined - value depends on env vars
        self::assertNotNull($result);
    }

    public function testGetDefaultReturnsNullForUnknownKey(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = $this->repo($db, __DIR__ . '/../../../config');
        self::assertNull($repo->getDefault('nonexistent.file.key'));
    }

    public function testGetDefaultReturnsNullForUnknownFile(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = $this->repo($db, __DIR__ . '/../../../config');
        self::assertNull($repo->getDefault('unknownfile.some_key'));
    }

    public function testGetDefaultReturnsNullForEmptyKey(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = $this->repo($db, __DIR__ . '/../../../config');
        self::assertNull($repo->getDefault(''));
    }

    public function testGetDefaultNavigatesNestedKeys(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = $this->repo($db, __DIR__ . '/../../../config');
        // server.php has nested 'arr' key with 'sonarr' containing 'api_key' (empty string in dev config)
        $result = $repo->getDefault('server.arr.sonarr.api_key');
        // The nested navigation works - value is empty string from config
        self::assertSame('', $result);
    }

    // --------------------------------------------------------- getEffective

    public function testGetEffectiveReturnsOverrideWhenPresent(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnOnConsecutiveCalls(
            [['setting_value' => '7200', 'value_type' => 'int']], // getOverride call
        );

        $repo = $this->repo($db);
        $result = $repo->getEffective('auth.access_ttl');

        self::assertSame(7200, $result);
    }

    public function testGetEffectiveFallsBackToDefaultWhenNoOverride(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnOnConsecutiveCalls(
            [], // getOverride returns null (no override)
        );

        $repo = $this->repo($db, __DIR__ . '/../../../config');
        $result = $repo->getEffective('auth.access_ttl');

        // Should fall back to config default
        self::assertNotNull($result);
    }

    // ----------------------------------------------------- getEffectiveMany

    public function testGetEffectiveManyReturnsValuesAndOverriddenList(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnOnConsecutiveCalls(
            [ // getAllOverrides
                ['setting_key' => 'auth.access_ttl', 'setting_value' => '7200', 'value_type' => 'int'],
            ],
        );

        $repo = $this->repo($db, __DIR__ . '/../../../config');
        $keys = ['auth.access_ttl', 'auth.refresh_ttl'];
        $result = $repo->getEffectiveMany($keys);

        self::assertArrayHasKey('values', $result);
        self::assertArrayHasKey('overridden', $result);
        self::assertSame(7200, $result['values']['auth.access_ttl']);
        self::assertContains('auth.access_ttl', $result['overridden']);
        self::assertNotContains('auth.refresh_ttl', $result['overridden']);
    }

    public function testGetEffectiveManyReturnsDefaultsWhenNotOverridden(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]); // no overrides

        $repo = $this->repo($db, __DIR__ . '/../../../config');
        $keys = ['auth.access_ttl'];
        $result = $repo->getEffectiveMany($keys);

        self::assertSame([], $result['overridden']);
        self::assertArrayHasKey('auth.access_ttl', $result['values']);
    }

    // -------------------- config include failure logging (finding phlix-hub-once-036)

    /**
     * Acceptance (S-once-014): a config file that exists but whose include
     * fails (yields false — PHP cannot distinguish a read failure from a
     * literal `return false`) must announce itself at error level, naming
     * the file path and the null-default fallback, instead of degrading
     * silently like an absent file. The per-file cache leg pins that the
     * announcement is once per file per repository, not once per read.
     */
    public function testAFailingConfigIncludeLogsAnErrorNamingTheFileAndFallback(): void
    {
        $dir = sys_get_temp_dir() . '/phlix-hub-once014-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0700, true), 'scratch config dir must be creatable');
        $path = $dir . '/broken.php';
        self::assertIsInt(file_put_contents($path, '<?php return false;'));

        $this->startLoggerCapture();
        try {
            $repo = $this->repo($this->noRowsDb(), $dir);
            self::assertNull($repo->getDefault('broken.any_key'));
            self::assertNull($repo->getDefault('broken.again_key'), 'second read rides the cache');

            $log = $this->capturedLoggerOutput();
            self::assertStringContainsString('ERROR', $log, 'the announce must be error-level');
            self::assertStringContainsString($path, $log, 'the line must name the failing file');
            self::assertStringContainsString('include failed', $log);
            self::assertStringContainsString('falling back to a null default', $log, 'the line must name the fallback');
            self::assertSame(
                1,
                substr_count($log, 'include failed'),
                'the cache must collapse repeat reads to one line per file'
            );
        } finally {
            $this->stopLoggerCapture();
            @unlink($path);
            @rmdir($dir);
        }
    }

    /**
     * The sibling arm: the file includes fine but returns a non-array —
     * same error-level announce, naming the returned type so an operator
     * can tell "broken" from "mis-shaped".
     */
    public function testANonArrayConfigReturnLogsAnErrorNamingTheFileAndFallback(): void
    {
        $dir = sys_get_temp_dir() . '/phlix-hub-once014-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0700, true), 'scratch config dir must be creatable');
        $path = $dir . '/scalar.php';
        self::assertIsInt(file_put_contents($path, '<?php return "not an array";'));

        $this->startLoggerCapture();
        try {
            $repo = $this->repo($this->noRowsDb(), $dir);
            self::assertNull($repo->getDefault('scalar.any_key'));

            $log = $this->capturedLoggerOutput();
            self::assertStringContainsString('ERROR', $log, 'the announce must be error-level');
            self::assertStringContainsString($path, $log, 'the line must name the mis-shaped file');
            self::assertStringContainsString('returned string instead of an array', $log);
            self::assertStringContainsString('falling back to a null default', $log, 'the line must name the fallback');
        } finally {
            $this->stopLoggerCapture();
            @unlink($path);
            @rmdir($dir);
        }
    }

    /**
     * The negative leg: a genuinely absent config file is the normal
     * "unknown file" answer, not a broken deploy — it must stay silent,
     * or every typo'd allow-list probe would shout.
     */
    public function testAMissingConfigFileStillDegradesSilently(): void
    {
        $dir = sys_get_temp_dir() . '/phlix-hub-once014-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0700, true), 'scratch config dir must be creatable');

        $this->startLoggerCapture();
        try {
            self::assertNull($this->repo($this->noRowsDb(), $dir)->getDefault('nosuchfile.key'));

            self::assertSame('', $this->capturedLoggerOutput(), 'an absent file must not log');
        } finally {
            $this->stopLoggerCapture();
            @rmdir($dir);
        }
    }

    // -------------------------------------------------------- ALLOWED_KEYS

    public function testAllowedKeysContainsExpectedEntries(): void
    {
        self::assertArrayHasKey('server.enrollment_ttl', HubSettingsRepository::ALLOWED_KEYS);
        self::assertArrayHasKey('auth.access_ttl', HubSettingsRepository::ALLOWED_KEYS);
        self::assertArrayHasKey('auth.refresh_ttl', HubSettingsRepository::ALLOWED_KEYS);
        self::assertArrayHasKey('auth.signups_disabled', HubSettingsRepository::ALLOWED_KEYS);
    }

    /**
     * Live signup toggle, precedence leg 1: with NO `hub_settings` row the
     * effective value falls through to `config/auth.php`, which derives it
     * from HUB_SIGNUPS_ENABLED — the exact behavior the boot-time-only flag
     * had before the live gate existed.
     */
    public function testSignupsDisabledFallsBackToEnvDerivedDefaultWhenNoRow(): void
    {
        $previous = getenv('HUB_SIGNUPS_ENABLED');
        try {
            putenv('HUB_SIGNUPS_ENABLED=false');
            $closed = $this->repo($this->noRowsDb(), __DIR__ . '/../../../config')
                ->getEffective('auth.signups_disabled');
            self::assertTrue($closed, 'HUB_SIGNUPS_ENABLED=false must read as signups_disabled=true');

            putenv('HUB_SIGNUPS_ENABLED=true');
            $open = $this->repo($this->noRowsDb(), __DIR__ . '/../../../config')
                ->getEffective('auth.signups_disabled');
            self::assertFalse($open, 'HUB_SIGNUPS_ENABLED=true must read as signups_disabled=false');
        } finally {
            if ($previous === false) {
                putenv('HUB_SIGNUPS_ENABLED');
            } else {
                putenv('HUB_SIGNUPS_ENABLED=' . $previous);
            }
        }
    }

    /**
     * Live signup toggle, precedence leg 2: the stored override row wins over
     * whatever the env said — this is the whole point of the live toggle
     * (flip it from the admin UI, effective on the next request).
     */
    public function testSignupsDisabledOverrideRowBeatsEnvDefault(): void
    {
        $previous = getenv('HUB_SIGNUPS_ENABLED');
        try {
            putenv('HUB_SIGNUPS_ENABLED=true'); // env says OPEN

            $db = $this->createMock(Connection::class);
            $db->method('query')->willReturn([
                ['setting_value' => '1', 'value_type' => 'bool'],
            ]);

            $effective = $this->repo($db, __DIR__ . '/../../../config')
                ->getEffective('auth.signups_disabled');
            self::assertTrue($effective, 'an override row must close signups even when env opens them');
        } finally {
            if ($previous === false) {
                putenv('HUB_SIGNUPS_ENABLED');
            } else {
                putenv('HUB_SIGNUPS_ENABLED=' . $previous);
            }
        }
    }

    public function testDeniedKeysContainsSecrets(): void
    {
        self::assertContains('auth.secret', HubSettingsRepository::DENIED_KEYS);
        self::assertContains('server.hub_base_url', HubSettingsRepository::DENIED_KEYS);
        self::assertContains('server.tls_enabled', HubSettingsRepository::DENIED_KEYS);
    }

    // ------------------------------------------------- M-32 codec adoption pins

    /**
     * The value_type grammar the M-32 guards walk: the five named types
     * plus four off-vocabulary shapes. Since v0.60.0 (S-shared-19) the
     * named types owe byte-identity with the retired arms while the
     * off-vocabulary shapes owe the kernel's strict rejection — the
     * pre-v0.60.0 "default arm answers identically" law is retired.
     */
    private const CODEC_TYPES = ['string', 'int', 'bool', 'float', 'json', '', 'unknown', 'BOOL', 'Json'];

    /** The five named types the v0.60.0 kernel vocabulary accepts. */
    private const CODEC_VOCAB = ['string', 'int', 'bool', 'float', 'json'];

    /**
     * The malformed json docs whose retired silent-null outcome the strict
     * arm (v0.60.0, S-shared-19) replaces with a JsonException — the exact
     * measured set from the leg-by-leg probe logged in
     * /tmp/opencode/phlix-plate-1211/gates/P3-codec-probe.log (2026-12-11).
     */
    private const JSON_STRICT_DECODE_REJECTIONS = ['TRUE', 'False', 'yes', '007', 'abc', '', 'garbage{', '{"a":}', 'é'];

    /**
     * The kernel's off-vocabulary rejection message verbatim (S-shared-19):
     * phrased here once so a future rewording reddens every strict leg and
     * forces a conscious re-pin instead of a silent drift.
     */
    private static function unknownTypeRejection(string $type): string
    {
        return sprintf(
            'Unknown settings valueType "%s"; the codec vocabulary is exactly string|int|bool|float|json.',
            $type
        );
    }

    /**
     * `HubSettingsRepository`'s private encode() arm verbatim, as it shipped
     * until v0.57 leg M-32 (deleted from the class; reproduced here the way
     * SharedJsonDelegationTest keeps its legacy bodies). Golden bytes are
     * pinned against the kernel — never against an implementation.
     *
     * @param mixed $value Value to encode.
     */
    private static function retiredHubEncode(mixed $value, string $valueType): string
    {
        return match ($valueType) {
            'bool'  => ($value ? '1' : '0'),
            'int'   => (string) (int) (is_numeric($value) ? $value : 0),
            'float' => (string) (float) (is_numeric($value) ? $value : 0),
            'json'  => json_encode($value, JSON_THROW_ON_ERROR),
            default => is_scalar($value) ? (string) $value : json_encode($value, JSON_THROW_ON_ERROR),
        };
    }

    /** `HubSettingsRepository`'s private decode() arm verbatim (pre M-32). */
    private static function retiredHubDecode(string $raw, string $valueType): mixed
    {
        return match ($valueType) {
            'bool'  => $raw === '1' || strtolower($raw) === 'true',
            'int'   => (int) $raw,
            'float' => (float) $raw,
            'json'  => json_decode($raw, true),
            default => $raw,
        };
    }

    /**
     * Outcome tag for one codec call: the result's var_export, or the
     * exception class and message. From v0.60.0 the pinned grammar covers
     * JsonException (the json arms) AND InvalidArgumentException (the
     * S-shared-19 off-vocabulary rejection); any other Throwable is a bug
     * and must surface as a test error, so nothing else is caught here.
     *
     * @param callable(): mixed $call
     *
     * @return array{0: string, 1: string}
     */
    private static function codecOutcome(callable $call): array
    {
        try {
            return ['ok', var_export($call(), true)];
        } catch (JsonException | InvalidArgumentException $e) {
            return ['throw', get_class($e) . ':' . $e->getMessage()];
        }
    }

    public function testTheKernelIsByteIdenticalToTheRetiredHubEncodeArms(): void
    {
        $values = [
            'true' => true,
            'false' => false,
            'int0' => 0,
            'int1' => 1,
            'intneg' => -2,
            'str0' => '0',
            'str1' => '1',
            'abc' => 'abc',
            'empty' => '',
            'float' => 2.7,
            'strFloat' => '2.7',
            'strJunkNum' => '2.7x',
            'null' => null,
            'emptyArr' => [],
            'list' => [1, 2],
            'map' => ['a' => 1, 'b' => 'テスト'],
            'nested' => ['x' => ['y' => [true, null]]],
            'obj' => new \stdClass(),
            'infMap' => ['v' => INF],
            'badUtf8' => "\xB1\x31",
            'intMax' => PHP_INT_MAX,
            'sciStr' => '-1.5e3',
        ];

        $cases = 0;
        $strictLegs = 0;
        foreach (self::CODEC_TYPES as $type) {
            foreach ($values as $name => $value) {
                $cases++;
                $kernel = self::codecOutcome(
                    static fn(): string => SettingsCodec::encode($value, $type)
                );

                if (!in_array($type, self::CODEC_VOCAB, true)) {
                    // S-shared-19 (v0.60.0): an off-vocabulary type raises the
                    // kernel's rejection in both directions — every leg of the
                    // uniform message measured in gates/P3-codec-probe.log.
                    $strictLegs++;
                    self::assertSame(
                        'throw|InvalidArgumentException:' . self::unknownTypeRejection($type),
                        $kernel[0] . '|' . $kernel[1],
                        "encode(type={$type}, value={$name}) escaped the strict-arm law."
                    );
                    continue;
                }

                $legacy = self::codecOutcome(
                    static fn(): string => self::retiredHubEncode($value, $type)
                );
                self::assertSame(
                    $legacy[0] . '|' . $legacy[1],
                    $kernel[0] . '|' . $kernel[1],
                    "encode(type={$type}, value={$name}) drifted across the M-32 adoption."
                );
            }
        }

        self::assertGreaterThanOrEqual(180, $cases, 'corpus shrank — the parity proof is going vacuous');
        self::assertSame(
            88,
            $strictLegs,
            'off-vocabulary encode corpus moved — the strict-arm count is pinned, not counted around'
        );
    }

    public function testTheKernelIsByteIdenticalToTheRetiredHubDecodeArms(): void
    {
        $raws = [
            '1', '0', 'true', 'TRUE', 'False', 'yes', '5', '-3', '007', '5.7', '2e3',
            'abc', '', '{"a":1}', '[1,2]', 'null', 'garbage{', '{"a":}', 'é', '1e999', '0.0',
        ];

        $cases = 0;
        $strictLegs = 0;
        $nullToThrow = 0;
        foreach (self::CODEC_TYPES as $type) {
            foreach ($raws as $raw) {
                $cases++;
                $kernel = self::codecOutcome(
                    static fn(): mixed => SettingsCodec::decode($raw, $type)
                );

                if (!in_array($type, self::CODEC_VOCAB, true)) {
                    $strictLegs++;
                    self::assertSame(
                        'throw|InvalidArgumentException:' . self::unknownTypeRejection($type),
                        $kernel[0] . '|' . $kernel[1],
                        "decode(type={$type}) escaped the strict-arm law."
                    );
                    continue;
                }

                $legacy = self::codecOutcome(
                    static fn(): mixed => self::retiredHubDecode($raw, $type)
                );

                if ($type === 'json' && in_array($raw, self::JSON_STRICT_DECODE_REJECTIONS, true)) {
                    // S-shared-19: the strict json arm replaces the retired
                    // silent null for exactly the measured malformed set.
                    $nullToThrow++;
                    self::assertSame(
                        'ok|NULL',
                        $legacy[0] . '|' . $legacy[1],
                        "retired json arm must stay a silent-null replica for raw={$raw}"
                    );
                    self::assertSame(
                        'throw|JsonException:Syntax error',
                        $kernel[0] . '|' . $kernel[1],
                        "decode(json, raw={$raw}) must surface the strict rejection."
                    );
                    continue;
                }

                self::assertSame(
                    $legacy[0] . '|' . $legacy[1],
                    $kernel[0] . '|' . $kernel[1],
                    "decode(type={$type}) drifted across the M-32 adoption."
                );
            }
        }

        self::assertGreaterThanOrEqual(180, $cases, 'corpus shrank — the parity proof is going vacuous');
        self::assertSame(
            84,
            $strictLegs,
            'off-vocabulary decode corpus moved — the strict-arm count is pinned, not counted around'
        );
        self::assertSame(9, $nullToThrow, 'silent-null-to-rejection json set moved — rotate only from a measured red');
    }

    /**
     * S-shared-19 depth arm (v0.60.0): the json decode path enforces the
     * kernel's 512-level inbound ceiling. The retired arm silently nulled a
     * beyond-ceiling document; the kernel raises instead — and a within-
     * ceiling document still round-trips byte-identically. Both legs
     * measured in gates/P3-codec-probe.log.
     */
    public function testTheJsonDepthCeilingTurnsSilentNullIntoStrictRejection(): void
    {
        $beyond = str_repeat('[', 600) . str_repeat(']', 600);
        $legacy = self::codecOutcome(static fn(): mixed => self::retiredHubDecode($beyond, 'json'));
        $kernel = self::codecOutcome(static fn(): mixed => SettingsCodec::decode($beyond, 'json'));

        self::assertSame(
            'ok|NULL',
            $legacy[0] . '|' . $legacy[1],
            'retired arm must stay a silent-null replica at depth'
        );
        self::assertSame(
            'throw|JsonException:Maximum stack depth exceeded',
            $kernel[0] . '|' . $kernel[1],
            'beyond-ceiling json must raise, not null.'
        );

        $within = str_repeat('[', 511) . '1' . str_repeat(']', 511);
        self::assertSame(
            self::retiredHubDecode($within, 'json'),
            SettingsCodec::decode($within, 'json'),
            'within-ceiling json must still round-trip identically.'
        );
    }

    /**
     * Risk-seam R1: the kernel ships the HUB's strict posture, never the
     * server's silent-'' variant. If a future kernel refactor folds the
     * strictness back out, this pin reddens and the server leg — not the
     * hub — is where the harmonization has to happen.
     */
    public function testTheServerSilentVariantIsTheDivergenceTheKernelRefuses(): void
    {
        $unencodable = ['v' => INF];
        self::assertSame('', (string) json_encode($unencodable), 'silent variant renders empty');

        $thrown = null;
        try {
            SettingsCodec::encode($unencodable, 'json');
        } catch (JsonException $e) {
            $thrown = $e;
        }
        self::assertInstanceOf(JsonException::class, $thrown, 'kernel must keep the strict json arm');
    }

    public function testTheRepositoryNoLongerDeclaresTheRetiredCodecArms(): void
    {
        $names = array_map(
            static fn(ReflectionMethod $method): string => $method->getName(),
            (new ReflectionClass(HubSettingsRepository::class))->getMethods()
        );

        self::assertNotContains('encode', $names, 'retired private encode arm re-materialised');
        self::assertNotContains('decode', $names, 'retired private decode arm re-materialised');
    }

    public function testTheRepositorySourceDelegatesEveryCodecSiteToTheKernel(): void
    {
        $file = (new ReflectionClass(HubSettingsRepository::class))->getFileName();
        self::assertIsString($file, 'reflection must locate the repository source');
        $src = file_get_contents((string) $file);
        self::assertIsString($src);

        self::assertSame(
            2,
            substr_count($src, 'SettingsCodec::decode($raw, $type)'),
            'both decode sites must call the kernel'
        );
        self::assertSame(
            1,
            substr_count($src, 'SettingsCodec::encode($value, $valueType)'),
            'the set() seam must call the kernel'
        );
        self::assertStringNotContainsString('self::encode', $src, 'no self::encode may survive');
        self::assertStringNotContainsString('self::decode', $src, 'no self::decode may survive');
        self::assertStringNotContainsString('private static function encode', $src);
        self::assertStringNotContainsString('private static function decode', $src);
    }

    public function testTheEncodeThrowCrossesTheSetSeamBeforeAnyWrite(): void
    {
        /** @var list<string> $issued */
        $issued = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function ($sql) use (&$issued): int {
                $issued[] = (string) $sql;

                return 1;
            }
        );

        try {
            $this->repo($db)->set('meta.test', ['v' => INF], 'json');
            self::fail('unencodable json must not write silently through set()');
        } catch (JsonException $e) {
            self::assertSame([], $issued, 'the kernel throw must fire before the upsert');
        }
    }

    // ------------------------------ named :param dialect (finding phlix-hub-tunnel-005)
    //
    // The hub-wide DB convention (AGENTS.md "DB" bullet) is named :param
    // placeholders ONLY: the vendored Connection::execute() feeds params
    // through bindMore()/PDO::bindParam(), which cannot bind a positional
    // list, so a '?'-bearing statement from this repository was broken SQL
    // against a real socket that no mock-based test could ever see. These
    // pins run the repository against the strict in-memory double, which
    // REJECTS '?' outright — the fake throwing on a reverted repository is
    // the regression half, the shape asserts are the grammar half.

    /** The repository's full statement roster against the strict fake. */
    private function strictFakeDb(): InMemoryHubSettingsConnection
    {
        return new InMemoryHubSettingsConnection();
    }

    public function testGetOverrideIssuesANamedPlaceholderSelect(): void
    {
        $db = $this->strictFakeDb();
        $db->rows['auth.access_ttl'] = [
            'setting_key'   => 'auth.access_ttl',
            'setting_value' => '3600',
            'value_type'    => 'int',
        ];

        $result = $this->repo($db)->getOverride('auth.access_ttl');

        self::assertNotNull($result, 'the strict fake must answer the repositorys named select');
        self::assertSame(3600, $result['value']);

        self::assertCount(1, $db->statements);
        self::assertStringContainsString('WHERE setting_key = :setting_key', $db->statements[0]);
        self::assertStringNotContainsString('?', $db->statements[0], 'no positional placeholder survived');
    }

    public function testSetIssuesANamedPlaceholderUpsertThatRoundTrips(): void
    {
        $db = $this->strictFakeDb();

        $this->repo($db)->set('auth.access_ttl', 3600, 'int');

        self::assertCount(1, $db->statements);
        $upsert = $db->statements[0];
        self::assertStringStartsWith('INSERT INTO hub_settings', $upsert);
        foreach ([':id', ':setting_key', ':setting_value', ':value_type'] as $marker) {
            self::assertStringContainsString($marker, $upsert, "upsert lost its named {$marker} slot");
        }

        self::assertStringNotContainsString('?', $upsert, 'no positional placeholder survived');
        self::assertStringContainsString(
            'AS new_row ON DUPLICATE KEY UPDATE',
            $upsert,
            'the alias-form upsert must stay on the pre-adapt authoring shape'
        );

        // Write/read have to agree through the strict fake (the double's own
        // law): a named insert with no named read could not persist silently.
        $roundTrip = $this->repo($db)->getEffective('auth.access_ttl');
        self::assertSame(3600, $roundTrip);
    }

    /**
     * adapt() rewrites only the AS new_row / new_row.<col> tokens — under the
     * MariaDB flavor the named :param slots must survive untouched, which is
     * what lets set() keep the adapt() call-shape while converting grammar.
     */
    public function testTheNamedUpsertSurvivesTheMariaDbFlavorRewrite(): void
    {
        $db = $this->strictFakeDb();
        UpsertSyntax::detect('10.6.18-MariaDB-0ubuntu0.22.04.1');
        try {
            $this->repo($db)->set('server.enrollment_ttl', 7200, 'int');

            self::assertCount(1, $db->statements);
            $upsert = $db->statements[0];
            self::assertStringContainsString('VALUES (:id, :setting_key, :setting_value, :value_type)', $upsert);
            self::assertStringContainsString('setting_value = VALUES(setting_value)', $upsert);
            self::assertStringContainsString('value_type = VALUES(value_type)', $upsert);
            self::assertStringNotContainsString('new_row', $upsert);
            self::assertStringNotContainsString('?', $upsert);

            self::assertSame(7200, $this->repo($db)->getEffective('server.enrollment_ttl'));
        } finally {
            UpsertSyntax::reset();
        }
    }

    public function testTheFakeRejectsPositionalPlaceholderSql(): void
    {
        $db = $this->strictFakeDb();

        try {
            $db->query('SELECT setting_value, value_type FROM hub_settings WHERE setting_key = ?', ['x']);
            self::fail("the strict fake accepted a '?'-bearing statement");
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('positional', $e->getMessage());
        }
    }

    public function testTheFakeRejectsNamedSqlCarriedByAPositionalParamList(): void
    {
        $db = $this->strictFakeDb();

        try {
            $db->query('SELECT setting_value, value_type FROM hub_settings WHERE setting_key = :setting_key', ['x']);
            self::fail('the strict fake accepted a positional param list under named SQL');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('setting_key', $e->getMessage());
        }
    }
}
