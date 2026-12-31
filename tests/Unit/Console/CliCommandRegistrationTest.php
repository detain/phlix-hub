<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Console;

use PHPUnit\Framework\TestCase;

use function dirname;
use function escapeshellarg;
use function exec;
use function implode;
use function sprintf;
use function str_contains;

/**
 * S286 — the OAuth admin commands are REGISTERED on `bin/phlix`, not merely
 * written.
 *
 * ## Why a subprocess and not a unit test
 *
 * A command class can be complete, correct and fully covered, and still be
 * unreachable because nobody added `$cli->add(...)`. That is the same shape as
 * S41/S174 — a controller method with no route line — and no test that
 * instantiates the command can see it, because the registration lives in
 * `bin/phlix`, a script that ends in `exit($cli->run())` and therefore cannot be
 * `require`d.
 *
 * So this runs the real script the way an operator does and reads its own
 * `list` output. That also pins a second property the shim documents and that
 * nothing else checks: `list` must work with **no database available**, because
 * every command's dependencies are behind a lazy factory. If a factory were
 * invoked at registration time this test would fail with a connection error
 * rather than a missing-command message — which is the correct outcome, since
 * `php bin/phlix list` opening a socket would break `bin/phlix migrate` on a
 * host whose database is not up yet.
 *
 * @package Phlix\Hub\Tests\Unit\Console
 */
final class CliCommandRegistrationTest extends TestCase
{
    /**
     * Every command `bin/phlix` must offer. The two pre-existing entries are
     * here as the anti-vacuity control: if the extractor or the subprocess broke,
     * these would go missing too, so a failure naming only the OAuth commands is
     * a real registration failure rather than a broken test.
     *
     * @var list<string>
     */
    private const array EXPECTED_COMMANDS = [
        'migrate',
        'smoke:jwt',
        'oauth:client:register',
        'oauth:client:list',
        'oauth:client:disable',
        'user:list',
        'user:create',
        'user:promote',
        'user:delete',
        // S-hub-once-18 (pinned by r1 — the lane registered it but left it unpinned here).
        'requests:check-availability',
        // S-identity-009 — the operator peek door (finding phlix-hub-identity-009).
        'reset:peek',
    ];

    public function testBinPhlixRegistersEveryExpectedCommandWithoutADatabase(): void
    {
        $output = $this->runCli('list');

        // HUB_DB_* is deliberately left pointing nowhere by runCli(): reaching a
        // database here would mean a command factory ran at registration time.
        self::assertStringNotContainsString(
            'SQLSTATE',
            $output,
            'bin/phlix list opened a database connection. Every command must resolve its '
            . 'dependencies through a lazy factory invoked inside execute().',
        );

        $missing = [];
        foreach (self::EXPECTED_COMMANDS as $command) {
            if (!str_contains($output, $command)) {
                $missing[] = $command;
            }
        }

        self::assertSame(
            [],
            $missing,
            sprintf(
                "bin/phlix does not register %d command(s):\n  %s\nFull output:\n%s",
                count($missing),
                implode("\n  ", $missing),
                $output,
            ),
        );
    }

    /**
     * Each OAuth command must describe its own arguments — which proves the
     * registered object is the real class rather than a stub with a matching
     * name, and that `configure()` ran.
     */
    public function testTheRegisterCommandExposesItsScopeAndRedirectOptions(): void
    {
        $help = $this->runCli('help oauth:client:register');

        foreach (['--redirect-uri', '--scope', '--confidential', 'client-id'] as $token) {
            self::assertStringContainsString($token, $help, $token . ' is missing from the command help');
        }
    }

