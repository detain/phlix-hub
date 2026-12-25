<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Common\Database;

use Phlix\Hub\Common\Database\ConnectionPool;
use Phlix\Hub\Common\Database\PhlixMySQLConnection;
use Phlix\Hub\Common\Database\PooledMySQLConnection;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Throwable;
use Workerman\MySQL\Connection;

/**
 * phlix-hub-edge-020 — config-seam tests for the dispatch switch inside
 * ConnectionPool::getConnection().
 *
 * The switch is one config read plus one branch: `pool_enabled` picks
 * {@see PooledMySQLConnection} (the coroutine pool front, which deliberately
 * never dials in its constructor) over {@see PhlixMySQLConnection} (the
 * single mutex-serialised socket, which DOES dial — the vendored Connection
 * constructor calls connect()), `pool_size` is clamped (`> 0 ? size : 8`,
 * non-numeric falling to the default 8), and whichever arm wins is memoised
 * per config name. {@see ConnectionPoolGuardTest} pins the guards AROUND
 * this code; this file pins the DISPATCH itself:
 *
 *  - enabled arm → exactly PooledMySQLConnection (class assertion, no socket);
 *  - disabled arm → the single-socket class, proven WITHOUT a live MySQL:
 *    it is the only dispatch target that opens a socket inside its own
 *    constructor, so the dead-port PDOException is itself the class proof —
 *    its stack frames name PhlixMySQLConnection. A mutation flipping the
 *    branch hands back a socket-free pooled front here and reddens the leg
 *    by returning where the dial must throw;
 *  - clamp matrix 0 / -1 / '8' pinned to maxSize 8 via poolStats();
 *  - the same config name twice resolves to the identical instance — the
 *    memo every priming suite rests on.
 *
 * The pool's statics are snapshotted and restored around every leg (random
 * executionOrder: a leaked mutation would hand later suites a wrong pool —
 * same contract as ConnectionPoolGuardTest and ConnectionPoolTestControl).
 *
 * @package Phlix\Hub\Tests\Unit\Common\Database
 */
final class ConnectionPoolDispatchTest extends TestCase
{
    public function testEnabledArmReturnsThePooledFront(): void
    {
        // pool_enabled=true must land on PooledMySQLConnection. The exact-
        // class assertion (not just instanceof) is what reddens a branch
        // flip: the swapped arm would construct the dialing single-socket
        // class instead, which throws here against the dead port below.
        $got = $this->resolveMysqlPool(['pool_enabled' => true, 'pool_size' => 4]);

        self::assertSame(PooledMySQLConnection::class, get_class($got));
    }

    public function testDisabledArmConstructsTheSingleSocketClassWithoutALiveMysql(): void
    {
        // The disabled arm cannot hand back an inspectable instance without
        // a live MySQL — its constructor dials. That dial is the seam:
        // PhlixMySQLConnection is the ONLY dispatch target that opens a
        // socket in its own constructor, so a PDOException whose frames
        // name it proves the branch was taken, and no real server is
        // trusted for the assertion. Port 1 is root-reserved on Linux, so
        // the loopback connect is refused immediately instead of hanging.
        $thrown = null;
        try {
            $this->withMysqlPoolBlock(
                ['pool_enabled' => false, 'port' => 1],
                static function (): void {
                    ConnectionPool::getConnection('mysql');
                }
            );
        } catch (\PDOException $e) {
            $thrown = $e;
        }

        // The instanceof guard (not assertNotNull) is what narrows for
        // PHPStan 9 and Psalm: PHPUnit's fail() is `: never` in its real
        // signature, so the throw arm proves $thrown non-null downstream
        // without needing a phpstan-phpunit type-specifying extension.
        if (!$thrown instanceof \PDOException) {
            self::fail(
                'the disabled arm must construct the dialing single-socket class;'
                    . ' a socket-free return means the dispatch branch flipped'
            );
        }
        $classes = self::traceClasses($thrown);
        self::assertContains(
            PhlixMySQLConnection::class,
            $classes,
            'the dial must originate from PhlixMySQLConnection, the single-socket arm'
        );
        self::assertNotContains(
            PooledMySQLConnection::class,
            $classes,
            'the pooled front never dials; its appearance in the trace would mean the switch flipped'
        );
    }

