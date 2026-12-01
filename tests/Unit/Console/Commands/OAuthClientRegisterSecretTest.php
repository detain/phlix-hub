<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Console\Commands;

use Phlix\Hub\Console\Commands\OAuthClientRegisterCommand;
use Phlix\Hub\OAuth\OAuthClientRegistry;
use Phlix\Hub\OAuth\OAuthScopes;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Workerman\MySQL\Connection;

/**
 * Unit tests for the secret-supply paths of {@see OAuthClientRegisterCommand}
 * (identity findings 029/030).
 *
 * The old behavior: a PRESENT-but-empty `--secret=` (the classic
 * unset-shell-variable slip, `--secret=$SECRET`) passed the empty string
 * through to the registry, which hashed it to null — silently downgrading a
 * confidential intent to a PUBLIC client and printing SUCCESS. Every case
 * here pins that the refusal is loud, and that the new stdin / hidden-prompt
 * forms never force a secret onto the process table.
 *
 * @package Phlix\Hub\Tests\Unit\Console\Commands
 */
final class OAuthClientRegisterSecretTest extends TestCase
{
    private const string DICTATED = 'dictated-by-other-side-xyz';

    private function tester(Connection $db): CommandTester
    {
        $application = new Application();
        $application->add(
            new OAuthClientRegisterCommand(static fn(): OAuthClientRegistry => new OAuthClientRegistry($db)),
        );

        return new CommandTester($application->find('oauth:client:register'));
    }

    /**
     * @return array<string, mixed>
     */
    private function baseInput(): array
    {
        return [
            'client-id'      => 'secret-test-client',
            'name'           => 'Secret Test',
            '--redirect-uri' => ['https://example.invalid/cb'],
            '--scope'        => [OAuthScopes::PROFILE_READ],
        ];
    }

    /**
     * Mock that must NEVER see a write: the refusal happens before the
     * registry is even constructed.
     *
     * @param Connection&\PHPUnit\Framework\MockObject\MockObject $db
     */
    private function dbExpectingNoWrite(Connection $db): void
    {
        $db->expects(self::never())->method('query');
    }

    /**
     * Mock that captures the single INSERT's bind array for inspection.
     *
     * @param Connection&\PHPUnit\Framework\MockObject\MockObject $db
     * @param array<string,mixed>|null                          $captured
     */
    private function dbCapturingInsert(Connection $db, ?array &$captured): void
    {
        $db->expects(self::once())
            ->method('query')
            ->with(
                self::stringContains('INSERT INTO oauth_clients'),
                self::callback(function (array $params) use (&$captured): bool {
                    $captured = $params;

                    return true;
                }),
            )
            ->willReturn(1);
    }

    public function testEmptySecretIsRefusedNotDowngraded(): void
    {
        $db = $this->createMock(Connection::class);
        $this->dbExpectingNoWrite($db);

        $tester = $this->tester($db);
        $exitCode = $tester->execute(
            $this->baseInput() + ['--secret' => ''],
            ['interactive' => false],
        );

        self::assertSame(Command::INVALID, $exitCode);
        $display = $tester->getDisplay();
        self::assertStringContainsString('Refused:', $display);
        self::assertStringContainsString('--secret was given an empty value', $display);
        self::assertStringNotContainsString('Registered OAuth client', $display);
        self::assertStringNotContainsString('client_secret:', $display);
    }

    public function testEmptySecretIsRefusedEvenUnderConfidential(): void
    {
        $db = $this->createMock(Connection::class);
        $this->dbExpectingNoWrite($db);

        $tester = $this->tester($db);
        $exitCode = $tester->execute(
            $this->baseInput() + ['--secret' => '', '--confidential' => true],
            ['interactive' => false],
        );

        self::assertSame(Command::INVALID, $exitCode);
        $display = $tester->getDisplay();
        self::assertStringContainsString('Refused:', $display);
        self::assertStringContainsString('--secret was given an empty value', $display);
        self::assertStringNotContainsString('Registered OAuth client', $display);
    }

    public function testExplicitDictatedSecretIsHashedAndPrintedOnce(): void
    {
        $db = $this->createMock(Connection::class);
        $bind = null;
        $this->dbCapturingInsert($db, $bind);

        $tester = $this->tester($db);
        $exitCode = $tester->execute(
            $this->baseInput() + ['--secret' => self::DICTATED],
            ['interactive' => false],
        );

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertIsArray($bind);
        self::assertSame(hash('sha256', self::DICTATED), $bind['client_secret_hash']);
        self::assertSame(1, $bind['is_confidential']);
        // Printed exactly once (the one-time reveal), and the hash never leaks.
        self::assertSame(1, substr_count($tester->getDisplay(), self::DICTATED));
        self::assertStringNotContainsString(hash('sha256', self::DICTATED), $tester->getDisplay());
    }

