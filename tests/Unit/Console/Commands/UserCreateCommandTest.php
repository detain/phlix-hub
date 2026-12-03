<?php

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Console\Commands;

use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Console\Commands\UserCreateCommand;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Unit tests for {@see UserCreateCommand}.
 *
 * Covers field validation (INVALID), collision refusal (INVALID), repository
 * failure (FAILURE) and the success path — each in both human and `--json`
 * modes, asserting the exact envelope key order.
 *
 * @package Phlix\Hub\Tests\Unit\Console\Commands
 */
final class UserCreateCommandTest extends TestCase
{
    private function tester(UserRepository $repository): CommandTester
    {
        return new CommandTester($this->command($repository));
    }

    private function command(UserRepository $repository): Command
    {
        $application = new Application();
        $application->add(new UserCreateCommand(static fn(): UserRepository => $repository));

        return $application->find('user:create');
    }

    public function testCreatesAccountAndPrintsHumanConfirmation(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->method('usernameExists')->willReturn(false);
        $repository->method('emailExists')->willReturn(false);
        $repository->expects(self::once())->method('create')->willReturn('new-id');

        $tester = $this->tester($repository);
        $exitCode = $tester->execute([
            'username' => 'bob',
            '--email' => 'bob@example.com',
            '--password' => 'secret123',
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('Created user "bob" (new-id).', $tester->getDisplay());
    }

    public function testJsonSuccessEmitsExactEnvelope(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->method('usernameExists')->willReturn(false);
        $repository->method('emailExists')->willReturn(false);
        $repository->method('create')->willReturn('new-id');

        $tester = $this->tester($repository);
        $exitCode = $tester->execute([
            'username' => 'bob',
            '--email' => 'bob@example.com',
            '--password' => 'secret123',
            '--json' => true,
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame(
            '{"ok":true,"data":[{"id":"new-id","username":"bob",'
            . '"email":"bob@example.com","display_name":"bob"}]}',
            trim($tester->getDisplay()),
        );
    }

    public function testDisplayNameOptionFlowsIntoEnvelope(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->method('usernameExists')->willReturn(false);
        $repository->method('emailExists')->willReturn(false);
        $repository->method('create')->willReturn('new-id');

        $tester = $this->tester($repository);
        $exitCode = $tester->execute([
            'username' => 'bob',
            '--email' => 'bob@example.com',
            '--password' => 'secret123',
            '--display-name' => 'Bobby',
            '--json' => true,
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('"display_name":"Bobby"', trim($tester->getDisplay()));
    }

    public function testShortUsernameExitsInvalidBothModes(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->expects(self::never())->method('create');

        $plain = $this->tester($repository);
        self::assertSame(
            Command::INVALID,
            $plain->execute(['username' => 'ab', '--email' => 'a@b.com', '--password' => 'x']),
        );
        self::assertStringContainsString('Username must be 3-50 characters', $plain->getDisplay());

        $json = $this->tester($repository);
        self::assertSame(
            Command::INVALID,
            $json->execute(['username' => 'ab', '--email' => 'a@b.com', '--password' => 'x', '--json' => true]),
        );
        self::assertStringContainsString('Username must be 3-50 characters', trim($json->getDisplay()));
    }

    public function testInvalidEmailExitsInvalid(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->expects(self::never())->method('create');

        $tester = $this->tester($repository);
        $exitCode = $tester->execute([
            'username' => 'bob',
            '--email' => 'not-an-email',
            '--password' => 'secret123',
        ]);

        self::assertSame(Command::INVALID, $exitCode);
        self::assertStringContainsString('Invalid email format', $tester->getDisplay());
    }

    public function testEmptyPasswordExitsInvalid(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->expects(self::never())->method('create');

        $tester = $this->tester($repository);
        $exitCode = $tester->execute([
            'username' => 'bob',
            '--email' => 'bob@example.com',
            '--password' => '',
        ]);

        self::assertSame(Command::INVALID, $exitCode);
        self::assertStringContainsString('A password is required', $tester->getDisplay());
    }

    /**
     * F-LOW: an OMITTED --password in a scripted (non-interactive) run reads
     * exactly one line from the input stream instead of demanding the secret
     * on the command line (process table / shell history exposure).
     */
    public function testOmittedPasswordReadsOneLineFromStream(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->method('usernameExists')->willReturn(false);
        $repository->method('emailExists')->willReturn(false);
        $repository->expects(self::once())
            ->method('create')
            ->with(self::callback(static fn (array $data): bool => $data['password'] === 'piped-secret'))
            ->willReturn('new-id');

        $command = $this->command($repository);
        $input = new ArrayInput(
            ['username' => 'bob', '--email' => 'bob@example.com'],
            $command->getDefinition(),
        );
        $input->setInteractive(false);
        $stream = fopen('data://text/plain,piped-secret' . "\n" . 'trailing-ignored', 'r');
        self::assertIsResource($stream);
        $input->setStream($stream);

        self::assertSame(Command::SUCCESS, $command->run($input, new BufferedOutput()));
    }

    public function testOmittedPasswordWithoutStreamFailsValidation(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->expects(self::never())->method('create');

        $command = $this->command($repository);
        $input = new ArrayInput(
            ['username' => 'bob', '--email' => 'bob@example.com'],
            $command->getDefinition(),
        );
        $input->setInteractive(false);
        // Empty stream: fgets returns false immediately -> no password.
        $emptyStream = fopen('data://text/plain,', 'r');
        self::assertIsResource($emptyStream);
        $input->setStream($emptyStream);
        $output = new BufferedOutput();

        self::assertSame(Command::INVALID, $command->run($input, $output));
        self::assertStringContainsString('A password is required', $output->fetch());
    }

    public function testUsernameCollisionExitsInvalid(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->method('usernameExists')->willReturn(true);
        $repository->expects(self::never())->method('create');

        $tester = $this->tester($repository);
        $exitCode = $tester->execute([
            'username' => 'bob',
            '--email' => 'bob@example.com',
            '--password' => 'secret123',
        ]);

        self::assertSame(Command::INVALID, $exitCode);
        self::assertStringContainsString('Username already exists: bob', $tester->getDisplay());
    }

    public function testRepositoryFailureExitsOne(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->method('usernameExists')->willReturn(false);
        $repository->method('emailExists')->willReturn(false);
        $repository->method('create')->willThrowException(new RuntimeException('db down'));

        $tester = $this->tester($repository);
        $exitCode = $tester->execute([
            'username' => 'bob',
            '--email' => 'bob@example.com',
            '--password' => 'secret123',
            '--json' => true,
        ]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('User creation failed: db down', trim($tester->getDisplay()));
    }

    /**
     * S-hub-identity-08 (finding phlix-hub-identity-006): out-of-bounds
     * passwords must be refused with the register() seam message printed
     * byte-identical — same words, same lack of trailing period — through
     * {@see PasswordHasher::lengthPolicyFailure()}, never a CLI-local copy.
     */
    public function testCliRegistrationFieldParityRefusesTooShortPasswordWithRegisterMessage(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->expects(self::never())->method('create');

        $tester = $this->tester($repository);
        $exitCode = $tester->execute(
            ['username' => 'bob', '--email' => 'bob@example.com', '--password' => 'short'],
            ['decorated' => false],
        );

        self::assertSame(Command::INVALID, $exitCode);
        self::assertSame("Password must be at least 8 characters\n", $tester->getDisplay());
    }

    public function testCliRegistrationFieldParityRefusesOversizedPasswordWithRegisterMessage(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->expects(self::never())->method('create');

        $tester = $this->tester($repository);
        $exitCode = $tester->execute(
            ['username' => 'bob', '--email' => 'bob@example.com', '--password' => str_repeat('a', 4097)],
            ['decorated' => false],
        );

        self::assertSame(Command::INVALID, $exitCode);
        self::assertSame("Password must be at most 4096 characters\n", $tester->getDisplay());
    }

    /**
     * Both bounds are INCLUSIVE on the accept side: an 8-char and a 4096-char
     * password sail past the seam untouched (the refusal tests above pin the
     * fail side; these pin that the comparison is < / > and never <= / >=).
     */
    public function testCliRegistrationFieldParityAcceptsBoundaryLengthPasswords(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->method('usernameExists')->willReturn(false);
        $repository->method('emailExists')->willReturn(false);
        $repository->expects(self::exactly(2))->method('create')->willReturn('new-id');

        foreach (['abcdefgh', str_repeat('a', 4096)] as $password) {
            $tester = $this->tester($repository);
            self::assertSame(
                Command::SUCCESS,
                $tester->execute([
                    'username' => 'bob',
                    '--email' => 'bob@example.com',
                    '--password' => $password,
                ]),
                'Boundary-length passwords must reach the repository, not the refusal seam.',
            );
        }
    }

    /**
     * S-hub-identity-08 (finding phlix-hub-identity-031): the username field
     * runs through the ONE shared predicate — {@see AuthManager::usernameContractFailure()}
     * — so both paths refuse a dotted name with the same words; the CLI line
     * carries the trailing-period decoration the console renderer appends,
     * while register()'s throw is period-less.
     */
    public function testCliRegistrationFieldParitySharedUsernameContractRefusesDottedName(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->expects(self::never())->method('create');

        $tester = $this->tester($repository);
        $exitCode = $tester->execute(
            ['username' => 'first.last', '--email' => 'fl@example.com', '--password' => 'secret123'],
            ['decorated' => false],
        );

        self::assertSame(Command::INVALID, $exitCode);
        self::assertSame("Username must be alphanumeric with underscores only.\n", $tester->getDisplay());
    }
}
