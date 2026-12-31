<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Console\Commands;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Hub\Auth\PasswordResetService;
use Phlix\Hub\Console\Commands\ResetPeekCommand;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function bin2hex;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function hash;
use function is_array;
use function mkdir;
use function random_bytes;
use function substr;
use function sys_get_temp_dir;
use function token_get_all;
use function trim;
use function unlink;

/**
 * Unit tests for {@see ResetPeekCommand} (finding phlix-hub-identity-009).
 *
 * Three laws, matching the acceptance:
 *
 *  1. the operator door WORKS — a live row's token is printed to the terminal
 *     (the CommandTester display is the terminal here);
 *  2. it is a PEEK, not a spend and not a broadcast — no store mutation on
 *     any path, and a source-shape test convicts (by name) any write sink
 *     that is not the console output;
 *  3. it REFUSES on non-live rows — consumed, expired and no-record all exit
 *     non-zero with the token nowhere in the output.
 *
 * The verification leg matters: the command must not print whatever a file
 * happens to contain — it prints a value only when that value hashes to the
 * stored token_hash. A tampered hand-off file is refused, not echoed.
 *
 * @package Phlix\Hub\Tests\Unit\Console\Commands
 */
final class ResetPeekCommandTest extends TestCase
{
    private const USER = '11111111-2222-4222-8222-333333333333';

    private string $handoffDir = '';

    #[\Override]
    protected function setUp(): void
    {
        $dir = sys_get_temp_dir() . '/phlix-hub-peek-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0700, true));
        $this->handoffDir = $dir;
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach (glob($this->handoffDir . '/*') ?: [] as $leftover) {
            unlink($leftover);
        }
        @rmdir($this->handoffDir);
        $this->handoffDir = '';
    }

    /**
     * Write a hand-off file in the mint's exact shape: `reset-*-{fp}.txt`
     * carrying a `token: ` line.
     */
    private function handoff(string $rawToken, ?string $hashOverride = null): string
    {
        $fp = substr($hashOverride ?? hash('sha256', $rawToken), 0, 16);
        $path = $this->handoffDir . '/reset-scratch-' . $fp . '.txt';
        self::assertIsInt(file_put_contents(
            $path,
            "phlix-hub password reset hand-off — SINGLE USE, delete after reading\n"
            . 'user_id: ' . self::USER . "\n"
            . 'token: ' . $rawToken . "\n"
            . 'expires_in_seconds: 3600\n'
            . 'issued_at: 2026-12-31T00:00:00+00:00\n',
        ));

        return $path;
    }

    /**
     * @param PasswordResetService&MockObject $service
     */
    private function tester(PasswordResetService $service): CommandTester
    {
        $application = new Application();
        $application->add(new ResetPeekCommand(
            static fn(): PasswordResetService => $service,
            fn(): string => $this->handoffDir,
        ));

        return new CommandTester($application->find('reset:peek'));
    }

    /**
     * A store double whose ONLY reachable method is the peek read.
     *
     * @param list<array<string, string>> $rows
     * @param callable(): void|null       $onPeek
     */
    private function store(array $rows, ?callable $onPeek = null): PasswordResetService&MockObject
    {
        $service = $this->createMock(PasswordResetService::class);
        $service->expects(self::never())->method('issue');
        $service->expects(self::never())->method('consume');
        $service->expects(self::never())->method('revokeOutstandingFor');
        $service->expects(self::never())->method('pruneExpired');
        $service->expects(self::once())->method('peekRowsFor')
            ->with(self::USER)
            ->willReturnCallback(static function () use ($rows, $onPeek): array {
                if ($onPeek !== null) {
                    $onPeek();
                }

                return $rows;
            });

        return $service;
    }

    public function testLiveRowPrintsTheVerifiedTokenToTheTerminal(): void
    {
        $raw = bin2hex(random_bytes(32));
        $path = $this->handoff($raw);
        $service = $this->store([[
            'id' => 'r-1',
            'token_hash' => hash('sha256', $raw),
            'expires_at' => '2026-12-31 12:00:00',
            'state' => 'live',
        ]]);

        $tester = $this->tester($service);
        $exit = $tester->execute(['user-id' => self::USER]);

        self::assertSame(Command::SUCCESS, $exit);
        $display = $tester->getDisplay();
        self::assertStringContainsString(
            'token:        ' . $raw,
            $display,
            'the live token must reach the operator terminal',
        );
        self::assertStringContainsString(self::USER, $display);
        self::assertStringContainsString('r-1', $display);
        self::assertStringContainsString('Printed to this terminal only', $display);

        // The peek leaves the hand-off file exactly where the mint put it —
        // deleting it is the operator's call, not the command's.
        self::assertFileExists($path);
        self::assertStringContainsString($raw, (string) file_get_contents($path));
    }

