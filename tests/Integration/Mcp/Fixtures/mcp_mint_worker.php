<?php

/**
 * Concurrent-minter fixture for the MCP standing-token ceiling
 * (S-identity-024, finding hub-identity-027).
 *
 * Run as an ISOLATED child php process (one per racing mint) by
 * `McpTokenCeilingRealDbTest::testTwoParallelMintsAtTheBoundaryLandExactlyOne`
 * ({@see \Phlix\Hub\Tests\Integration\Mcp\McpTokenCeilingRealDbTest}).
 * Each process opens its OWN real {@see Connection} — a distinct MySQL session —
 * and fires ONE {@see McpTokenService::mint()} at the SAME user whose ACTIVE
 * count has been seeded to exactly one slot below the ceiling. PHPUnit/PHP is
 * single-threaded per process, so REAL concurrency comes from separate OS
 * processes (each its own InnoDB transaction) rather than coroutines — the
 * child-process idiom established by
 * {@see \Phlix\Hub\Tests\Integration\Common\RateLimit\Fixtures\concurrent_hit_worker.php}.
 *
 * A bounded busy-wait barrier (a shared future start-epoch passed as argv,
 * spun on `microtime()` — NO blocking sleep) lines the two mints up so their
 * guarded INSERTs overlap in time and actually contend on the one user's
 * standing-token range.
 *
 * The child never catches the ceiling exception into a silent zero: it prints
 * the OUTCOME VERDICT the parent counts.
 *
 * Usage: php mcp_mint_worker.php <userId> <tokenName> <startEpoch>
 * Reads DB coords from HUB_TEST_DB_{HOST,PORT,USER,PASSWORD,NAME}.
 * Prints `landed` when the mint wrote its row, `refused` when the guarded
 * INSERT matched nothing (McpTokenLimitExceededException), and `err:<message>`
 * on any other failure.
 */

declare(strict_types=1);

require dirname(__DIR__, 4) . '/vendor/autoload.php';

use Phlix\Hub\Mcp\McpScopes;
use Phlix\Hub\Mcp\McpTokenLimitExceededException;
use Phlix\Hub\Mcp\McpTokenService;
use Workerman\MySQL\Connection;

$userId     = (string) ($argv[1] ?? '');
$tokenName  = (string) ($argv[2] ?? 'race');
$startEpoch = (float) ($argv[3] ?? 0.0);

if ($userId === '') {
    fwrite(STDERR, "err:bad-args\n");
    exit(2);
}

try {
    $db = new Connection(
        (string) getenv('HUB_TEST_DB_HOST'),
        (int) (getenv('HUB_TEST_DB_PORT') ?: '3306'),
        (string) getenv('HUB_TEST_DB_USER'),
        (string) getenv('HUB_TEST_DB_PASSWORD'),
        (string) getenv('HUB_TEST_DB_NAME'),
    );

    $service = new McpTokenService($db);

    // Bounded busy-wait barrier so both mints begin contending together.
    // Pure microtime spin (no blocking sleep) with a hard ceiling so a stray
    // clock never wedges the child.
    $ceiling = microtime(true) + 5.0;
    while ($startEpoch > microtime(true) && microtime(true) < $ceiling) {
        // spin
    }

    try {
        $service->mint($userId, $tokenName, McpScopes::all());
    } catch (McpTokenLimitExceededException) {
        echo "refused\n";
        exit(0);
    }

    echo "landed\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, 'err:' . $e->getMessage() . "\n");
    exit(1);
}