    /**
     * Clamp matrix: a pool_size that is present but not usable as a positive
     * int falls back to the default 8, and a numeric string is parsed into
     * the int the pool actually gets. Removing the `> 0` clamp would leak 0
     * (and -1) into the pool front, where max(1, size) silently degrades the
     * worker to a one-connection pool — 1, not 8, reddens those legs.
     *
     * @return array<string, array{0: mixed}>
     */
    public static function poolSizeClampMatrix(): array
    {
        return [
            'zero clamps to the default'      => [0],
            'negative clamps to the default'  => [-1],
            'numeric string is parsed to int' => ['8'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('poolSizeClampMatrix')]
    public function testPoolSizeClampMatrix(mixed $poolSize): void
    {
        $got = $this->resolveMysqlPool(['pool_enabled' => true, 'pool_size' => $poolSize]);

        self::assertInstanceOf(PooledMySQLConnection::class, $got);
        self::assertSame(
            8,
            $got->poolStats()['maxSize'],
            'pool_size ' . var_export($poolSize, true) . ' must land on maxSize 8'
        );
    }

    public function testSameConfigNameMemoisesToTheIdenticalInstance(): void
    {
        // Both calls must sit inside ONE window: the memo is the static
        // $connections array the seam clears on entry, so the second
        // getConnection() short-circuits on the first call's instance. A
        // broken memo re-constructs (a different object — and for the
        // disabled arm, re-dials).
        $this->withMysqlPoolBlock(
            ['pool_enabled' => true, 'pool_size' => 4],
            static function (): void {
                $first  = ConnectionPool::getConnection('mysql');
                $second = ConnectionPool::getConnection('mysql');

                self::assertSame(
                    $first,
                    $second,
                    'a repeat lookup of the same config name must return the memoised instance'
                );
            }
        );
    }

    /**
     * Resolve `mysql` through the dispatch with $block as its config.
     *
     * @param array<string, mixed> $block
     */
    private function resolveMysqlPool(array $block): Connection
    {
        return $this->withMysqlPoolBlock(
            $block,
            static fn(): Connection => ConnectionPool::getConnection('mysql')
        );
    }

    /**
     * Write a single-pool config file for `mysql` from $block over the valid
     * credential base, run $body with the pool's statics pointed at it (empty
     * memo, no instance), and restore every static afterwards — the same
     * snapshot/restore contract the guard test keeps under random
     * executionOrder. The file is uniqid-derived rather than tempnam-based
     * (tempnam's 0-byte base file would be orphaned by the '.php' append).
     *
     * @template T
     *
     * @param array<string, mixed> $block
     * @param callable(): T        $body
     *
     * @return T
     */
    private function withMysqlPoolBlock(array $block, callable $body): mixed
    {
        $configFile = sys_get_temp_dir() . '/hubdispatch_' . uniqid('cfg', true) . '.php';
        file_put_contents(
            $configFile,
            "<?php\nreturn ['mysql' => "
                . var_export(array_merge([
                    'host'     => '127.0.0.1',
                    'port'     => 3306,
                    'user'     => 'dispatch-user',
                    'password' => 'dispatch-pass',
                    'database' => 'dispatch-db',
                ], $block), true)
                . "];\n"
        );

        $configPath  = new ReflectionProperty(ConnectionPool::class, 'configPath');
        $instance    = new ReflectionProperty(ConnectionPool::class, 'instance');
        $connections = new ReflectionProperty(ConnectionPool::class, 'connections');

        /** @var string $savedConfig */
        $savedConfig = $configPath->getValue();
        /** @var ConnectionPool|null $savedInstance */
        $savedInstance = $instance->getValue();
        /** @var array<string, mixed> $savedConnections */
        $savedConnections = $connections->getValue();

        $configPath->setValue(null, $configFile);
        $instance->setValue(null, null);
        $connections->setValue(null, []);

        try {
            return $body();
        } finally {
            $configPath->setValue(null, $savedConfig);
            $instance->setValue(null, $savedInstance);
            $connections->setValue(null, $savedConnections);
            unlink($configFile);
        }
    }

    /**
     * The class names present in $e's call-stack frames.
     *
     * @return list<string>
     */
    private static function traceClasses(Throwable $e): array
    {
        $classes = [];
        foreach ($e->getTrace() as $frame) {
            if (isset($frame['class']) && is_string($frame['class'])) {
                $classes[] = $frame['class'];
            }
        }

        return $classes;
    }
}
