<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Console\Commands;

use Phlix\Hub\Console\Commands\SmokeJwtCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Unit tests for {@see SmokeJwtCommand}.
 *
 * The command performs a real, deterministic JWT mint → validate round-trip
 * with a throwaway test secret, so no mocking is required. Both arms are
 * pinned (finding phlix-hub-identity-033): the green round-trip and the
 * red arms reached through the tampered-token / mismatched-secret probes,
 * exercised in the post-rotation kid-stamped shape (S-hub-identity-20).
 *
 * @package Phlix\Hub\Tests\Unit\Console\Commands
 */
final class SmokeJwtCommandTest extends TestCase
{
    public function testRoundTripSucceedsAndExitsZero(): void
    {
        $application = new Application();
        $application->add(new SmokeJwtCommand());
        $tester = new CommandTester($application->find('smoke:jwt'));

        $exitCode = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode);
        $output = $tester->getDisplay();
        self::assertStringContainsString('OK: JWT round-trip succeeded', $output);
        self::assertStringContainsString('iss=phlix-hub', $output);
        self::assertStringContainsString('aud=hub', $output);
    }

    public function testKidStampedRoundTripSucceedsAndExitsZero(): void
    {
        // Post-rotation shape (S-hub-identity-20 prerequisite): the mint
        // rides a kid → secret map, the header gains the kid member, and
        // verification routes by it — the green arm must still pass.
        $tester = self::runCommand(['--mint-kid' => 'smoke-v1']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        $output = $tester->getDisplay();
        self::assertStringContainsString('OK: JWT round-trip succeeded', $output);

        // Teeth: the stamped token is byte-different from a legacy mint,
        // proving --mint-kid genuinely changed the header shape rather
        // than being silently ignored (the plain run is the control).
        self::assertNotSame(self::tokenLine(self::runCommand([])), self::tokenLine($tester));
    }

    public function testMismatchedVerifySecretExitsNonZeroWithErrorLine(): void
    {
        // Red arm, mismatched-secret case: the token is minted (kid-stamped,
        // post-rotation shape) under the smoke secret but validated under a
        // foreign secret — the command must fail loudly, never exit 0.
        $tester = self::runCommand([
            '--mint-kid' => 'smoke-v1',
            '--verify-secret' => str_repeat('f', 64),
        ]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('FAIL:', $tester->getDisplay());
    }

    public function testTamperedTokenExitsNonZeroWithErrorLine(): void
    {
        // Red arm, tampered-token case: one flipped signature character on
        // an otherwise-valid kid-stamped token must take the FAILURE exit.
        $tester = self::runCommand(['--mint-kid' => 'smoke-v1', '--tamper' => true]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('FAIL:', $tester->getDisplay());
    }

    /**
     * Run `smoke:jwt` in a fresh Application with the given tester input.
     *
     * @param array<string, mixed> $input
     */
    private static function runCommand(array $input): CommandTester
    {
        $application = new Application();
        $application->add(new SmokeJwtCommand());
        $tester = new CommandTester($application->find('smoke:jwt'));
        $tester->execute($input);

        return $tester;
    }

    /**
     * Extract the echoed token-prefix line from a command run's output.
     *
     * @throws \AssertionError when the run printed no token line
     */
    private static function tokenLine(CommandTester $tester): string
    {
        foreach (explode("\n", $tester->getDisplay()) as $line) {
            if (str_starts_with(trim($line), 'Token (first 40 chars):')) {
                return trim($line);
            }
        }

        self::fail('smoke:jwt output carried no token line');
    }
}