    public function testDashSecretReadsExactlyOneLineFromStdin(): void
    {
        $db = $this->createMock(Connection::class);
        $bind = null;
        $this->dbCapturingInsert($db, $bind);

        $tester = $this->tester($db);
        $tester->setInputs(['piped-secret', 'trailing-ignored']);
        $exitCode = $tester->execute(
            $this->baseInput() + ['--secret' => '-'],
            ['interactive' => false],
        );

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertIsArray($bind);
        self::assertSame(hash('sha256', 'piped-secret'), $bind['client_secret_hash']);
        $display = $tester->getDisplay();
        self::assertStringNotContainsString('trailing-ignored', $display);
        self::assertSame(1, substr_count($display, 'piped-secret'));
    }

    public function testBareSecretNonInteractiveReadsStdinLine(): void
    {
        $db = $this->createMock(Connection::class);
        $bind = null;
        $this->dbCapturingInsert($db, $bind);

        $tester = $this->tester($db);
        $tester->setInputs(['bare-stdin-secret']);
        $exitCode = $tester->execute(
            $this->baseInput() + ['--secret' => null],
            ['interactive' => false],
        );

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertIsArray($bind);
        self::assertSame(hash('sha256', 'bare-stdin-secret'), $bind['client_secret_hash']);
    }

    public function testBareSecretInteractiveUsesHiddenPrompt(): void
    {
        $db = $this->createMock(Connection::class);
        $bind = null;
        $this->dbCapturingInsert($db, $bind);

        $tester = $this->tester($db);
        $tester->setInputs(['typed-secret']);
        $exitCode = $tester->execute($this->baseInput() + ['--secret' => null]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertIsArray($bind);
        self::assertSame(hash('sha256', 'typed-secret'), $bind['client_secret_hash']);
        $display = $tester->getDisplay();
        self::assertStringContainsString('Client secret (input hidden):', $display);
        // The hidden answer is never echoed: it appears exactly once, in the
        // one-time reveal line — not in the prompt transcript.
        self::assertSame(1, substr_count($display, 'typed-secret'));
    }

    public function testDashSecretWithEmptyStdinIsRefused(): void
    {
        $db = $this->createMock(Connection::class);
        $this->dbExpectingNoWrite($db);

        $tester = $this->tester($db);
        $exitCode = $tester->execute(
            $this->baseInput() + ['--secret' => '-'],
            ['interactive' => false],
        );

        self::assertSame(Command::INVALID, $exitCode);
        $display = $tester->getDisplay();
        self::assertStringContainsString('Refused:', $display);
        self::assertStringContainsString('produced an empty value', $display);
        self::assertStringNotContainsString('Registered OAuth client', $display);
    }

    public function testAbsentSecretUnderConfidentialStillGeneratesAndPrintsOnce(): void
    {
        $db = $this->createMock(Connection::class);
        $bind = null;
        $this->dbCapturingInsert($db, $bind);

        $tester = $this->tester($db);
        $exitCode = $tester->execute(
            $this->baseInput() + ['--confidential' => true],
            ['interactive' => false],
        );

        self::assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        self::assertSame(1, preg_match('/client_secret:\s+([0-9a-f]{64})/', $display, $matches));
        $generated = $matches[1] ?? '';
        self::assertNotSame('', $generated);
        self::assertIsArray($bind);
        self::assertSame(hash('sha256', $generated), $bind['client_secret_hash']);
        self::assertSame(1, $bind['is_confidential']);
        // Generated and shown exactly once.
        self::assertSame(1, substr_count($display, $generated));
    }

    public function testOmittedSecretAndConfidentialRegistersPublicClient(): void
    {
        $db = $this->createMock(Connection::class);
        $bind = null;
        $this->dbCapturingInsert($db, $bind);

        $tester = $this->tester($db);
        $exitCode = $tester->execute($this->baseInput(), ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertIsArray($bind);
        self::assertSame(0, $bind['is_confidential']);
        self::assertNull($bind['client_secret_hash']);
        self::assertStringNotContainsString('client_secret:', $tester->getDisplay());
    }
}
