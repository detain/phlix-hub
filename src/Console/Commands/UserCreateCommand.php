<?php

/**
 * Phlix hub component: Commands.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Console\Commands;

use Phlix\Hub\Auth\AuthManager;
use Phlix\Hub\Auth\CredentialWriteError;
use Phlix\Hub\Auth\PasswordHasher;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Console\Commands\Concerns\CliAudit;
use Phlix\Hub\Console\Commands\Concerns\JsonOutput;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Throwable;

use function filter_var;
use function is_string;
use function trim;

use const FILTER_VALIDATE_EMAIL;

/**
 * `user:create {username} --email= --password= [--display-name=] [--json]` — add an account.
 *
 * Applies the hub's public registration field contract through the very same
 * code the web signup runs: the shared username predicate
 * {@see AuthManager::usernameContractFailure()} (3–50 characters; letters,
 * digits, underscore only) and the shared password length policy seam
 * {@see PasswordHasher::lengthPolicyFailure()} (8..4096 characters, refusals
 * printed byte-identical to the register-path messages), plus the same
 * FILTER_VALIDATE_EMAIL email check. A username collision or a duplicate
 * email is refused as `Command::INVALID` rather than surfacing as a database
 * UNIQUE violation.
 *
 * An explicitly empty password keeps the CLI's dedicated "a password is
 * required" help message (it names the three ways to supply one) and never
 * reaches the length seam; any other out-of-bounds secret is refused with
 * the registration-path message verbatim.
 *
 * The `display_name` key is ALWAYS passed to the repository (as `?string`) so
 * the array literal matches `create()`'s declared shape even when the operator
 * omitted the option — `create()` then falls back to the username internally.
 *
 * With `--json` the freshly created (non-secret) account summary is emitted
 * under the shared success envelope. The {@see UserRepository} is resolved
 * lazily through the injected factory so constructing this command never opens
 * a database connection.
 *
 * @package Phlix\Hub\Console\Commands
 */
