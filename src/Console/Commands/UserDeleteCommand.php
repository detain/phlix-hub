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
 * `user:delete {user} [--force] [--json]` — permanently remove a hub account.
 *
 * Two distinct gates, deliberately ordered:
 *
 *  1. The last-admin invariant is checked FIRST and is absolute: the final
 *     administrator is never deletable, `--force` included. The check here
 *     reads the repository's public {@see UserRepository::countAdmins()}
 *     advisory-only — it exists so the refusal message keeps its precedence
 *     over the confirmation gate (pinned by the byte matrix) — while the
 *     authoritative enforcement is the transactional guard inside
 *     {@see UserRepository::deleteGuardingLastAdmin()} below: the revoke
 *     and the DELETE itself run BEGIN → `SELECT … FROM users WHERE
 *     is_admin = 1 FOR UPDATE` → guard → REVOKE (the user's OAuth grants,
 *     MCP tokens, and login families — S-hub-identity-03/03b) → DELETE →
 *     COMMIT (S-hub-identity-07), so a concurrent demote of the same admin
 *     set cannot slip through a check-then-write window and cannot evade
 *     the guard either — deleting is serialised against the locked admin
 *     set, and the account never goes while any credential it minted stays
 *     live (a refused guard or a failed persist writes neither). Deleting
 *     an account is irreversible, so this runs before any convenience.
 *  2. `--force` is only a CONFIRMATION bypass. A deletion without it is refused
 *     with a message telling the operator to re-run — the human-facing "are you
 *     sure?" made scriptable — and never overrides gate 1.
 *
 * With `--json` the deletion is reported under the shared success envelope;
 * every refusal emits the shared `{"ok":false,"error":"..."}` shape. The
 * {@see UserRepository} is resolved lazily through the injected factory.
 *
 * @package Phlix\Hub\Console\Commands
 */
#[AsCommand(name: 'user:delete', description: 'Delete a hub user account (last admin is protected)')]
final class UserDeleteCommand extends Command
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
            ->addArgument('user', InputArgument::REQUIRED, 'The username or email of the account to delete')
            ->addOption(
                'force',
                null,
                InputOption::VALUE_NONE,
                'Skip the confirmation prompt (does NOT bypass the last-admin guard)',
            )
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit machine-readable {"ok":true,"data":[...]} JSON');
    }

    /**
     * @return int {@see Command::FAILURE} (1) when the user is missing, is the
     *         last admin, was not confirmed with --force, or the delete throws;
     *         else {@see Command::SUCCESS} (0).
     */
    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $identifier = self::stringArgument($input, 'user');
        $force = $input->getOption('force') === true;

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

            // Gate 1 — absolute, before --force. Advisory read for message
            // precedence only; the authoritative enforcement is the locked
            // transaction in deleteGuardingLastAdmin() below.
            if (!empty($user['is_admin']) && $repository->countAdmins() <= 1) {
                return $this->fail($input, $output, 'Cannot delete the last admin.');
            }

            // Gate 2 — --force is a confirmation bypass, nothing more.
            if (!$force) {
                return $this->fail(
                    $input,
                    $output,
                    'Refusing to delete user "' . $identifier . '"; re-run with --force to confirm.',
                );
            }

            if (!$repository->deleteGuardingLastAdmin($id)) {
                return $this->fail($input, $output, 'Cannot delete the last admin.');
            }
        } catch (Throwable $e) {
            return $this->fail($input, $output, 'User deletion failed: ' . $e->getMessage());
        }

        // S-hub-identity-09: the account is irreversibly gone — record the
        // removal keyed on the user UUID (the search identifier is
        // deliberately not carried into the row).
        $this->auditCli('user.deleted', $id);

        if ($this->isJsonMode($input)) {
            $this->emitJsonSuccess($output, [[
                'id' => $id,
                'username' => self::stringOrNull($user['username'] ?? null) ?? $identifier,
                'deleted' => true,
            ]]);

            return Command::SUCCESS;
        }

        $output->writeln('Deleted user "' . $identifier . '" (' . $id . ').');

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
