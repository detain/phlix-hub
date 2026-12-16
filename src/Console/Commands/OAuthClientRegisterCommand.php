<?php

/**
 * Phlix hub component: Commands.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Console\Commands;

use InvalidArgumentException;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Console\Commands\Concerns\CliAudit;
use Phlix\Hub\OAuth\OAuthClientRegistry;
use Phlix\Hub\OAuth\OAuthScopes;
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

use function array_diff;
use function array_values;
use function bin2hex;
use function fclose;
use function fgets;
use function fopen;
use function implode;
use function is_array;
use function is_resource;
use function is_string;
use function random_bytes;
use function rtrim;
use function sprintf;
use function trim;

/**
 * `oauth:client:register` — the ADMIN SURFACE for S92's client registry (S286).
 *
 * ## Why this exists
 *
 * S92 shipped {@see OAuthClientRegistry::register()} fully working and fully
 * tested, and **nothing called it**: no route, no command, no page. Registering
 * the Alexa skill therefore meant an operator writing PHP against the container
 * or hand-crafting an `INSERT` — and a hand-crafted `INSERT` is precisely the
 * failure the registry defends against, because it bypasses
 * {@see \Phlix\Hub\OAuth\OAuthClient::create()} and can persist a client with an
 * empty allow-list that the lookup will then silently refuse forever.
 *
 * ## Why a CLI and not an HTTP admin route
 *
 * A considered choice, not the easy one:
 *
 *  - **A client secret is returned exactly once.** The registry stores only its
 *    SHA-256 hash, so the plaintext has to be shown at the moment of creation
 *    and never again. On a CLI that value lands in an operator's terminal; over
 *    HTTP it lands in a response body, an admin SPA's memory, and whatever sits
 *    in between.
 *  - **Registering an OAuth client is the act of deciding who may ask hub users
 *    for access.** That is a deployment-time decision made by whoever runs the
 *    hub, and it is made a handful of times in a hub's life. Putting it behind a
 *    network-reachable route adds a permanent attack surface — one that a
 *    compromised admin session could use to register an attacker's redirect URI
 *    — in exchange for convenience that nobody needs at that frequency.
 *  - It needs no new route, so it does not perturb the `openapi.yaml` ↔ router
 *    bijection, and there is nothing here for an anonymous caller to reach.
 *
 * An admin SPA page is a reasonable later addition; it is deliberately not part
 * of this step, and {@see OAuthClientListCommand} covers the "what is
 * registered?" half in the meantime.
 *
 * ## Usage
 *
 * ```
 * php bin/phlix oauth:client:register alexa-skill "Phlix for Alexa" \
 *     --redirect-uri=https://layla.amazon.com/api/skill/link/M2ABCDEFG \
 *     --redirect-uri=https://pitangui.amazon.com/api/skill/link/M2ABCDEFG \
 *     --scope=phlix:profile:read --scope=mcp:library:read \
 *     --confidential
 * ```
 *
 * Re-running with the same `client_id` UPDATES the row (the registry's
 * `ON DUPLICATE KEY UPDATE`) and clears `disabled_at`, which is what makes this
 * usable for rotating a secret. That is stated in the output rather than left
 * for an operator to discover.
 *
 * @package Phlix\Hub\Console\Commands
 * @since   S286 (OAuth resource server, admin surface and prune timer)
 */
#[AsCommand(
    name: 'oauth:client:register',
    description: 'Register (or re-provision) an OAuth 2.0 client in the hub client registry',
)]
final class OAuthClientRegisterCommand extends Command
{
    use CliAudit;

    /**
     * Bytes of entropy in a generated client secret. 32 bytes → 64 hex chars.
     */
    private const int SECRET_BYTES = 32;

    /**
     * Default for `--secret` that means "the option was not present at all".
     *
     * Symfony distinguishes a PRESENT option with no value (`--secret` alone,
     * parsed to null) from an ABSENT one (the default is kept), so the default
     * must be a value no operator can hand in: NUL cannot survive an argv
     * string, and ArrayInput is test-only. A bare `--secret` therefore means
     * "prompt me / read stdin" instead of colliding with "do what --confidential
     * says".
     */
    private const string SECRET_UNSET = "\0secret-option-absent";

