<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Relay;

use Generator;
use Phlix\Hub\Auth\TokenSessionRepository;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Hub\RelaySessionManager;
use Phlix\Hub\Relay\IdleReaper;
use Phlix\Hub\Relay\TunnelManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * Wiring pins for phlix-hub-identity-004: the revoked-session retention
 * sweep is scheduled as its OWN guarded job on the maintenance worker's
 * cycle — never on the mint path, never on the relay-worker tick — and it
 * behaves like every sibling pruner under the S-hub-once-057 per-job guards.
 *
 * The predicate itself (which rows die) is convicted against real InnoDB in
 * {@see \Phlix\Hub\Tests\Integration\Auth\TokenSessionRetentionSweepRealDbTest};
 * this file owns the SCHEDULING contract, the token 'TokenSessionRetention'
 * of the acceptance filter.
 *
 * @package Phlix\Hub\Tests\Unit\Relay
 */
final class IdleReaperTokenSessionRetentionTest extends TestCase
{
    private StructuredLogger&MockObject $logger;

    #[\Override]
    protected function setUp(): void
    {
        $this->logger = $this->createMock(StructuredLogger::class);
    }

    private function reaper(?TokenSessionRepository $tokenSessions = null): IdleReaper
    {
        return new IdleReaper(
            $this->createMock(TunnelManagerInterface::class),
            $this->logger,
            60,
            90,
            tokenSessions: $tokenSessions,
        );
    }

    public function testTheRevokedSessionSweepIsAScheduledMaintenanceJob(): void
    {
        $sessions = $this->createMock(TokenSessionRepository::class);
        $sessions
            ->expects($this->once())
            ->method('pruneRevokedSessions')
            ->willReturn(0);

        $this->reaper($sessions)->reapDbMaintenance();
    }

    public function testTheJobLabelCompletesTheNamedHistoricalContract(): void
    {
        $jobs = $this->reaper()->dbMaintenanceJobs();

        // Order law (S-hub-once-057): insertion order is historical order —
        // the new section joins at the END, and its label is the scheduled
        // contract the timer iterates.
        $this->assertSame('prune_revoked_token_sessions', array_key_last($jobs));
    }

    public function testAnUnwiredStoreNoOpsTheJobCleanly(): void
    {
        // Null-safe-chain parity with every sibling: an unwired store must
        // complete the whole cycle, not throw out of the timer.
        $this->reaper(null)->reapDbMaintenance();
        $this->addToAssertionCount(1);
    }

    public function testTheSweepStillRunsWhenAnEarlierNeighbourThrows(): void
    {
        // The starvation fix, pointed at THIS job: the first section (reap
        // _stale_sessions) exploding must not stop the retention sweep from
        // being reached in the same cycle.
        $sessionManager = $this->createMock(RelaySessionManager::class);
        $sessionManager
            ->method('reapStaleSessions')
            ->willThrowException(new RuntimeException('db gone away'));

        $sessions = $this->createMock(TokenSessionRepository::class);
        $sessions
            ->expects($this->once())
            ->method('pruneRevokedSessions')
            ->willReturn(0);

        $reaper = new IdleReaper(
            $this->createMock(TunnelManagerInterface::class),
            $this->logger,
            60,
            90,
            $sessionManager,
            tokenSessions: $sessions,
        );

        $failure = null;
        $reaper->runDbMaintenanceJobsGuarded(static function (?Throwable $e) use (&$failure): void {
            $failure = $e;
        });

        $this->assertInstanceOf(RuntimeException::class, $failure, 'the neighbour failure is still reported');
    }

    public function testAThrowingSweepIsAttributedToItsOwnJobLabel(): void
    {
        $sessions = $this->createMock(TokenSessionRepository::class);
        $sessions
            ->method('pruneRevokedSessions')
            ->willThrowException(new RuntimeException('sweep blew up'));

        $this->logger
            ->expects($this->once())
            ->method('error')
            ->with(
                $this->anything(),
                $this->callback(static fn (array $context): bool => ($context['job'] ?? null)
                    === 'prune_revoked_token_sessions'
                    && ($context['error'] ?? null) === 'sweep blew up'),
            );

        // The guarded path is what the timer holds (S-hub-once-057); the
        // attribution contract lives there.
        $this->reaper($sessions)->runDbMaintenanceJobsGuarded();
    }

    public function testTheSweepNeverRunsOnTheRelayWorkerTickPath(): void
    {
        // HB-2.6 data locality: tick() is the relay-worker's IN-MEMORY pass;
        // a DB sweep wired in there would run once per relay worker fork and
        // multiply contention. The job list above is its only home besides
        // the unguarded aggregate.
        $tunnelManager = $this->createMock(TunnelManagerInterface::class);
        $tunnelManager->method('allTunnels')->willReturn($this->noTunnels());

        $sessions = $this->createMock(TokenSessionRepository::class);
        $sessions
            ->expects($this->never())
            ->method('pruneRevokedSessions');

        $reaper = new IdleReaper($tunnelManager, $this->logger, 60, 90, tokenSessions: $sessions);

        $this->assertSame(0, $reaper->tick());
    }

    public function testTheMintPathStaysFreeOfTheSessionSweep(): void
    {
        // recordGrant() may keep its GRANT prune (different table,
        // mint-adjacent garbage) but must never gain a session-table sweep:
        // identity reads stay clean of side-effect deletes. Source-slice pin
        // — the text is the contract this test exists to keep.
        $src = (string) file_get_contents(__DIR__ . '/../../../src/Auth/TokenSessionRepository.php');
        $start = strpos($src, 'public function recordGrant(');
        if (!is_int($start)) {
            $this->fail('recordGrant() slice anchor missing from the family store');
        }
        $rest = substr($src, $start + strlen('public function recordGrant('));
        $end = strpos((string) $rest, "\n    public function ");
        $body = $end === false ? (string) $rest : substr((string) $rest, 0, $end);

        $this->assertStringContainsString('pruneExpired()', $body, 'the grant prune stays wired at mint');
        $this->assertStringNotContainsString(
            'pruneRevokedSessions',
            $body,
            'the session retention sweep must not join the mint path (identity-004 wiring law)',
        );
    }

    /**
     * The manager contract returns a Generator, so an empty tunnel view is
     * one that yields nothing (same idiom the IdleReaperTest twin uses).
     */
    private function noTunnels(): Generator
    {
        yield from [];
    }
}