#[AsCommand(name: 'user:create', description: 'Create a new hub user account')]
final class UserCreateCommand extends Command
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
            ->addArgument(
                'username',
                InputArgument::REQUIRED,
                'The new username (3-50 chars; letters, digits, underscore)',
            )
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'The account email address (required)')
            ->addOption(
                'password',
                null,
                InputOption::VALUE_OPTIONAL,
                'The plain password to set (hashed at rest). Omit to be prompted '
                . '(interactive) or pipe the password on a single stdin line (scripted).',
            )
            ->addOption(
                'display-name',
                null,
                InputOption::VALUE_REQUIRED,
                'Optional display name (defaults to the username)',
            )
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit machine-readable {"ok":true,"data":[...]} JSON');
    }

    /**
     * Validate, create and report.
     *
     * @return int {@see Command::INVALID} (2) for a bad field or a collision;
     *         {@see Command::FAILURE} (1) when the repository throws; else
     *         {@see Command::SUCCESS} (0).
     */
    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var mixed $usernameArg */
        $usernameArg = $input->getArgument('username');
        $username = trim(is_string($usernameArg) ? $usernameArg : '');
        $email = trim(self::stringOption($input, 'email'));
        $password = $this->resolvePassword($input, $output);
        $displayNameOption = self::stringOption($input, 'display-name');
        $displayName = $displayNameOption !== '' ? $displayNameOption : null;

        // Apply the registration field contract — literally the same
        // predicates the web signup calls, in the same order — so `--json`
        // consumers get identical validation semantics over CLI.
        $invalid = $this->validate($input, $output, $username, $email, $password);
        if ($invalid !== null) {
            return $invalid;
        }

        try {
            $repository = ($this->userRepositoryFactory)();

            if ($repository->usernameExists($username)) {
                return $this->fail($input, $output, 'Username already exists: ' . $username, Command::INVALID);
            }
            if ($repository->emailExists($email)) {
                return $this->fail($input, $output, 'Email already registered: ' . $email, Command::INVALID);
            }

            $id = $repository->create([
                'username' => $username,
                'email' => $email,
                'password' => $password,
                'display_name' => $displayName,
            ]);
        } catch (Throwable $e) {
            // hub-identity-011: operator stdout is a record — anything printed
            // here survives in shell history, CI artefacts and every log
            // shipper attached to stderr. A vendor query failure renders as
            // `'SQL:' . lastSQL() . ' ' . $driverMessage`, and lastSQL() is the
            // statement with the argon2id digest ALREADY interpolated, so the
            // raw message may never be printed. `describe()` keeps the
            // diagnostic that has no statement in it (`db down` stays
            // `db down`) and replaces an echoed-statement rendering with the
            // failure's identity.
            return $this->fail(
                $input,
                $output,
                'User creation failed: ' . CredentialWriteError::describe($e),
                Command::FAILURE,
            );
        }

        // S-hub-identity-09: the account exists now — record the mutation
        // before any render can throw. The username rides as a correlation
        // fingerprint only (S-hub-once-08 PII law: plaintext identifiers never
        // enter the audit trail).
        $this->auditCli('user.created', $id, [
            'username_fp' => AuditLogger::identifierFingerprint($username),
        ]);

        if ($this->isJsonMode($input)) {
            $this->emitJsonSuccess($output, [[
                'id' => $id,
                'username' => $username,
                'email' => $email,
                'display_name' => $displayName ?? $username,
            ]]);

            return Command::SUCCESS;
        }

        $output->writeln('Created user "' . $username . '" (' . $id . ').');

        return Command::SUCCESS;
    }

    /**
     * Resolve the plain password without forcing it onto the command line.
     *
     * `--password=` keeps working, but a value passed that way is visible in
     * the process table and shell history, so an OMITTED option now falls back
     * to a hidden interactive prompt, or — when not interactive (piped
     * CI/scripting) — to a single line read from stdin. An explicitly empty
     * `--password=` stays an immediate validation failure (the operator asked
     * for the empty value on purpose; never block a script on a prompt).
     */
    private function resolvePassword(InputInterface $input, OutputInterface $output): string
    {
        /** @var mixed $raw */
        $raw = $input->getOption('password');
        if (is_string($raw)) {
            return $raw;
        }

        if ($input->isInteractive()) {
            /** @var QuestionHelper $helper */
            $helper = $this->getHelper('question');
            $question = new Question('Password (input hidden): ');
            $question->setHidden(true);
            // Terminals without stty support degrade to a visible prompt
            // rather than failing — operator still controls what is echoed.
            $question->setHiddenFallback(true);

            /** @var mixed $answered */
            $answered = $helper->ask($input, $output, $question);

            return is_string($answered) ? $answered : '';
        }

        return $this->readPasswordLine($input);
    }

    /**
     * Read one password line from the input stream (or straight from stdin
     * when no stream was attached to the input object).
     */
    private function readPasswordLine(InputInterface $input): string
    {
        $stream = $input instanceof StreamableInputInterface ? $input->getStream() : null;
        $openedHere = false;
        if ($stream === null) {
            $handle = fopen('php://stdin', 'r');
            $stream = $handle === false ? null : $handle;
            $openedHere = true;
        }
        if (!is_resource($stream)) {
            return '';
        }

        $line = fgets($stream);
        if ($openedHere) {
            fclose($stream);
        }

        return $line === false ? '' : rtrim($line, "\r\n");
    }

    /**
     * Enforce the shared field contract. Returns a non-null exit code to abort.
     */
    private function validate(
        InputInterface $input,
        OutputInterface $output,
        string $username,
        string $email,
        string $password,
    ): ?int {
        $usernameFailure = AuthManager::usernameContractFailure($username);
        if ($usernameFailure !== null) {
            return $this->fail($input, $output, $usernameFailure . '.', Command::INVALID);
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->fail($input, $output, 'Invalid email format.', Command::INVALID);
        }
        if ($password === '') {
            return $this->fail(
                $input,
                $output,
                'A password is required (--password, the interactive prompt, or one stdin line).',
                Command::INVALID,
            );
        }
        $passwordFailure = PasswordHasher::lengthPolicyFailure($password);
        if ($passwordFailure !== null) {
            // Printed byte-identical to the register path's refusal — one
            // seam, one message (the period suffix the username lines use
            // would break that identity).
            return $this->fail($input, $output, $passwordFailure, Command::INVALID);
        }

        return null;
    }

    private static function stringOption(InputInterface $input, string $name): string
    {
        /** @var mixed $value */
        $value = $input->getOption($name);

        return is_string($value) ? $value : '';
    }
}