    /**
     * @param callable(): OAuthClientRegistry $registryFactory Resolved LAZILY, so
     *        `php bin/phlix list` opens no database connection. Mirrors
     *        {@see MigrateCommand}'s runner factory.
     * @param callable(): AuditLogger|null $auditFactory Lazy audit sink
     *        (S-hub-identity-09); bound by `bin/phlix`, optional for test seams.
     */
    public function __construct(private $registryFactory, ?callable $auditFactory = null)
    {
        $this->bindAuditFactory($auditFactory);
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('client-id', InputArgument::REQUIRED, 'Public client_id the client presents')
            ->addArgument('name', InputArgument::REQUIRED, 'Human label shown on the consent screen')
            ->addOption(
                'redirect-uri',
                'r',
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'An EXACT redirect URI. Repeat for more than one. At least one is required.',
            )
            ->addOption(
                'scope',
                's',
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'A scope this client may request. Repeat for more than one. At least one is required.',
            )
            ->addOption(
                'confidential',
                'c',
                InputOption::VALUE_NONE,
                'Issue a client secret (a confidential client). Omit for a public, PKCE-only client.',
            )
            ->addOption(
                'secret',
                null,
                InputOption::VALUE_OPTIONAL,
                'Use THIS secret instead of generating one. Implies --confidential. '
                . 'Only for a client whose secret is dictated by the other side. '
                . 'A value typed here is visible in the process table and shell history: '
                . 'prefer --secret=- (read one line from stdin) or a bare --secret '
                . '(hidden prompt when interactive, one stdin line when scripted). '
                . 'An empty --secret= is refused rather than downgrading the client.',
                self::SECRET_UNSET,
            );
    }

    /**
     * Validate, register, and print the credentials exactly once.
     */
    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $clientId = trim(self::stringArgument($input, 'client-id'));
        $name     = trim(self::stringArgument($input, 'name'));

        if ($clientId === '' || $name === '') {
            $output->writeln('<error>client-id and name must both be non-empty.</error>');

            return Command::INVALID;
        }

        $redirectUris = self::listOption($input, 'redirect-uri');
        if ($redirectUris === []) {
            $output->writeln('<error>At least one --redirect-uri is required.</error>');

            return Command::INVALID;
        }

        $requestedScopes = self::listOption($input, 'scope');
        if ($requestedScopes === []) {
            $output->writeln('<error>At least one --scope is required.</error>');

            return Command::INVALID;
        }

        // Refuse an UNKNOWN scope loudly here rather than letting
        // OAuthScopes::parse() drop it silently. A typo that were merely dropped
        // would produce a client whose ceiling is narrower than the operator
        // believes — or, if every scope were a typo, an empty ceiling that the
        // registry then refuses with a message about the allow-list rather than
        // about the typo.
        $scopes  = OAuthScopes::parse(implode(' ', $requestedScopes));
        $unknown = array_values(array_diff($requestedScopes, $scopes));
        if ($unknown !== []) {
            $output->writeln(sprintf(
                '<error>Unknown scope(s): %s</error>',
                implode(', ', $unknown),
            ));
            $output->writeln('  Known scopes: ' . implode(', ', OAuthScopes::all()));

            return Command::INVALID;
        }

        try {
            $secret = $this->resolveSecret($input, $output);

            $registry = ($this->registryFactory)();
            $client   = $registry->register($clientId, $name, $redirectUris, $scopes, $secret);
        } catch (InvalidArgumentException $e) {
            $output->writeln('<error>Refused: ' . $e->getMessage() . '</error>');

            return Command::INVALID;
        } catch (Throwable $e) {
            $output->writeln('<error>Registration failed: ' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }

        // S-hub-identity-09: the client row is committed — record it keyed on
        // the public client_id with only the confidentiality shape. The
        // plaintext secret ($secret) is deliberately NEVER touched here: the
        // redaction law for this credential is that it must not even reach the
        // audit boundary.
        $this->auditCli('oauth_client.registered', $client->clientId, [
            'confidential' => $client->requiresSecret(),
        ]);

        $output->writeln('<info>Registered OAuth client</info>');
        $output->writeln('  client_id:       ' . $client->clientId);
        $output->writeln('  name:            ' . $client->name);
        $output->writeln('  redirect_uris:   ' . implode("\n                   ", $client->redirectUris));
        $output->writeln('  allowed_scopes:  ' . implode(' ', $client->allowedScopes));
        $output->writeln('  confidential:    ' . ($client->requiresSecret() ? 'yes' : 'no (PKCE only)'));

        if ($secret !== null) {
            $output->writeln('');
            $output->writeln('  client_secret:   ' . $secret);
            $output->writeln(
                '<comment>  Only the SHA-256 hash is stored. This is the ONE time the secret is '
                . 'shown — copy it now.</comment>',
            );
        }

        $output->writeln('');
        $output->writeln(
            '<comment>Re-running this command for the same client_id replaces the row and '
            . 're-enables a disabled client.</comment>',
        );

        return Command::SUCCESS;
    }

