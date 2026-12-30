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
use Phlix\Hub\Console\Commands\Concerns\JsonOutput;
use Phlix\Hub\Requests\RequestManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use Workerman\MySQL\Connection;

use function array_key_exists;
use function count;
use function is_array;
use function reset;
use function sprintf;

/**
 * `requests:check-availability [--json]` — promote imported requests.
 *
 * S-hub-once-18: the observation site for the approved -> available
 * transition. Delegates to {@see RequestManager::checkAvailableRequests()},
 * which polls the configured Radarr/Sonarr backends and promotes every
 * approved request whose title is fully imported, funneling each promotion
 * through the notification sink (hub log + audit_logs stamp attributed to
 * the requesting member — its read path, GET /api/v1/me/audit-logs, is
 * ADMIN-gated). The member-visible surface of a promotion is the request
 * list status ('available'), not the audit read.
 *
 * Intended for an operator cron (the hub runs no internal scheduler for
 * this). Unconfigured or unreachable arr backends skip their media type
 * with a warning instead of failing the run; a completely unwired backend
 * therefore promotes nothing and still exits 0 — honestly, not silently:
 * the manager logged which sides were skipped. On ext-swoole hosts the
 * sweep is dispatched inside {@see \Swoole\Coroutine\run()} (r1 review,
 * critical): the CLI's arr transport is the coroutine-hooked Swoole HTTP
 * client, and dialing it from a plain CLI stack dies with an UNCATCHABLE
 * Swoole\Error (exit 255) before any of those degrade warnings can fire.
 * Only the warning arm below (rethrow after the scheduler drains) keeps
 * the run-failure contract honest; the warning promise above holds on
 * hosts that DO have arr configured, not only on unwired ones.
 *
 * Sweep scope is deliberately unbounded (r1 review, minor): every approved
 * row is matched on every run, and each backend catalog is pulled once per
 * sweep. Approved volume is small by product shape; a cap or cursor stays
 * deferred until row counts argue otherwise.
 *
 * The {@see RequestManager} is resolved lazily through the injected
 * factory, so `php bin/phlix list` works with no database available.
 *
 * S-edge-038 (phlix-hub-edge-056): the whole sweep runs under the server-wide
 * advisory lock `GET_LOCK('phlix_hub_availability_sweep', 0)` — a zero
 * timeout, so an overlapping cron run never queues behind the first: when
 * another process holds the lock this one prints a notice and exits 0 (a
 * skipped overlap is a no-op, not a failure; the holder is doing the same
 * idempotent sweep). Lock evaluation itself is fail-closed like `migrate`
 * (S-hub-once-26): a statement error or an unclassifiable verdict aborts the
 * run with FAILURE rather than sweeping unguarded — the verdict `0` is the
 * only "held by someone else" signal. RELEASE_LOCK runs in a `finally` on
 * every acquired path, and MySQL drops the lock when the session ends, so a
 * crash can never strand it. The lock connection is injected lazily exactly
 * like the manager factory (registration opens no socket) and defaults to
 * `ConnectionPool::getConnection('mysql')`.
 *
 * @package Phlix\Hub\Console\Commands
 */
#[AsCommand(
    name: 'requests:check-availability',
    description: 'Promote approved requests whose titles the arr backends report as imported',
)]
final class RequestsCheckAvailabilityCommand extends Command
{
    use JsonOutput;

    /**
     * Server-wide advisory lock serialising overlapping availability sweeps
     * (S-edge-038). Timeout 0: the cron cadence is the operator's, and a
     * still-running previous sweep means this tick has nothing to add —
     * refuse immediately instead of stacking runs against the arr backends.
     */
    private const string LOCK_NAME = 'phlix_hub_availability_sweep';
    private const int LOCK_TIMEOUT_SECONDS = 0;

    /** @var \Closure(): RequestManager Lazy factory for the backing manager. */
    private \Closure $managerFactory;

