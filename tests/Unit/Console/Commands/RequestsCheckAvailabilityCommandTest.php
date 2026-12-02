<?php

/**
 * Phlix hub component: Commands tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Console\Commands;

use Phlix\Hub\Console\Commands\RequestsCheckAvailabilityCommand;
use Phlix\Hub\Requests\RequestManager;
use Phlix\Hub\Tests\Support\DecodedJsonAssertions;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function class_exists;
use function extension_loaded;
use function json_decode;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * Unit tests for {@see RequestsCheckAvailabilityCommand}.
 *
 * S-hub-once-18 r1 (critical): pins the composition contract. On ext-swoole
 * hosts the sweep MUST execute inside a coroutine — the CLI's arr transport
 * is the coroutine-hooked Swoole HTTP client, and dialing it from a plain
 * CLI stack raises an uncatchable Swoole\Error (exit 255) that no try/catch
 * in the command or the manager can survive. The cid probe runs INSIDE the
 * real checkAvailableRequests() call, so a refactor that drops the wrapper
 * reddens this test rather than the hub's cron.
 *
 * The remaining legs pin the command's own contract (success render,
 * failure render incl. the by-reference rethrow arm, JSON envelopes).
 *
 * @package Phlix\Hub\Tests\Unit\Console\Commands
 */
#[AllowMockObjectsWithoutExpectations]
final class RequestsCheckAvailabilityCommandTest extends TestCase
{
    use DecodedJsonAssertions;

    private function tester(\Closure $managerFactory): CommandTester
    {
        $application = new Application();
        $application->add(new RequestsCheckAvailabilityCommand($managerFactory));

        return new CommandTester($application->find('requests:check-availability'));
    }

    public function testTheSweepRunsInsideACoroutineWhenSwooleIsLoaded(): void
    {
        if (!extension_loaded('swoole')) {
            self::markTestSkipped('ext-swoole is not loaded in this PHP binary');
        }

        $seenCid = null;
        $manager = $this->createMock(RequestManager::class);
        $manager->method('checkAvailableRequests')
            ->willReturnCallback(static function () use (&$seenCid): array {
                $seenCid = class_exists(\Swoole\Coroutine::class) ? \Swoole\Coroutine::getCid() : -1;

                return [];
            });

        $tester = $this->tester(static fn (): RequestManager => $manager);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertIsInt($seenCid);
        self::assertGreaterThan(
            0,
            $seenCid,
            'the sweep must execute inside a coroutine — the CLI arr transport fatals '
            . '(uncatchable Swoole\Error, exit 255) when dialed from a plain CLI stack',
        );
    }

    public function testAPromotingSweepReportsEveryTransitionedRequestId(): void
    {
        $manager = $this->createMock(RequestManager::class);
        $manager->method('checkAvailableRequests')->willReturn(['req-1', 'req-2']);

        $tester = $this->tester(static fn (): RequestManager => $manager);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        $display = $tester->getDisplay();
        self::assertStringContainsString('Promoted 2 request(s) to available.', $display);
        self::assertStringContainsString('req-1', $display);
        self::assertStringContainsString('req-2', $display);
    }

    public function testAnEmptySweepExitsZeroAndSaysSo(): void
    {
        $manager = $this->createMock(RequestManager::class);
        $manager->method('checkAvailableRequests')->willReturn([]);

        $tester = $this->tester(static fn (): RequestManager => $manager);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('Promoted 0 request(s) to available.', $tester->getDisplay());
    }

    public function testAFailingSweepRendersTheErrorAndExitsFailure(): void
    {
        $manager = $this->createMock(RequestManager::class);
        $manager->method('checkAvailableRequests')
            ->willThrowException(new RuntimeException('backend exploded'));

        $tester = $this->tester(static fn (): RequestManager => $manager);

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString(
            'Availability sweep failed: backend exploded',
            $tester->getDisplay(),
            'a sweep failure must travel out of the coroutine arm and hit the command\'s '
            . 'single error render, never surface as a fatal',
        );
    }

    public function testJsonModeEmitsTheTransitionedListInASuccessEnvelope(): void
    {
        $manager = $this->createMock(RequestManager::class);
        $manager->method('checkAvailableRequests')->willReturn(['req-9']);

        $tester = $this->tester(static fn (): RequestManager => $manager);

        self::assertSame(Command::SUCCESS, $tester->execute(['--json' => true]));
        self::assertSame(
            ['ok' => true, 'data' => [['req-9']]],
            json_decode(trim($tester->getDisplay()), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testJsonModeEmitsTheErrorEnvelopeWhenTheSweepFails(): void
    {
        $manager = $this->createMock(RequestManager::class);
        $manager->method('checkAvailableRequests')
            ->willThrowException(new RuntimeException('nope'));

        $tester = $this->tester(static fn (): RequestManager => $manager);

        self::assertSame(Command::FAILURE, $tester->execute(['--json' => true]));
        $decoded = self::arrayNode(json_decode(trim($tester->getDisplay()), true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(false, $decoded['ok']);
        self::assertSame('Availability sweep failed: nope', $decoded['error']);
    }

    /**
     * The manager is resolved through the factory only inside execute():
     * registering the command (the shape `php bin/phlix list` relies on)
     * must never touch the factory, so an unresolvable factory is invisible
     * until a sweep actually runs.
     */
    public function testTheManagerFactoryIsTouchedOnlyDuringExecute(): void
    {
        $factoryCalls = 0;
        $manager = $this->createMock(RequestManager::class);
        $manager->method('checkAvailableRequests')->willReturn([]);

        $application = new Application();
        $application->add(new RequestsCheckAvailabilityCommand(
            static function () use (&$factoryCalls, $manager): RequestManager {
                $factoryCalls++;

                return $manager;
            },
        ));

        self::assertSame(
            0,
            $factoryCalls,
            'registration alone resolved the manager factory — bin/phlix list would need a database',
        );

        $tester = new CommandTester($application->find('requests:check-availability'));
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame(1, $factoryCalls);
    }

    /**
     * Belt for the rethrow arm's contract: whatever Throwable the sweep
     * raises comes back with its message intact (the coroutine arm carries
     * it by reference; a lost-or-wrapped failure would render the wrong
     * error text in production cron output).
     */
    public function testTheFailureTravelingOutOfTheCoroutineKeepsItsIdentity(): void
    {
        $boom = new RuntimeException('identity probe');
        $manager = $this->createMock(RequestManager::class);
        $manager->method('checkAvailableRequests')->willThrowException($boom);

        $tester = $this->tester(static fn (): RequestManager => $manager);

        self::assertSame(Command::FAILURE, $tester->execute([]));
        $display = $tester->getDisplay();
        self::assertStringContainsString('identity probe', $display);
        self::assertStringNotContainsString('Swoole', $display);
    }
}
