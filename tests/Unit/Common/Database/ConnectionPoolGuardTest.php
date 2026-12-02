<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Common\Database;

use Phlix\Hub\Common\Database\ConfigException;
use Phlix\Hub\Common\Database\ConnectionPool;
use Phlix\Hub\Tests\Support\InMemoryHubSettingsConnection;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

/**
 * Minor 37 — the uninitialised pool must fail fast with ONE descriptive
 * exception, not the old warning-level mess (`include ''` died as
 * `ValueError: Path cannot be empty`, a message that names a language
 * construct rather than the missing bootstrap step).
 *
 * The happy path (init() first, then resolution) is exercised by every suite
 * using ConnectionPoolTestControl; the legs here pin the guard's CONTRACT —
 * a miss without init throws with its own exception naming the fix, while an
 * already-memoised name keeps short-circuiting (the priming seam the suites
 * legitimately use). The static state is
 * snapshotted and restored (random executionOrder: a leaked mutation would
 * hand later suites a wrong pool — same contract as the control trait).
 *
 * @package Phlix\Hub\Tests\Unit\Common\Database
 */
final class ConnectionPoolGuardTest extends TestCase
{
    public function testGetConnectionBeforeInitThrowsDescriptiveRuntimeException(): void
    {
        $this->withUninitialisedPool(static function (): void {
            try {
                ConnectionPool::getConnection('mysql');
                self::fail('uninitialised pool must not resolve a connection');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('before', $e->getMessage());
                self::assertStringContainsString('ConnectionPool::init(', $e->getMessage());
            }
        });
    }

    public function testMemoisedNameShortCircuitsWithoutConfigPath(): void
    {
        // The guard sits inside the MISS branch: a primed memo (the seam
        // ConnectionPoolTestControl documents) still resolves without ever
        // consulting the path. The vendored Connection DIALS in its
        // constructor, so the sentinel is the repo's own in-memory double.
        $sentinel = new InMemoryHubSettingsConnection();
        self::assertSame($sentinel, $this->withUninitialisedPool(function () use ($sentinel) {
            self::poolConnections()->setValue(null, ['mysql' => $sentinel]);
            return ConnectionPool::getConnection('mysql');
        }), 'memoised connection must be returned despite the empty path');
    }

    public function testUnknownPoolNameThrowsConfigExceptionNamingThePool(): void
    {
        // phlix-hub-edge-048: with a config path SET (so the init guard above
        // does not fire) but a name the config does not define, the old code
        // read $config[$name] blind — a raw undefined-key warning, a null
        // coerced on, and a silent fall-through to pool_enabled=false. The
        // named ConfigException replaces that with one descriptive throw that
        // names the bad pool and lists the pools that DO exist. The config
        // path is uniqid-derived rather than tempnam-based: tempnam creates a
        // real 0-byte base file that appending '.php' would orphan in /tmp.
        $configFile = sys_get_temp_dir() . '/hubpool_' . uniqid('cfg', true) . '.php';
        file_put_contents(
            $configFile,
            "<?php\nreturn ['mysql' => ['pool_enabled' => false, 'pool_size' => 8]];\n"
        );

        try {
            $this->withUninitialisedPool(
                static function (): void {
                    try {
                        ConnectionPool::getConnection('does_not_exist');
                        self::fail('an unknown pool name must throw, not fall through silently');
                    } catch (ConfigException $e) {
                        self::assertStringContainsString('does_not_exist', $e->getMessage());
                        self::assertStringContainsString('mysql', $e->getMessage());
                    }
                },
                $configFile
            );
        } finally {
            unlink($configFile);
        }
    }

    public function testNonArrayConfigThrowsConfigException(): void
    {
        // A config file that returns something other than an array (an
        // accidental `return;`, a parse artifact) must fail loud the same way
        // rather than letting `!array_key_exists` run against a non-array.
        // uniqid-derived (see note above) so no 0-byte tempnam base leaks.
        $configFile = sys_get_temp_dir() . '/hubpool_' . uniqid('cfg', true) . '.php';
        file_put_contents($configFile, "<?php\nreturn null;\n");

        try {
            $this->withUninitialisedPool(
                static function (): void {
                    try {
                        ConnectionPool::getConnection('mysql');
                        self::fail('a non-array config must throw');
                    } catch (ConfigException $e) {
                        self::assertStringContainsString('must return an array', $e->getMessage());
                    }
                },
                $configFile
            );
        } finally {
            unlink($configFile);
        }
    }

    private static function poolConnections(): ReflectionProperty
    {
        $property = (new \ReflectionClass(ConnectionPool::class))->getProperty('connections');
        $property->setAccessible(true);
        return $property;
    }

    /**
     * Run $body with the pool's statics forced to the never-init'd state,
     * restoring every one of them afterwards (also on failure — PHPUnit runs
     * the restore from the finally block before the exception propagates).
     *
     * @template T
     * @param callable(): T $body
     * @return T
     */
    private function withUninitialisedPool(callable $body, string $configPathValue = ''): mixed
    {
        $configPath = new ReflectionProperty(ConnectionPool::class, 'configPath');
        $instance = new ReflectionProperty(ConnectionPool::class, 'instance');
        $connections = new ReflectionProperty(ConnectionPool::class, 'connections');

        /** @var string $savedConfig */
        $savedConfig = $configPath->getValue();
        /** @var ConnectionPool|null $savedInstance */
        $savedInstance = $instance->getValue();
        /** @var array<string, mixed> $savedConnections */
        $savedConnections = $connections->getValue();

        $configPath->setValue(null, $configPathValue);
        $instance->setValue(null, null);
        $connections->setValue(null, []);

        try {
            return $body();
        } finally {
            $configPath->setValue(null, $savedConfig);
            $instance->setValue(null, $savedInstance);
            $connections->setValue(null, $savedConnections);
        }
    }
}
