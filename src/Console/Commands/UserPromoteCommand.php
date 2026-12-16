<?php

/**
 * Phlix hub component: Commands.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Console\Commands;

use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Console\Commands\Concerns\CliAudit;
use Phlix\Hub\Console\Commands\Concerns\JsonOutput;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function is_string;

/**
 * `user:promote {user} [--revoke] [--json]` — toggle an account's admin flag.
 *
 * Promotes the resolved user (username, falling back to email) to admin, or,
 * with `--revoke`, demotes them. Both arms route through the repository's
 * single guarded primitive {@see UserRepository::setAdminGuardingLastAdmin()},
 * which S-hub-identity-07 converged all four last-admin surfaces onto:
 * demotion runs BEGIN → `SELECT … FROM users WHERE is_admin = 1 FOR UPDATE`
 * → guard → UPDATE → COMMIT (refusal rolls back, nothing is written), so the
 * check-then-write window cannot be raced by a concurrent demote; the final
 * administrator cannot be demoted, mirroring the hub's HTTP admin surface and
 * the server's B2 AuthMethodPolicy protocol. Promotion is monotone-safe — it
 * can only ever add an administrator — so the primitive takes the plain
 * UPDATE path with no transaction or lock read.
 *
 * With `--json` the resulting admin flag is emitted under the shared success
 * envelope. The {@see UserRepository} is resolved lazily through the injected
 * factory so constructing this command never opens a database connection.
 *
 * @package Phlix\Hub\Console\Commands
 */
#[AsCommand(name: 'user:promote', description: 'Promote a hub user to admin, or demote with --revoke')]
final class UserPromoteCommand extends Command
{
    use JsonOutput;
    use CliAudit;

    /** @var \Closure(): UserRepository Lazy factory for the backing repository. */
    private \Closure $userRepositoryFactory;

    /**
     * @param callable(): UserRepository $userRepositoryFactory Lazy factory
     *        returning the backing {@see UserRepository}. Invoked only inside
     *        {@see execute()}, never at registration time.
     * @param callable(): AuditLogger|null $auditFactory Lazy audit sink
     *        (S-hub-identity-09); bound by `bin/phlix`, optional for test seams.
     */
    public function __construct(callable $userRepositoryFactory, ?callable $auditFactory = null)
    {
        $this->userRepositoryFactory = \Closure::fromCallable($userRepositoryFactory);
        $this->bindAuditFactory($auditFactory);
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('user', InputArgument::REQUIRED, 'The username or email of the account to change')
            ->addOption('revoke', null, InputOption::VALUE_NONE, 'Demote the user instead of promoting them')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit machine-readable {"ok":true,"data":[...]} JSON');
    }

    /**
     * @return int {@see Command::FAILURE} (1) when the user is missing, is the
     *         last admin being demoted, or the write throws; else
     *         {@see Command::SUCCESS} (0).
     */
    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $identifier = self::stringArgument($input, 'user');
        $revoke = $input->getOption('revoke') === true;

        try {
            $repository = ($this->userRepositoryFactory)();

            $user = $this->resolve($repository, $identifier);
            if ($user === null) {
                return $this->fail($input, $output, 'User not found: ' . $identifier);
            }

            $id = $user['id'] ?? null;
            if (!is_string($id) || $id === '') {
                return $this->fail($input, $output, 'User record is missing a valid id.');
            }

            $committed = $repository->setAdminGuardingLastAdmin($id, !$revoke);
            if (!$committed) {
                return $this->fail($input, $output, 'Cannot demote the last admin.');
            }
        } catch (Throwable $e) {
            return $this->fail($input, $output, 'Admin change failed: ' . $e->getMessage());
        }

        // S-hub-identity-09: the admin flag flipped and committed. One action
        // tag covers both arms (the acceptance vocabulary); is_admin carries
        // the direction, mirroring the HTTP twin's user.set_admin payload. The
        // search identifier is deliberately NOT logged — the row keys on the
        // user UUID alone.
        $this->auditCli('user.promoted', $id, ['is_admin' => !$revoke]);

        if ($this->isJsonMode($input)) {
            $this->emitJsonSuccess($output, [[
                'id' => $id,
                'username' => self::stringOrNull($user['username'] ?? null) ?? $identifier,
                'is_admin' => !$revoke,
            ]]);

            return Command::SUCCESS;
        }

        $verb = $revoke ? 'demoted from' : 'promoted to';
        $output->writeln('User "' . $identifier . '" ' . $verb . ' admin.');

        return Command::SUCCESS;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolve(UserRepository $repository, string $identifier): ?array
    {
        $user = $repository->findByUsername($identifier);
        if ($user === null) {
            $user = $repository->findByEmail($identifier);
        }

        return $user;
    }

    private static function stringArgument(InputInterface $input, string $name): string
    {
        /** @var mixed $value */
        $value = $input->getArgument($name);

        return is_string($value) ? $value : '';
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