    /**
     * S-hub-once-18 r1: the real bin/phlix sweep on a host with BOTH arr
     * backends configured and no reachable store must exit through the
     * command's honest FAILURE render — never 255. The 255 class is the
     * critical this round convicted: the sweep's CLI transport is the
     * coroutine-hooked Swoole HTTP client, and an unwrapped dial from a
     * plain CLI stack raises an uncatchable Swoole\Error that kills the
     * process before any degrade warning runs. The command now wraps the
     * sweep in Swoole\Coroutine\run when the extension is present; this
     * subprocess leg pins the composition as wired into the real binary
     * (the unit conviction on the wrapper itself lives in
     * RequestsCheckAvailabilityCommandTest).
     */
    public function testTheAvailabilitySweepExitsHonestlyAndNeverWithAFatal(): void
    {
        $root = dirname(__DIR__, 3);

        $command = sprintf(
            'HUB_DB_HOST=127.0.0.1 HUB_DB_PORT=1 HUB_DB_USER=nobody HUB_DB_PASSWORD=nothing '
            . 'HUB_DB_NAME=nothing HUB_SONARR_ENABLED=1 HUB_SONARR_URL=http://127.0.0.1:1 '
            . 'HUB_SONARR_API_KEY=test HUB_RADARR_ENABLED=1 HUB_RADARR_URL=http://127.0.0.1:1 '
            . 'HUB_RADARR_API_KEY=test %s %s requests:check-availability 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($root . '/bin/phlix'),
        );

        $lines = [];
        exec($command, $lines, $exitCode);
        $output = implode("\n", $lines);

        self::assertNotSame(
            255,
            $exitCode,
            "the sweep died with a PHP fatal instead of the command's own exit path:\n" . $output,
        );
        self::assertSame(
            1,
            $exitCode,
            "expected the honest FAILURE render (exit 1), got {$exitCode}:\n" . $output,
        );
        // S-edge-038 moved the first store contact: the sweep's advisory lock
        // is evaluated before the manager is resolved, so on a host with no
        // reachable store the honest FAILURE render is now the lock-evaluation
        // refusal (fail-closed — the sweep never runs unguarded). The contract
        // this leg exists to pin is unchanged: the exit travels through the
        // command's own error path, never a 255 fatal.
        self::assertStringContainsString('Could not evaluate GET_LOCK', $output);
    }

    /**
     * S-hub-identity-09: the MUTATING commands now compose a real audit sink
     * in bin/phlix. A wrong constructor shape would fatal (exit 255) at script
     * boot or lose the lazy-socket law; the honest outcome on a dead database
     * is the command's OWN failure render (exit 1, "User creation failed:") —
     * the audit factory is behind the same lazy discipline as every other
     * dependency and must never be what breaks.
     */
    public function testMutatingUserCreateComposesItsAuditSinkAndFailsHonestly(): void
    {
        $root = dirname(__DIR__, 3);

        $command = sprintf(
            'HUB_DB_HOST=127.0.0.1 HUB_DB_PORT=1 HUB_DB_USER=nobody HUB_DB_PASSWORD=nothing '
            . 'HUB_DB_NAME=nothing %s %s user:create wiring_probe --email=wiring@probe.invalid '
            . '--password=wiring-secret-1 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($root . '/bin/phlix'),
        );

        $lines = [];
        exec($command, $lines, $exitCode);
        $output = implode("\n", $lines);

        self::assertNotSame(
            255,
            $exitCode,
            "user:create died with a PHP fatal instead of the command's own exit path — "
            . "the audit-sink composition in bin/phlix is broken:\n" . $output,
        );
        self::assertSame(
            1,
            $exitCode,
            "expected the honest FAILURE render (exit 1), got {$exitCode}:\n" . $output,
        );
        self::assertStringContainsString('User creation failed:', $output);
    }

    /**
     * Run `php bin/phlix <args>` and return stdout+stderr.
     *
     * `HUB_DB_HOST` is pointed at an unroutable port so that ANY attempt to
     * connect fails loudly and fast, instead of silently succeeding against a
     * developer's local database and hiding an eager factory.
     */
    private function runCli(string $args): string
    {
        $root = dirname(__DIR__, 3);

        $command = sprintf(
            'HUB_DB_HOST=127.0.0.1 HUB_DB_PORT=1 HUB_DB_USER=nobody HUB_DB_PASSWORD=nothing '
            . 'HUB_DB_NAME=nothing %s %s %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($root . '/bin/phlix'),
            $args,
        );

        $lines = [];
        exec($command, $lines, $exitCode);

        $output = implode("\n", $lines);

        self::assertSame(0, $exitCode, 'bin/phlix ' . $args . ' exited ' . $exitCode . ":\n" . $output);

        return $output;
    }
}
