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
use Phlix\Hub\Common\Database\PooledMySQLConnection;
use Phlix\Hub\Tests\Support\InMemoryHubSettingsConnection;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Workerman\MySQL\Connection;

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
 * Fixture note (phlix-hub-edge-020): the `withUninitialisedPool()` seam and
 * the write-a-config-file helper here are the guard-side shape of the same
 * seam {@see ConnectionPoolDispatchTest} uses to drive the dispatch switch.
 * This file owns the guards AROUND the branch (init, pool name, credential
 * block); the sibling file owns the branch itself (enabled/disabled arm,
 * pool_size clamp, memoisation). Keep the two seams' snapshot/restore
 * contract in step when either changes.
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

    /**
     * phlix-hub-edge-030: the credential block was read through blind casts —
     * `(string) $connConfig['host']`, `(int) ...['port']` and the same for
     * user/password/database, with no presence or type test. A pool missing
     * host raised raw undefined-index warnings and dialled on an empty host;
     * a non-string user/password coerced onward into the credentials. Each
     * required key is now checked before anything is cast, and the throw names
     * the pool AND the key — the same contract as the pool-name guard above.
     *
     * Each leg is [override, dropKey, expectedKey]: a valid block is built,
     * `override` merged over it, then `dropKey` (when non-null) removed — so a
     * "missing" leg omits the key entirely while a "malformed" leg leaves it
     * present but wrong-typed. `expectedKey` is the key the message must name.
     *
     * @return array<string, array{0: array<string, mixed>, 1: string|null, 2: string}>
     */
    public static function malformedPoolBlocks(): array
    {
        return [
            'missing host'          => [[], 'host', 'host'],
            'missing port'          => [[], 'port', 'port'],
            'missing user'          => [[], 'user', 'user'],
            'missing password'      => [[], 'password', 'password'],
            'missing database'      => [[], 'database', 'database'],
            'non-string user'       => [['user' => 42], null, 'user'],
            'non-string password'   => [['password' => ['secret']], null, 'password'],
            'non-string host'       => [['host' => 1.5], null, 'host'],
            'non-numeric port'      => [['port' => 'not-a-port'], null, 'port'],
        ];
    }

    /**
     * @param array<string, mixed> $override   Values merged over the valid block.
     * @param string|null          $dropKey    Key to remove after merging, or null.
     * @param string               $expectedKey The key the message must name.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('malformedPoolBlocks')]
    public function testMalformedPoolBlockThrowsConfigExceptionNamingPoolAndKey(
        array $override,
        ?string $dropKey,
        string $expectedKey
    ): void {
        $block = array_merge([
            'host'         => '127.0.0.1',
            'port'         => 3306,
            'user'         => 'pool-user',
            'password'     => 'pool-pass',
            'database'     => 'pool-db',
            'pool_enabled' => true,
        ], $override);
        if ($dropKey !== null) {
            unset($block[$dropKey]);
        }

        $this->poolBlockLeg(
            $block,
            static function (ConfigException $e) use ($expectedKey): void {
                // Names the pool ("mysql") AND the offending key.
                self::assertStringContainsString('mysql', $e->getMessage());
                self::assertStringContainsString($expectedKey, $e->getMessage());
            }
        );
    }

    public function testValidPoolBlockResolvesUnchanged(): void
    {
        // Acceptance's "valid configs unchanged" leg: a full block must sail
        // through the new guards. pool_enabled=true routes to
        // PooledMySQLConnection, which deliberately never calls the parent
        // constructor and opens no socket until a query leases one — so this
        // proves the happy path WITHOUT dialling MySQL.
        $this->poolBlockLeg(
            [
                'host'         => '127.0.0.1',
                'port'         => 3306,
                'user'         => 'pool-user',
                'password'     => 'pool-pass',
                'database'     => 'pool-db',
                'pool_enabled' => true,
            ],
            null,
            static function (Connection $got): void {
                self::assertInstanceOf(PooledMySQLConnection::class, $got);
            }
        );
    }

    /**
     * Write a single-pool config file for `mysql`, run getConnection('mysql')
     * inside the uninitialised-pool seam, and assert either the ConfigException
     * the malformed legs expect ($onThrow) or the resolved connection the
     * happy leg expects ($onResolve). The throw legs never reach a constructor,
     * so nothing dials.
     *
     * @param array<string, mixed>      $block
     * @param (callable(ConfigException): void)|null $onThrow
     * @param (callable(Connection): void)|null      $onResolve
     */
    private function poolBlockLeg(array $block, ?callable $onThrow, ?callable $onResolve = null): void
    {
        $configFile = sys_get_temp_dir() . '/hubpool_' . uniqid('cfg', true) . '.php';
        file_put_contents(
            $configFile,
            "<?php\nreturn ['mysql' => " . var_export($block, true) . "];\n"
        );

        try {
            $this->withUninitialisedPool(
                static function () use ($onThrow, $onResolve): void {
                    try {
                        $got = ConnectionPool::getConnection('mysql');
                        if ($onThrow !== null) {
                            self::fail('a malformed pool block must throw ConfigException');
                        }
                        if ($onResolve !== null) {
                            $onResolve($got);
                        }
                    } catch (ConfigException $e) {
                        if ($onThrow === null) {
                            self::fail('a valid pool block must not throw: ' . $e->getMessage());
                        }
                        $onThrow($e);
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
