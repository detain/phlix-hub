<?php

/**
 * Phlix hub component: Commands.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Console\Commands;

use Phlix\Hub\Common\Database\ConnectionPool;
use Phlix\Hub\Common\Database\MigrationRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use Workerman\MySQL\Connection;

/**
 * `migrate` — apply the hub database migrations under `migrations/*.sql`.
 *
 * Thin console wrapper around {@see MigrationRunner}: it runs the same
 * tracking-table-gated apply loop that `scripts/run-migrations.php` uses,
 * renders a human summary, and maps the result to a process exit code.
 *
 * S-hub-once-26: the apply phase is serialised through the SAME server-wide
 * advisory lock the script holds — GET_LOCK('phlix_hub_migrations') taken on
 * the very connection the runner will use, with the same fail-closed-on-
 * ambiguity arms (a timeout expiry returns 0, a lock error returns NULL, an
 * erroring statement throws; all three refuse to apply). MySQL advisory
 * locks are server-wide, so this path and `scripts/run-migrations.php`
 * serialize against each other only because both use these identical lock
 * name and timeout values: a second applier (two containers racing on boot,
 * an operator's `bin/phlix migrate` beside a starting one, or two operators)
 * waits for the first to finish instead of interleaving DDL and
 * `migrations`-ledger writes. The lock is released in a finally, and MySQL
 * drops it when the holding session ends regardless, so a crash can never
 * strand it.
 *
 * The runner is built lazily through an injected factory so constructing
 * this command — e.g. for `bin/phlix list` — never opens a database
 * connection. The factory (and therefore the connection) is only invoked
 * inside {@see self::execute()}.
 *
 * @package Phlix\Hub\Console\Commands
 *
 * @since 0.6.0
 */
#[AsCommand(name: 'migrate', description: 'Apply database migrations (migrations/*.sql)')]
final class MigrateCommand extends Command
{
    /**
     * Lock name + timeout shared verbatim with `scripts/run-migrations.php`:
     * GET_LOCK is server-wide, so identical values are what make the two
     * applier paths mutually exclusive.
     */
    private const string LOCK_NAME = 'phlix_hub_migrations';
    private const int LOCK_TIMEOUT_SECONDS = 300;

    /** @var \Closure(): MigrationRunner */
    private \Closure $runnerFactory;

    /** @var \Closure(): Connection */
    private \Closure $lockConnectionFactory;

    /**
     * @param callable(): MigrationRunner  $runnerFactory         Lazy factory producing a configured
     *                                                            {@see MigrationRunner}. Invoked only
     *                                                            inside {@see self::execute()} so that
     *                                                            constructing the command (and `list`)
     *                                                            opens no database connection.
     * @param (callable(): Connection)|null $lockConnectionFactory Lazy provider of the connection the
     *                                                            advisory lock is taken on. Defaults to
     *                                                            the memoised `ConnectionPool::getConnection('mysql')`
     *                                                            — the very object `bin/phlix`'s runner
     *                                                            factory resolves — so GET_LOCK, the
     *                                                            runner's DDL and RELEASE_LOCK all share
     *                                                            one MySQL session (advisory locks are
     *                                                            session-scoped). Tests inject a
     *                                                            recording double to pin the discipline.
     */
    public function __construct(callable $runnerFactory, ?callable $lockConnectionFactory = null)
    {
        parent::__construct();
        $this->runnerFactory = \Closure::fromCallable($runnerFactory);
        $this->lockConnectionFactory = \Closure::fromCallable(
            $lockConnectionFactory ?? static fn(): Connection => ConnectionPool::getConnection('mysql'),
        );
    }

    /**
     * Apply pending migrations under the serialising advisory lock and
     * render a summary.
     *
     * Mirrors `scripts/run-migrations.php` — including the HUB-5.1 exit
     * verdict SSOT: every verdict routes through
     * {@see MigrationRunner::exitCodeFor()} / the
     * {@see MigrationRunner::EXIT_SUCCESS}/{@see MigrationRunner::EXIT_FAILURE}
     * constants (whose values are identical to `Command::SUCCESS`/
     * `Command::FAILURE`), so the two entry points can never drift apart:
     * - empty migrations directory → "No SQL migrations found…", exit 0
     *   (no lock is taken — there is nothing to serialize);
     * - lock not acquired within the timeout / GET_LOCK erroring →
     *   refusal, exit 1 WITHOUT applying (S-hub-once-26);
     * - a runner failure → "<error>Migration failed: …</error>", exit 1;
     * - nothing pending → "All migrations already applied…", exit 0;
     * - otherwise one "Applied: <file>" line per newly applied migration
     *   followed by "Migrations complete (N applied).", exit 0.
     *
     * The lock is always dropped in a `finally`, including on the runner-
     * failure path, with session teardown as the backstop.
     *
     * A statement error whose driver errno is on the runner's closed
     * idempotent list never reaches this method as a failure — the runner
     * skips-and-logs it (S159 law), and the file records normally.
     */
    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $runner = ($this->runnerFactory)();

        $files = $runner->discoverFiles();
        if ($files === []) {
            $output->writeln('No SQL migrations found.');

            return MigrationRunner::EXIT_SUCCESS;
        }

        // S-hub-once-26: single-applier advisory lock (see the class
        // docblock). A timeout expiry returns 0 and a lock error returns
        // NULL — both are treated as "not acquired", so this never applies
        // migrations on lock ambiguity; an erroring statement dies in the
        // catch below (ERRMODE_EXCEPTION on the driver).
        $lock = ($this->lockConnectionFactory)();
        $lockAcquired = false;
        try {
            /** @var mixed $lockResult */
            $lockResult = $lock->query(
                'SELECT GET_LOCK(:lock_name, :lock_timeout) AS acquired',
                ['lock_name' => self::LOCK_NAME, 'lock_timeout' => self::LOCK_TIMEOUT_SECONDS],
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
        } catch (Throwable $e) {
            $output->writeln(
                '<error>Could not evaluate GET_LOCK(\'' . self::LOCK_NAME . '\'): ' . $e->getMessage() . '</error>',
            );

            return MigrationRunner::EXIT_FAILURE;
        }

        if (!$lockAcquired) {
            $output->writeln(
                '<error>Another migration applier still holds GET_LOCK(\'' . self::LOCK_NAME . '\') after '
                . self::LOCK_TIMEOUT_SECONDS . 's — refusing to apply concurrently.</error>',
            );

            return MigrationRunner::EXIT_FAILURE;
        }

        try {
            try {
                $ran = $runner->run();
            } catch (Throwable $e) {
                $output->writeln('<error>Migration failed: ' . $e->getMessage() . '</error>');

                return MigrationRunner::exitCodeFor($e);
            }
        } finally {
            // Best-effort release: even if this statement dies, MySQL frees
            // the lock when the holding session ends (process exit closes it).
            try {
                $lock->query(
                    'SELECT RELEASE_LOCK(:lock_name) AS released',
                    ['lock_name' => self::LOCK_NAME],
                );
            } catch (Throwable) {
                // Ignored — session teardown is the backstop.
            }
        }

        if ($ran === []) {
            $output->writeln('All migrations already applied. Nothing to do.');

            return MigrationRunner::EXIT_SUCCESS;
        }

        foreach ($ran as $filename) {
            $output->writeln('Applied: ' . $filename);
        }
        $output->writeln(sprintf('Migrations complete (%d applied).', count($ran)));

        return MigrationRunner::exitCodeFor(null);
    }
}
