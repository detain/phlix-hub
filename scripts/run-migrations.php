<?php

/**
 * Apply every SQL migration in `migrations/` against the hub database.
 *
 * Wraps {@see \Phlix\Hub\Common\Database\MigrationRunner}. The runner
 * tracks applied migrations in a `migrations` table and is therefore
 * idempotent: re-running this script after a successful apply is a
 * no-op. Set the `HUB_DB_*` environment variables to point at the
 * target database before invoking.
 *
 * HUB-5.1 (bug #12, S159 port): the exit verdict is single-sourced
 * through {@see MigrationRunner::exitCodeFor()} + the EXIT_* constants,
 * and a statement error whose driver errno is on the closed idempotent
 * list (already-applied object) is skipped-and-logged inside the runner
 * instead of failing the file — so a half-migrated database can no
 * longer redden every boot while a genuine failure still exits 1.
 * `HUB_MIGRATIONS_DIR` overrides the migrations directory (used by the
 * exit-code integration harness to plant scratch migrations; deliberately
 * NOT the server's `PHLIX_MIGRATIONS_DIR`, so a host running both products
 * cannot misdirect this one).
 *
 * S-hub-once-26: the apply phase is serialised through MySQL's
 * GET_LOCK('phlix_hub_migrations') held on this very connection. A second
 * applier (two containers racing on boot, or an operator's
 * `bin/phlix migrate` beside a starting one) waits for the first to
 * finish instead of interleaving DDL and `migrations`-ledger writes; if the
 * lock is not free within the timeout the script fails loudly WITHOUT
 * applying. The lock is released in a finally, and MySQL drops it when the
 * holding session ends regardless, so a crash can never strand it.
 *
 * @package Phlix\Hub
 */

declare(strict_types=1);

use Phlix\Hub\Common\Database\ConnectionPool;
use Phlix\Hub\Common\Database\MigrationRunner;

require_once __DIR__ . '/../vendor/autoload.php';

$configPath = __DIR__ . '/../config/database.php';
ConnectionPool::init($configPath);

$db = ConnectionPool::getConnection('mysql');
$migrationsDir = __DIR__ . '/../migrations';
$dirOverride = getenv('HUB_MIGRATIONS_DIR');
if (is_string($dirOverride) && $dirOverride !== '') {
    $migrationsDir = $dirOverride;
}

$runner = new MigrationRunner($db, $migrationsDir);

$files = $runner->discoverFiles();
if ($files === []) {
    echo "No SQL migrations found in {$migrationsDir}.\n";
    exit(MigrationRunner::EXIT_SUCCESS);
}

// S-hub-once-26: single-applier advisory lock (see the class docblock). A
// timeout expiry returns 0 and a lock error returns NULL — both are treated
// as "not acquired", so this never applies migrations on lock ambiguity.
$lockName = 'phlix_hub_migrations';
$lockTimeoutSeconds = 300;
$lockAcquired = false;
try {
    /** @var mixed $lockResult */
    $lockResult = $db->query(
        "SELECT GET_LOCK('{$lockName}', {$lockTimeoutSeconds}) AS acquired",
    );
    if (is_array($lockResult)) {
        /** @var mixed $lockRow */
        $lockRow = reset($lockResult);
        // GET_LOCK returns 1/0 (and NULL on error); the driver may surface it
        // as int or string depending on emulate-prepares, so both literals
        // are accepted and anything else — NULL, 0, '0' — means "not held".
        $lockAcquired = is_array($lockRow)
            && (($lockRow['acquired'] ?? null) === '1' || ($lockRow['acquired'] ?? null) === 1);
    }
} catch (\Throwable $e) {
    fwrite(STDERR, "Could not evaluate GET_LOCK('{$lockName}'): " . $e->getMessage() . "\n");
    exit(MigrationRunner::EXIT_FAILURE);
}

if (!$lockAcquired) {
    fwrite(
        STDERR,
        "Another migration applier still holds GET_LOCK('{$lockName}') after "
        . "{$lockTimeoutSeconds}s — refusing to apply concurrently.\n",
    );
    exit(MigrationRunner::EXIT_FAILURE);
}

try {
    try {
        $ran = $runner->run();
    } catch (\Throwable $e) {
        fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
        exit(MigrationRunner::exitCodeFor($e));
    }
} finally {
    // Best-effort release: even if this statement dies, MySQL frees the
    // lock when the holding session ends (script exit closes it).
    try {
        $db->query("SELECT RELEASE_LOCK('{$lockName}') AS released");
    } catch (\Throwable) {
        // Ignored — session teardown is the backstop.
    }
}

if ($ran === []) {
    echo "All migrations already applied. Nothing to do.\n";
    exit(MigrationRunner::EXIT_SUCCESS);
}

foreach ($ran as $filename) {
    echo "Applied: {$filename}\n";
}
echo "Migrations complete (" . count($ran) . " applied).\n";
exit(MigrationRunner::exitCodeFor(null));