    /** @var \Closure(): Connection Lazy factory for the lock-holding connection. */
    private \Closure $lockConnectionFactory;

    /**
     * @param callable(): RequestManager  $managerFactory        Lazy factory returning
     *        the backing {@see RequestManager}. Invoked only inside
     *        {@see execute()}, never at registration time.
     * @param (callable(): Connection)|null $lockConnectionFactory Lazy provider of
     *        the connection the advisory lock is taken on. Defaults to the
     *        memoised `ConnectionPool::getConnection('mysql')` — the very
     *        object `bin/phlix`'s manager factory resolves — so GET_LOCK, the
     *        sweep's queries and RELEASE_LOCK share one MySQL session
     *        (advisory locks are session-scoped). Tests inject a recording
     *        double to pin the discipline.
     */
    public function __construct(callable $managerFactory, ?callable $lockConnectionFactory = null)
    {
        $this->managerFactory = \Closure::fromCallable($managerFactory);
        $this->lockConnectionFactory = \Closure::fromCallable(
            $lockConnectionFactory ?? static fn(): Connection => ConnectionPool::getConnection('mysql'),
        );
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Emit machine-readable {"ok":true,"data":{...}} JSON');
    }

    /**
     * Run the availability sweep under the serialising advisory lock and
     * report what it promoted.
     *
     * @return int {@see Command::FAILURE} (1) when the sweep itself throws
     *         or the lock verdict cannot be evaluated; {@see Command::SUCCESS}
     *         (0) otherwise — including the honest skip when another sweep
     *         already holds GET_LOCK('phlix_hub_availability_sweep').
     */
    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // S-edge-038: serialize against an overlapping sweep run. 'held' =
        // another process holds the lock (skip, exit 0); 'error' = lock
        // state is unknowable (fail closed, do NOT sweep unguarded); 'ok' =
        // acquired below, body must run in try/finally so RELEASE_LOCK is
        // always reached.
        $lock = ($this->lockConnectionFactory)();
        $verdict = $this->acquireSweepLock($lock, $output);
        if ($verdict === 'held') {
            if ($this->isJsonMode($input)) {
                $this->emitJsonSuccess($output, ['lock-held']);

                return Command::SUCCESS;
            }
            $output->writeln(sprintf(
                'Another availability sweep still holds GET_LOCK(\'%s\') — skipping this run.',
                self::LOCK_NAME,
            ));

            return Command::SUCCESS;
        }

        if ($verdict === 'error') {
            return Command::FAILURE;
        }

        try {
            return $this->sweep($input, $output);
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
    }

    /**
     * Take the sweep's advisory lock on $lock.
     *
     * @return 'ok'|'held'|'error' 'ok' when this session holds it, 'held'
     *         when another session does (GET_LOCK answered 0), 'error' when
     *         the verdict could not be evaluated (statement threw, or the
     *         driver returned anything unclassifiable — NULL included).
     */
    private function acquireSweepLock(Connection $lock, OutputInterface $output): string
    {
        try {
            /** @var mixed $lockResult */
            $lockResult = $lock->query(
                'SELECT GET_LOCK(:lock_name, :lock_timeout) AS acquired',
                ['lock_name' => self::LOCK_NAME, 'lock_timeout' => self::LOCK_TIMEOUT_SECONDS],
            );
        } catch (Throwable $e) {
            $output->writeln(
                '<error>Could not evaluate GET_LOCK(\'' . self::LOCK_NAME . '\'): ' . $e->getMessage() . '</error>',
            );

            return 'error';
        }

        /** @var mixed $lockRow */
        $lockRow = is_array($lockResult) ? reset($lockResult) : null;
        // GET_LOCK returns 1/0 (and NULL on error); the driver may surface it
        // as int or string depending on emulate-prepares, so both 1 literals
        // mean "held by us" and NULL — an error verdict — is 'error'.
        $acquired = is_array($lockRow) ? ($lockRow['acquired'] ?? null) : null;
        if ($acquired === '1' || $acquired === 1) {
            return 'ok';
        }

        if ($acquired === null && is_array($lockRow) && array_key_exists('acquired', $lockRow)) {
            // GET_LOCK answered NULL: a statement-level lock error. Fail
            // closed like the throw arm — sweeping unguarded is the worse leg.
            $output->writeln(
                '<error>Could not evaluate GET_LOCK(\'' . self::LOCK_NAME . '\'): the server returned NULL.</error>',
            );

            return 'error';
        }

        if ($acquired !== '0' && $acquired !== 0) {
            // Unclassifiable driver verdict: fail closed rather than sweep unguarded.
            $output->writeln(
                '<error>Could not evaluate GET_LOCK(\'' . self::LOCK_NAME . '\'): unclassifiable verdict.</error>',
            );

            return 'error';
        }

        return 'held';
    }