    /**
     * Decide the plaintext secret, or null for a public client.
     *
     * Four supply forms, mirroring {@see UserCreateCommand}'s resolvePassword
     * precedent next door:
     *
     *  - `--secret=value` — explicit (e.g. a secret dictated by the other
     *    side). Stays supported, but the help text warns about argv exposure.
     *  - `--secret=-` — read exactly one line from stdin (scripted/piped).
     *  - `--secret` (bare) — hidden prompt when interactive, one stdin line
     *    when not. Never forces the secret onto the command line.
     *  - option absent — the original contract: generate under `--confidential`,
     *    register a public client otherwise.
     *
     * A PRESENT-but-EMPTY `--secret=` (the classic unset-shell-variable slip)
     * is refused instead of silently downgrading a confidential intent to a
     * public client, and an empty line arriving over stdin/prompt is refused
     * the same way — "you asked me to use a specific secret and handed me
     * nothing" never becomes a successful, secret-less registration.
     *
     * @throws InvalidArgumentException with the operator-facing refusal text;
     *         execute() renders it through the existing Refused envelope.
     */
    private function resolveSecret(InputInterface $input, OutputInterface $output): ?string
    {
        /** @var mixed $explicit */
        $explicit = $input->getOption('secret');

        if ($explicit === self::SECRET_UNSET) {
            return $input->getOption('confidential') === true
                ? bin2hex(random_bytes(self::SECRET_BYTES))
                : null;
        }

        if ($explicit === '-') {
            return $this->refuseEmpty($this->readSecretLine($input), '--secret=-');
        }

        if ($explicit === null) {
            $read = $input->isInteractive()
                ? $this->promptSecret($input, $output)
                : $this->readSecretLine($input);

            return $this->refuseEmpty($read, 'The bare --secret');
        }

        if (!is_string($explicit) || $explicit === '') {
            throw new InvalidArgumentException(
                '--secret was given an empty value. A present --secret must carry a non-empty secret: '
                . 'use --secret=<value>, --secret=- to read one line from stdin, or a bare --secret to be '
                . 'prompted. Omit the option entirely to generate a secret (--confidential) or register '
                . 'a public client.',
            );
        }

        return $explicit;
    }

    /**
     * Surface of an empty secret arriving through --secret=-, the hidden
     * prompt, or the scripted stdin line: that is not a secret, refuse it.
     */
    private static function refuseEmpty(string $secret, string $how): string
    {
        if ($secret !== '') {
            return $secret;
        }

        throw new InvalidArgumentException(
            $how . ' produced an empty value; refusing to register a client with an empty secret.',
        );
    }

    /**
     * Hidden interactive prompt (mirrors UserCreateCommand::resolvePassword).
     */
    private function promptSecret(InputInterface $input, OutputInterface $output): string
    {
        /** @var QuestionHelper $helper */
        $helper = $this->getHelper('question');
        $question = new Question('Client secret (input hidden): ');
        $question->setHidden(true);
        // Terminals without stty support degrade to a visible prompt
        // rather than failing — operator still controls what is echoed.
        $question->setHiddenFallback(true);

        /** @var mixed $answered */
        $answered = $helper->ask($input, $output, $question);

        return is_string($answered) ? $answered : '';
    }

    /**
     * Read one secret line from the input stream (or straight from stdin
     * when no stream was attached to the input object).
     */
    private function readSecretLine(InputInterface $input): string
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

    private static function stringArgument(InputInterface $input, string $name): string
    {
        /** @var mixed $value */
        $value = $input->getArgument($name);

        return is_string($value) ? $value : '';
    }

    /**
     * @return list<string>
     */
    private static function listOption(InputInterface $input, string $name): array
    {
        /** @var mixed $value */
        $value = $input->getOption($name);
        if (!is_array($value)) {
            return [];
        }

        $out = [];
        /** @var mixed $item */
        foreach ($value as $item) {
            if (is_string($item) && trim($item) !== '') {
                $out[] = trim($item);
            }
        }

        return $out;
    }
}
