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
 * through the member-facing notification sink (hub log + audit trail).
 *
 * Intended for an operator cron (the hub runs no internal scheduler for
 * this). Unconfigured or unreachable arr backends skip their media type
 * with a warning instead of failing the run; a completely unwired backend
 * therefore promotes nothing and still exits 0 — honestly, not silently:
 * the manager logged which sides were skipped.
 *
 * The {@see RequestManager} is resolved lazily through the injected
 * factory, so `php bin/phlix list` works with no database available.
 *
 * @package Phlix\Hub\Console\Commands
 */
#[AsCommand(name: 'requests:check-availability', description: 'Promote approved requests whose titles the arr backends report as imported')]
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
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $transitioned = ($this->managerFactory)()->checkAvailableRequests();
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
}