    /**
     * The original sweep body, unchanged, now reached only under the lock.
     */
    private function sweep(InputInterface $input, OutputInterface $output): int
    {
        try {
            $transitioned = $this->runSweep();
        } catch (Throwable $e) {
            $error = 'Availability sweep failed: ' . $e->getMessage();
            if ($this->isJsonMode($input)) {
                $this->emitJsonError($output, $error);

                return Command::FAILURE;
            }
            $output->writeln('<error>' . $error . '</error>');

            return Command::FAILURE;
        }

        if ($this->isJsonMode($input)) {
            $this->emitJsonSuccess($output, ['transitioned' => $transitioned]);

            return Command::SUCCESS;
        }

        $output->writeln(sprintf('Promoted %d request(s) to available.', count($transitioned)));
        foreach ($transitioned as $requestId) {
            $output->writeln(sprintf('  %s', $requestId));
        }

        return Command::SUCCESS;
    }

    /**
     * Resolve the manager and sweep it — inside a coroutine when the Swoole
     * scheduler is available, directly otherwise (r1 review, critical).
     *
     * Why the coroutine is not optional: bin/phlix builds its arr transport
     * as {@see \Phlix\Hub\Common\Http\CoroutineArrTransport}, whose HTTP
     * calls run through the coroutine-hooked Swoole client. Dialed outside
     * any coroutine, that client raises a Swoole\Error PHP cannot catch —
     * the whole CLI process died with exit 255 on any host that has arr
     * configured, skipping none of the catalog fetches, no matter how
     * honestly {@see RequestManager::checkAvailableRequests()} tries to
     * degrade. Running the sweep inside a dedicated scheduler makes the
     * manager's per-media-type warning-and-continue law actually reachable.
     *
     * \Swoole\Coroutine\run() discards its callback's return value and lets
     * exceptions escaping the callback resurface as uncatchable fatals, so
     * result and failure travel by reference; the failure is rethrown here
     * only after the scheduler has drained, which keeps {@see sweep()}'s
     * single error-render path (and its FAILURE exit) untouched.
     *
     * @return list<string> Request ids promoted to 'available' by the sweep.
     *
     * @throws Throwable whatever the factory or the sweep raises, including
     *         the failure captured inside the coroutine arm.
     */
    private function runSweep(): array
    {
        if (!function_exists('Swoole\Coroutine\run')) {
            return ($this->managerFactory)()->checkAvailableRequests();
        }

        /** @var list<string>|null $transitioned */
        $transitioned = null;
        /** @var Throwable|null $failure */
        $failure = null;

        \Swoole\Coroutine\run(function () use (&$transitioned, &$failure): void {
            try {
                $transitioned = ($this->managerFactory)()->checkAvailableRequests();
            } catch (Throwable $e) {
                $failure = $e;
            }
        });

        if ($failure !== null) {
            throw $failure;
        }

        return $transitioned ?? [];
    }
}
