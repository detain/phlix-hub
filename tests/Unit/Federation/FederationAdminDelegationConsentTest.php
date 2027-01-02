<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Federation;

use Phlix\Hub\Federation\FederationAdminDelegationConsent;
use Phlix\Hub\Tests\Support\Federation\InMemoryAdminDelegationRequestStore;
use Phlix\Hub\Tests\Support\Federation\InMemoryAdminDelegationStore;
use Phlix\Hub\Tests\Support\Federation\LostRaceRequestStore;
use Phlix\Hub\Tests\Support\Federation\PhantomClaimRequestStore;
use Phlix\Hub\Tests\Support\RecordingAuditLogger;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for {@see FederationAdminDelegationConsent} (S-tunnel-011) — the
 * only door from a pending inbound ask to a privilege row.
 *
 * Both tables are held as DATA (the estate's in-memory stores) rather than as
 * mock expectations, because every claim this class makes is about a resulting
 * state: `federation_admin_delegations` has a row / does not have a row, and
 * `federation_admin_delegation_requests` has lost its row. A `expects(never())`
 * on `grant()` would stay green if the class grew a second write path, and it
 * says nothing about what an authorization reader would see — which is the
 * whole reason the request lives in its own table (migration 080).
 *
 * @package Phlix\Hub\Tests\Unit\Federation
 */
final class FederationAdminDelegationConsentTest extends TestCase
{
    private const PEER = 'peer-master-1';
    private const USER = 'u-1';
    private const ADMIN = 'admin-9';

    private InMemoryAdminDelegationStore $delegations;

    private InMemoryAdminDelegationRequestStore $requests;

    private RecordingAuditLogger $audit;

    private FederationAdminDelegationConsent $consent;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->delegations = new InMemoryAdminDelegationStore();
        $this->requests = new InMemoryAdminDelegationRequestStore();
        $this->audit = new RecordingAuditLogger();
        $this->consent = new FederationAdminDelegationConsent(
            $this->requests,
            $this->delegations,
            $this->audit,
        );
    }

    private function ask(string $id, string $action = 'grant', string $user = self::USER): void
    {
        $this->requests->recordRequest($id, self::PEER, $user, $action);
    }

    public function testPendingListsUnansweredAsks(): void
    {
        // Distinct users: the store's UNIQUE KEY is (peer_id, user_id), so two
        // asks for the SAME pair would be one ask refreshed, not two asks —
        // which is its own leg below.
        $this->ask('r-1');
        $this->ask('r-2', 'revoke', 'u-2');

        $pending = $this->consent->pending();

        self::assertSame(['r-1', 'r-2'], array_column($pending, 'id'));

        // Deciding one leaves exactly the other standing: `pending()` reads the
        // same table the claim consumes from, so it can never show an answered
        // ask to the next admin who opens the list.
        $this->consent->confirm('r-1', self::ADMIN);
        self::assertSame(['r-2'], array_column($this->consent->pending(), 'id'));
    }

    /**
     * The happy path, and the clause the seat names: "on confirm, before/after
     * state is audit-logged". `admin_before` false / `admin_after` true is the
     * pair that says this confirm CHANGED something — without it, a confirm and
     * a reject of an already-held privilege look identical in the trail.
     */
    public function testConfirmWritesThePrivilegeAndAuditsTheBeforeAfterPair(): void
    {
        $this->ask('r-1');
        self::assertFalse($this->delegations->isUserAdminOnPeer(self::PEER, self::USER));

        $outcome = $this->consent->confirm('r-1', self::ADMIN);

        self::assertSame(FederationAdminDelegationConsent::OUTCOME_APPLIED, $outcome);
        self::assertTrue(
            $this->delegations->isUserAdminOnPeer(self::PEER, self::USER),
            'the confirm is what turns the ask into a privilege',
        );
        self::assertSame(
            [[
                'peer_id' => self::PEER,
                'user_id' => self::USER,
                'requested_action' => 'grant',
                'action' => 'confirmed',
                'admin_before' => false,
                'admin_after' => true,
                'decided_by' => self::ADMIN,
            ]],
            $this->audit->consentLines,
        );
        self::assertSame([], $this->audit->failedAuthReasons());
    }

    /**
     * The ask is CONSUMED by the decision, not flagged: no row survives, which
     * is what keeps "pending" and "granted" from ever being two answers to the
     * same question (migration 080's no-status-column law).
     */
    public function testConfirmRemovesTheRequestRow(): void
    {
        $this->ask('r-1');

        $this->consent->confirm('r-1', self::ADMIN);

        self::assertSame(0, $this->requests->pendingCount());
        self::assertNull($this->requests->getRequestById('r-1'));
    }

    /**
     * One-shot law, first half: the SECOND confirm of the same id wins nothing.
     * It must not write a second privilege row and — the part a naive
     * implementation gets wrong — must not emit a consent audit line either,
     * because a trail entry for a decision that never took effect is a lie
     * about this hub's authorization state.
     */
    public function testSecondConfirmIsRefusedWithZeroMutationAndNoConsentAudit(): void
    {
        $this->ask('r-1');
        $this->consent->confirm('r-1', self::ADMIN);
        $linesAfterFirst = $this->audit->consentLines;
        $rowsAfterFirst = $this->delegations->rows;

        $outcome = $this->consent->confirm('r-1', 'admin-10');

        self::assertSame(FederationAdminDelegationConsent::OUTCOME_ALREADY_DECIDED, $outcome);
        self::assertSame($linesAfterFirst, $this->audit->consentLines, 'no second consent line');
        self::assertSame($rowsAfterFirst, $this->delegations->rows, 'no further mutation at all');
        self::assertSame(
            ['admin_delegation_request_already_decided'],
            $this->audit->failedAuthReasons(),
            'the refused replay is still auditable, under the family the rest of this envelope uses',
        );
    }

    /**
     * One-shot law, second half: a REJECT that arrives after someone else
     * already confirmed must not revoke the resulting privilege. Two admins,
     * one answer — and the loser of the race learns it from the claim's row
     * count, never from a read it could lose against.
     */
    public function testRejectAfterConfirmLosesTheRaceAndChangesNothing(): void
    {
        $this->ask('r-1');
        $this->consent->confirm('r-1', self::ADMIN);

        $outcome = $this->consent->reject('r-1', 'admin-10');

        self::assertSame(FederationAdminDelegationConsent::OUTCOME_ALREADY_DECIDED, $outcome);
        self::assertTrue(
            $this->delegations->isUserAdminOnPeer(self::PEER, self::USER),
            'the winner of the claim owns the outcome',
        );
        self::assertSame([], $this->delegations->revokeCalls);
        self::assertCount(1, $this->audit->consentLines);
    }

    /**
     * A master that withdraws while an ask is pending removes it, and a
     * responder arriving afterwards must be refused rather than granting a
     * privilege the peer no longer wants.
     */
    public function testConfirmAfterThePeerDroppedTheAskIsRefused(): void
    {
        $this->ask('r-1');
        $this->requests->dropRequestsFor(self::PEER, self::USER);

        $outcome = $this->consent->confirm('r-1', self::ADMIN);

        self::assertSame(FederationAdminDelegationConsent::OUTCOME_ALREADY_DECIDED, $outcome);
        self::assertFalse($this->delegations->isUserAdminOnPeer(self::PEER, self::USER));
        self::assertSame([], $this->audit->consentLines);
    }

    /**
     * Rejecting is the no-op arm, and the audit pair proves it: before and
     * after are the SAME reading, taken from the table rather than hardcoded —
     * so if a future path ever made reject mutate, the pair disagrees and this
     * leg reddens instead of a reviewer noticing.
     */
    public function testRejectWritesNoPrivilegeAndAuditsAnUnchangedPair(): void
    {
        $this->ask('r-1');

        $outcome = $this->consent->reject('r-1', self::ADMIN);

        self::assertSame(FederationAdminDelegationConsent::OUTCOME_APPLIED, $outcome);
        self::assertFalse($this->delegations->isUserAdminOnPeer(self::PEER, self::USER));
        self::assertSame([], $this->delegations->grantCalls);
        self::assertSame(0, $this->requests->pendingCount(), 'the ask is still consumed by a refusal');
        self::assertSame(
            [[
                'peer_id' => self::PEER,
                'user_id' => self::USER,
                'requested_action' => 'grant',
                'action' => 'rejected',
                'admin_before' => false,
                'admin_after' => false,
                'decided_by' => self::ADMIN,
            ]],
            $this->audit->consentLines,
        );
    }

    /**
     * Confirming an ask for a privilege this hub ALREADY holds is honest about
     * it: applied, and the trail reads before=true/after=true. That is the case
     * no amount of call-count pinning can express — the upsert makes it a
     * no-op write, and only the before/after pair says so.
     */
    public function testConfirmOfAnAlreadyHeldPrivilegeAuditsNoChange(): void
    {
        $this->delegations->grant('d-existing', self::PEER, self::USER);
        $this->ask('r-1');

        $outcome = $this->consent->confirm('r-1', self::ADMIN);

        self::assertSame(FederationAdminDelegationConsent::OUTCOME_APPLIED, $outcome);
        $line = $this->audit->consentLines[0] ?? null;
        self::assertIsArray($line);
        self::assertTrue($line['admin_before'], 'the read came from the table, not from the caller');
        self::assertTrue($line['admin_after']);
    }

    /**
     * The gate's asymmetry, stated at the door too: a row whose action is
     * 'revoke' (which no push can create today, but the column allows) removes
     * the privilege rather than granting it — removing an authority is never
     * the dangerous direction.
     */
    public function testConfirmOfARevokeAskRemovesThePrivilege(): void
    {
        $this->delegations->grant('d-1', self::PEER, self::USER);
        $this->ask('r-9', 'revoke');

        $outcome = $this->consent->confirm('r-9', self::ADMIN);

        self::assertSame(FederationAdminDelegationConsent::OUTCOME_APPLIED, $outcome);
        self::assertFalse($this->delegations->isUserAdminOnPeer(self::PEER, self::USER));
        self::assertSame(['d-1'], $this->delegations->revokeCalls);
        self::assertSame(
            [[
                'peer_id' => self::PEER,
                'user_id' => self::USER,
                'requested_action' => 'revoke',
                'action' => 'confirmed',
                'admin_before' => true,
                'admin_after' => false,
                'decided_by' => self::ADMIN,
            ]],
            $this->audit->consentLines,
        );
    }

    /**
     * A delegation row belonging to ANOTHER peer's id-space must survive this
     * answer: the ask is about (this peer, this user), and scope creep here
     * would let one peer's request revoke a different peer's delegation.
     */
    public function testConfirmOfARevokeAskTouchesOnlyThisPeersRow(): void
    {
        $this->delegations->grant('d-other', 'peer-someone-else', self::USER);
        $this->ask('r-9', 'revoke');

        $this->consent->confirm('r-9', self::ADMIN);

        self::assertSame([], $this->delegations->revokeCalls);
        self::assertTrue(
            $this->delegations->isUserAdminOnPeer('peer-someone-else', self::USER),
            'the other peer\'s delegation is untouched',
        );
    }

    /**
     * The `decided_by` field is the local admin's id, verbatim, on BOTH arms —
     * it is the only durable record of who answered, since the request row
     * itself is gone.
     */
    public function testBothArmsCarryTheDecidingAdmin(): void
    {
        $this->ask('r-1');
        $this->ask('r-2', 'grant', 'u-2');

        $this->consent->confirm('r-1', 'admin-a');
        $this->consent->reject('r-2', 'admin-b');

        self::assertSame(
            ['admin-a', 'admin-b'],
            array_column($this->audit->consentLines, 'decided_by'),
        );
        self::assertSame(
            ['confirmed', 'rejected'],
            array_column($this->audit->consentLines, 'action'),
        );
    }

    /**
     * The OTHER loser path, driven deliberately rather than left to a thread
     * interleaving: the row existed when it was read and was gone by the time
     * it was claimed — which is exactly what two admins clicking confirm at the
     * same instant looks like from inside one of them. The door must mutate
     * NOTHING, including the audit trail.
     *
     * This leg is not redundant with {@see
     * testSecondConfirmIsRefusedWithZeroMutationAndNoConsentAudit}: that one
     * arrives through the "no such request" guard, and a production change that
     * hoisted the audit above the claim would leave it green. Only a store that
     * answers the read and refuses the claim reaches the claim arm at all, so
     * without this leg the single-winner law is pinned by a path that cannot
     * actually exercise it.
     */
    public function testClaimLossUnderARaceMutatesNothingIncludingTheTrail(): void
    {
        $this->ask('r-1');
        $rowsBefore = $this->delegations->rows;
        $loser = new LostRaceRequestStore($this->requests);

        $consent = new FederationAdminDelegationConsent(
            $loser,
            $this->delegations,
            $this->audit,
        );

        self::assertNotNull($loser->getRequestById('r-1'), 'the ask is visible when it is read');

        $outcome = $consent->confirm('r-1', self::ADMIN);

        self::assertSame(FederationAdminDelegationConsent::OUTCOME_ALREADY_DECIDED, $outcome);
        self::assertSame($rowsBefore, $this->delegations->rows, 'zero privilege mutation');
        self::assertSame([], $this->audit->consentLines, 'and no audit of a decision that never took effect');
        self::assertSame(
            ['admin_delegation_request_already_decided'],
            $this->audit->failedAuthReasons(),
        );
    }

    /**
     * The read is a PRECONDITION, not an optimisation: an ask that cannot be
     * read must not be acted on even if the claim hands out a win. No real
     * schema can produce this disagreement (a DELETE cannot match a row its
     * SELECT did not find), which is exactly why the guard needs a store that
     * lies — otherwise the arm is unreachable code, and unreachable code that
     * looks like a safety check gets deleted by the next person who notices
     * nothing tests it.
     */
    public function testAWinOnAnUnreadableAskIsStillRefused(): void
    {
        $consent = new FederationAdminDelegationConsent(
            new PhantomClaimRequestStore(),
            $this->delegations,
            $this->audit,
        );

        $outcome = $consent->confirm('r-ghost', self::ADMIN);

        self::assertSame(FederationAdminDelegationConsent::OUTCOME_ALREADY_DECIDED, $outcome);
        self::assertSame([], $this->delegations->grantCalls, 'no privilege for an ask with no content');
        self::assertSame([], $this->audit->consentLines);
        self::assertSame(
            ['admin_delegation_request_already_decided'],
            $this->audit->failedAuthReasons(),
        );
    }

    /**
     * An ask whose row carries an empty scope must not leak its effect into a
     * DIFFERENT scope: the claim still consumes it, the row it writes is
     * stamped with the scope the ask itself carried (never with some other
     * peer's id), and the delegation another peer genuinely holds survives
     * untouched. In the real schema the scope columns are NOT NULL with FKs, so
     * this state is unreachable from the wire — the leg pins that the door's
     * scope discipline comes from the row, not from a lucky lookup.
     */
    public function testMalformedAskCannotTouchAnotherScopesDelegation(): void
    {
        $this->delegations->grant('d-real', self::PEER, self::USER);
        $this->requests->rows['r-bad'] = [
            'id' => 'r-bad',
            'peer_id' => '',
            'user_id' => '',
            'action' => 'grant',
            'requested_at' => time(),
        ];

        $outcome = $this->consent->confirm('r-bad', self::ADMIN);

        self::assertSame(FederationAdminDelegationConsent::OUTCOME_APPLIED, $outcome);
        self::assertSame(0, $this->requests->pendingCount());
        self::assertSame([], $this->delegations->revokeCalls, 'nothing was revoked on anyone\'s behalf');
        self::assertTrue(
            $this->delegations->isUserAdminOnPeer(self::PEER, self::USER),
            'the delegation the real peer holds is exactly as it was',
        );
        self::assertSame(
            [['', '']],
            array_map(
                static fn (array $c): array => [$c[1], $c[2]],
                array_slice($this->delegations->grantCalls, 1),
            ),
            'the new row rides the ask\'s own (empty) scope, not the fixture\'s',
        );
    }
}