    public function testJsonModeEmitsTheTokenInsideTheSharedEnvelope(): void
    {
        $raw = bin2hex(random_bytes(32));
        $this->handoff($raw);
        $service = $this->store([[
            'id' => 'r-1',
            'token_hash' => hash('sha256', $raw),
            'expires_at' => '2026-12-31 12:00:00',
            'state' => 'live',
        ]]);

        $tester = $this->tester($service);
        $exit = $tester->execute(['user-id' => self::USER, '--json' => true]);

        self::assertSame(Command::SUCCESS, $exit);
        // Exact envelope bytes, the UserListCommandTest idiom: the token rides
        // under `data[0].token` and nothing else may appear in the line.
        $expected = '{"ok":true,"data":[{"row_id":"r-1","expires_at":"2026-12-31 12:00:00","token":"'
            . $raw . '"}]}';
        self::assertSame($expected, trim($tester->getDisplay()));
    }

    public function testConsumedRowIsRefusedAndPrintsNothing(): void
    {
        $raw = bin2hex(random_bytes(32));
        $this->handoff($raw);
        $service = $this->store([[
            'id' => 'r-1',
            'token_hash' => hash('sha256', $raw),
            'expires_at' => '2026-12-31 12:00:00',
            'state' => 'consumed',
        ]]);

        $tester = $this->tester($service);
        $exit = $tester->execute(['user-id' => self::USER]);

        self::assertSame(Command::FAILURE, $exit);
        $display = $tester->getDisplay();
        self::assertStringContainsString('already consumed', $display);
        self::assertStringNotContainsString($raw, $display, 'a spent credential never reaches any output');
    }

    public function testExpiredRowIsRefusedAndPrintsNothing(): void
    {
        $raw = bin2hex(random_bytes(32));
        $this->handoff($raw);
        $service = $this->store([[
            'id' => 'r-1',
            'token_hash' => hash('sha256', $raw),
            'expires_at' => '2026-12-31 11:00:00',
            'state' => 'expired',
        ]]);

        $tester = $this->tester($service);
        $exit = $tester->execute(['user-id' => self::USER]);

        self::assertSame(Command::FAILURE, $exit);
        $display = $tester->getDisplay();
        self::assertStringContainsString('has expired', $display);
        self::assertStringNotContainsString($raw, $display);
    }

    public function testNoRowOnRecordIsRefused(): void
    {
        $service = $this->store([]);

        $tester = $this->tester($service);
        $exit = $tester->execute(['user-id' => self::USER]);

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('No password-reset token on record', $tester->getDisplay());
    }

    public function testAHandoffValueThatDoesNotMatchTheStoredHashIsRefused(): void
    {
        // The file claims a token; the store's receipt says otherwise. Printing
        // it would launder a tampered (or stale) value as spendable.
        $claimed = bin2hex(random_bytes(32));
        $other = bin2hex(random_bytes(32));
        $this->handoff($claimed, hash('sha256', $other));
        $service = $this->store([[
            'id' => 'r-1',
            'token_hash' => hash('sha256', $other),
            'expires_at' => '2026-12-31 12:00:00',
            'state' => 'live',
        ]]);

        $tester = $this->tester($service);
        $exit = $tester->execute(['user-id' => self::USER]);

        self::assertSame(Command::FAILURE, $exit);
        $display = $tester->getDisplay();
        self::assertStringContainsString('no readable hand-off file', $display);
        self::assertStringNotContainsString($claimed, $display);
    }

    public function testLiveRowWithNoHandoffFileIsRefusedNotHalfPrinted(): void
    {
        $raw = bin2hex(random_bytes(32));
        $service = $this->store([[
            'id' => 'r-1',
            'token_hash' => hash('sha256', $raw),
            'expires_at' => '2026-12-31 12:00:00',
            'state' => 'live',
        ]]);

        $tester = $this->tester($service);
        $exit = $tester->execute(['user-id' => self::USER]);

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringNotContainsString($raw, $tester->getDisplay());
    }

