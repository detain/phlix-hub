<?php

/**
 * Phlix hub component: Commands.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Console\Commands;

use Phlix\Hub\Auth\PasswordResetService;
use Phlix\Hub\Console\Commands\Concerns\JsonOutput;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function explode;
use function file_get_contents;
use function glob;
use function hash;
use function is_string;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;

/**
 * `reset:peek {user-id} [--json]` — the operator door to a live reset token.
 *
 * Finding phlix-hub-identity-009 moved the forgot-password outlet: the auth
 * log line carries only the token's SHA-256 fingerprint, user id and TTL
 * (pinned by `PasswordResetIssuedLogShapeTest`), so an operator recovering a
 * member used to have to open the 0600 hand-off file by hand (the path rides
 * the log line, the mint wrote it per phlix-hub-edge-052). This command is
 * that fetch, as a CLI: it reads the live row through the store's own door
 * ({@see PasswordResetService::peekRowsFor()}, MySQL-clock verdict), locates
 * the hand-off file the mint wrote, VERIFIES the recovered value against the
 * stored `token_hash`, and prints it to this terminal and nowhere else.
 *
 * The stdout-only law is the whole point of the finding, so it is pinned
 * three ways: the command writes through no sink but
 * {@see OutputInterface::writeln()} (a lexer-stripped source-shape test
 * convicts any logger/mail/queue/file write by name), it performs no store
 * mutation (peek, not spend: no consume, no mint, no revoke, no prune, and
 * the hand-off file is left in place for the operator to delete), and a
 * consumed or expired row is REFUSED — exit non-zero, nothing printed —
 * because the log line's fingerprint must never become a way to re-emit a
 * spent credential.
 *
 * @package Phlix\Hub\Console\Commands
 */
#[AsCommand(
    name: 'reset:peek',
    description: 'Print the live unconsumed password-reset token of an account to this terminal only',
)]
final class ResetPeekCommand extends Command
{
    use JsonOutput;

    /**
     * Hex chars of the stored hash that name the hand-off file — the same
     * fingerprint prefix the mint and the issued log line use.
     */
    private const int FINGERPRINT_CHARS = 16;

    /** Line prefix the 0600 hand-off file carries the spendable value on. */
    private const string TOKEN_LINE_PREFIX = 'token: ';

    /** @var \Closure(): PasswordResetService Lazy factory for the token store. */
    private \Closure $resetServiceFactory;

    /** @var \Closure(): string Lazy resolver of the hand-off directory. */
    private \Closure $handoffDirResolver;

    /**
     * @param callable(): PasswordResetService $resetServiceFactory Invoked only
     *        inside {@see execute()}, never at registration time — the lazy
     *        factory law that keeps `php bin/phlix list` working with no
     *        database available.
     * @param callable(): string $handoffDirResolver Returns the directory the
     *        mint's hand-off files land in (same `HUB_RESET_HANDOFF_DIR` dial
     *        as AuthManager, read per call, never memoised).
     */
    public function __construct(callable $resetServiceFactory, callable $handoffDirResolver)
    {
        $this->resetServiceFactory = \Closure::fromCallable($resetServiceFactory);
        $this->handoffDirResolver = \Closure::fromCallable($handoffDirResolver);
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument(
                'user-id',
                InputArgument::REQUIRED,
                'The account whose live reset token to peek (the user_id on the issued log line)',
            )
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit machine-readable {"ok":true,"data":[...]} JSON');
    }

    /**
     * Read the live row, verify the hand-off secret, render to stdout.
     *
     * @return int {@see Command::INVALID} (2) for an empty user id;
     *         {@see Command::FAILURE} (1) when the store throws, no live row
     *         exists (none on record / consumed / expired), or the live row's
     *         hand-off file cannot be verified; else {@see Command::SUCCESS} (0).
     */
    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var mixed $userIdArg */
        $userIdArg = $input->getArgument('user-id');
        $userId = trim(is_string($userIdArg) ? $userIdArg : '');
        if ($userId === '') {
            return $this->fail($input, $output, 'user-id must be non-empty.', Command::INVALID);
        }

