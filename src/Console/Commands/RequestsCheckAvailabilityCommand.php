<?php

/**
 * Phlix hub component: Commands.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Console\Commands;

use Phlix\Hub\Console\Commands\Concerns\JsonOutput;
use Phlix\Hub\Requests\RequestManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function count;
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
 * @package Phlix\Hub\Console\Commands
 */
#[AsCommand(
    name: 'requests:check-availability',
    description: 'Promote approved requests whose titles the arr backends report as imported',
)]
final class RequestsCheckAvailabilityCommand extends Command
{
    use JsonOutput;

    /** @var \Closure(): RequestManager Lazy factory for the backing manager. */
    private \Closure $managerFactory;

    /**
     * @param callable(): RequestManager $managerFactory Lazy factory returning
     *        the backing {@see RequestManager}. Invoked only inside
     *        {@see execute()}, never at registration time.
     */
    public function __construct(callable $managerFactory)
    {
        $this->managerFactory = \Closure::fromCallable($managerFactory);
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Emit machine-readable {"ok":true,"data":{...}} JSON');
    }

    /**
     * Run the availability sweep and report what it promoted.
     *
     * @return int {@see Command::FAILURE} (1) when the sweep itself throws;
     *         {@see Command::SUCCESS} (0) otherwise.
     */
    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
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
     * only after the scheduler has drained, which keeps {@see execute()}'s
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