    public function testEmptyUserIdIsAnInputRefusalBeforeAnyStoreContact(): void
    {
        $service = $this->createMock(PasswordResetService::class);
        $service->expects(self::never())->method('peekRowsFor');

        $tester = $this->tester($service);
        $exit = $tester->execute(['user-id' => '   ']);

        self::assertSame(Command::INVALID, $exit);
        self::assertStringContainsString('user-id must be non-empty', $tester->getDisplay());
    }

    public function testStoreFailureExitsOneThroughTheRenderedError(): void
    {
        $service = $this->createMock(PasswordResetService::class);
        $service->method('peekRowsFor')->willThrowException(new RuntimeException('db down'));

        $tester = $this->tester($service);
        $exit = $tester->execute(['user-id' => self::USER]);

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('Reset peek failed: db down', $tester->getDisplay());
    }

    public function testThePeekIsAReadNotAWrite(): void
    {
        // Positive-control for the never-mutate law above: a drive that DOES
        // print a token still touched nothing but the read.
        $raw = bin2hex(random_bytes(32));
        $this->handoff($raw);
        $peeked = false;
        $service = $this->store([[
            'id' => 'r-1',
            'token_hash' => hash('sha256', $raw),
            'expires_at' => '2026-12-31 12:00:00',
            'state' => 'live',
        ]], static function () use (&$peeked): void {
            $peeked = true;
        });

        $tester = $this->tester($service);
        self::assertSame(Command::SUCCESS, $tester->execute(['user-id' => self::USER]));
        self::assertTrue($peeked, 'the drive reached the store exactly through the peek read');
        self::assertStringContainsString($raw, $tester->getDisplay());
    }

    /**
     * Source-shape law (the stdout-only leg of the acceptance): after comment
     * removal through PHP's own lexer, the command file may reach NO write
     * sink. Prose may name a banned call; code cannot. This is the pin that
     * convicts the mutation "make the peek command log the token" BY NAME —
     * LoggerFactory / StructuredLogger / error_log / fwrite / file_put_contents
     * / mail / queue all trip it — and it survives a rename of the message
     * text because it bans the SINKS, not strings.
     */
    public function testTheCommandSourceHasNoWriteSinkButTheConsole(): void
    {
        // This file lives at tests/Unit/Console/Commands/ — four levels up
        // reach the repo root (the AuthManagerPasswordResetTest idiom, whose
        // file sits one level shallower).
        $src = file_get_contents(dirname(__DIR__, 4) . '/src/Console/Commands/ResetPeekCommand.php');
        self::assertIsString($src);

        $stripped = self::stripComments($src);

        foreach (
            [
                'LoggerFactory',
                'StructuredLogger',
                'error_log',
                'file_put_contents',
                'fputs(',
                'fwrite(',
                'mail(',
                'Queue',
                'queue',
                'emit(',
                'send(',
            ] as $banned
        ) {
            self::assertStringNotContainsString(
                $banned,
                $stripped,
                'phlix-hub-identity-009: the operator peek must print to stdout ONLY — the command source '
                . 'reaches a banned sink (' . $banned . ')',
            );
        }

        // The read side is allowed (that is how the hand-off value is
        // recovered): file_get_contents appears, and exactly the peek read.
        self::assertStringContainsString('file_get_contents', $stripped);
        self::assertStringContainsString('peekRowsFor', $stripped);

        // And the token must travel only through $output->writeln: no echo /
        // print construct in the file at all.
        self::assertFalse(
            (bool) preg_match('/\becho\b|\bprint\b/', $stripped),
            'phlix-hub-identity-009: the peek renders through OutputInterface, never echo/print',
        );
    }

    /**
     * Comment removal through PHP's own lexer (the estate's shell-017 idiom,
     * same as AuthManagerPasswordResetTest).
     */
    private static function stripComments(string $code): string
    {
        $out = '';
        foreach (token_get_all($code) as $token) {
            if (is_array($token) && ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)) {
                continue;
            }
            $out .= is_array($token) ? $token[1] : $token;
        }

        return $out;
    }
}