        try {
            $rows = ($this->resetServiceFactory)()->peekRowsFor($userId);
        } catch (Throwable $e) {
            return $this->fail($input, $output, 'Reset peek failed: ' . $e->getMessage(), Command::FAILURE);
        }

        $live = [];
        $sawConsumed = false;
        $sawExpired = false;
        foreach ($rows as $row) {
            if ($row['state'] === 'live') {
                $live[] = $row;
            } elseif ($row['state'] === 'consumed') {
                $sawConsumed = true;
            } else {
                $sawExpired = true;
            }
        }

        if ($live === []) {
            if ($rows === []) {
                return $this->fail(
                    $input,
                    $output,
                    'No password-reset token on record for this account; nothing was printed.',
                );
            }
            if ($sawConsumed) {
                return $this->fail(
                    $input,
                    $output,
                    'The reset token for this account was already consumed; ask the member to start a fresh request.',
                );
            }
            return $this->fail(
                $input,
                $output,
                'The reset token for this account has expired; ask the member to start a fresh request.',
            );
        }

        $dir = ($this->handoffDirResolver)();
        $emitted = [];
        foreach ($live as $row) {
            $token = $this->recoverVerifiedToken($dir, $row['token_hash']);
            if ($token === null) {
                // The row is live but the secret is NOT derivable from the
                // store (hashed at rest) — refuse instead of printing an
                // unverified candidate or an empty value.
                return $this->fail(
                    $input,
                    $output,
                    'Live reset row ' . $row['id'] . ' has no readable hand-off file under ' . $dir
                        . ' whose value matches the stored hash; the spendable secret is not recoverable'
                        . ' from the store — re-request the reset or use the admin door.',
                );
            }
            $emitted[] = [
                'row_id' => $row['id'],
                'expires_at' => $row['expires_at'],
                'token' => $token,
            ];
        }

        if ($this->isJsonMode($input)) {
            $this->emitJsonSuccess($output, $emitted);

            return Command::SUCCESS;
        }

        foreach ($emitted as $entry) {
            $output->writeln('<info>Live password-reset token</info>');
            $output->writeln('  user_id:      ' . $userId);
            $output->writeln('  row_id:       ' . $entry['row_id']);
            $output->writeln('  expires_at:   ' . $entry['expires_at']);
            $output->writeln('  token:        ' . $entry['token']);
        }

        $output->writeln('');
        $output->writeln(
            '<comment>  Printed to this terminal only — never logged, never mailed, nothing written.'
            . ' Single use; delete the hand-off file when done.</comment>',
        );

        return Command::SUCCESS;
    }

    /**
     * Find the hand-off file the mint named for this stored hash and return
     * the value it carries ONLY if it hashes to the stored receipt.
     *
     * The verification is the security spine of the door: the file is an
     * operator-editable scratch path, and printing a value the store cannot
     * vouch for would hand out a non-secret (or a stale one) as if it spent.
     */
    private function recoverVerifiedToken(string $dir, string $tokenHash): ?string
    {
        $needle = substr($tokenHash, 0, self::FINGERPRINT_CHARS);
        $files = glob($dir . '/reset-*-' . $needle . '.txt');
        if ($files === false) {
            return null;
        }

        foreach ($files as $path) {
            $body = @file_get_contents($path);
            if (!is_string($body)) {
                continue;
            }
            foreach (explode("\n", $body) as $line) {
                if (!str_starts_with($line, self::TOKEN_LINE_PREFIX)) {
                    continue;
                }
                $candidate = trim(substr($line, strlen(self::TOKEN_LINE_PREFIX)), "\r");
                if ($candidate !== '' && hash('sha256', $candidate) === $tokenHash) {
                    return $candidate;
                }
            }
        }

        return null;
    }
}
