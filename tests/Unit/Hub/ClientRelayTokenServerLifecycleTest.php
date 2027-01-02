<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Hub;

use Phlix\Hub\Hub\ClientRelayTokenService;
use Phlix\Hub\Tests\Support\Hub\InMemoryRelayGraphConnection;
use PHPUnit\Framework\TestCase;

use function hash;
use function str_contains;

/**
 * The credential↔server relationship, end to end, over a two-table double
 * (phlix-hub-tunnel-008 / S-tunnel-008).
 *
 * Acceptance line this suite exists for: "dial with missing/unclaimed server
 * row refused even with a live token row". The word that makes it a real test
 * is LIVE: a stub whose `validate()` answer is canned can refuse a dead-server
 * dial by quietly revoking the row, which is a different law and a weaker one.
 * {@see InMemoryRelayGraphConnection} therefore keeps BOTH tables, and every
 * refusal below is asserted against a token row that is still active in the
 * double at the moment it is refused — the refusal can only come from the read
 * itself needing a partner `servers` row.
 *
 * Mutation proof: delete the `JOIN servers s ON …` clause from
 * {@see ClientRelayTokenService::validate()} or from
 * {@see ClientRelayTokenService::validateActiveHashes()} and the dead-server
 * tests here redden; that is the whole point of the double's shape.
 *
 * @package Phlix\Hub\Tests\Unit\Hub
 */
final class ClientRelayTokenServerLifecycleTest extends TestCase
{
    // CHAR(36)-shaped ids: the double never sizes them, but a fixture that
    // would not fit the real column is a fixture waiting to break.
    private const USER_ID = '11111111-2222-4333-8444-000000tunnel0001';
    private const OTHER_USER_ID = '11111111-2222-4333-8444-000000tunnel0002';
    private const SERVER_ID = '22222222-2222-4333-8444-000000tunnel0001';
    private const OTHER_SERVER_ID = '22222222-2222-4333-8444-000000tunnel0002';

    private InMemoryRelayGraphConnection $db;

    private ClientRelayTokenService $service;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->db = new InMemoryRelayGraphConnection();
        $this->db->seedServer(self::SERVER_ID, self::USER_ID);
        $this->service = new ClientRelayTokenService($this->db);
    }

    public function testATokenBackedByItsServerRowValidatesOnBothReads(): void
    {
        $token = $this->service->mint(self::USER_ID, self::SERVER_ID)['token'];
        $hash = hash('sha256', $token);

        self::assertSame(
            ['user_id' => self::USER_ID, 'server_id' => self::SERVER_ID],
            $this->service->validate($token),
            'a live token on a live server owned by its user must validate',
        );
        self::assertSame(
            [$hash => ['user_id' => self::USER_ID, 'server_id' => self::SERVER_ID]],
            $this->service->validateActiveHashes([$hash]),
            'the batched sweep read must agree with the single read — one law, two shapes',
        );
    }

    public function testDialIsRefusedWhenTheServerRowIsGoneEvenThoughTheTokenRowIsLive(): void
    {
        $token = $this->service->mint(self::USER_ID, self::SERVER_ID)['token'];
        $hash = hash('sha256', $token);

        // The bare-DBA shape: the servers row dies with no app leg running —
        // no revoke, no cascade, nothing but the row vanishing.
        $this->db->deleteServerRow(self::SERVER_ID);

        self::assertSame(
            1,
            $this->db->countActiveTokensInScope(self::USER_ID, self::SERVER_ID),
            'the token row must STILL be active when the refusal is asserted — a test that '
                . 'measures a revocation is measuring DeregisterHandler, not this read',
        );

        self::assertNull($this->service->validate($token), 'a token whose server row is gone is dead');
        self::assertSame(
            [],
            $this->service->validateActiveHashes([$hash]),
            'absence is the signal on the sweep read too — the revalidation loop must sever the mount',
        );
    }

    public function testTheRefusalIsJoinShapedNotASecondLookup(): void
    {
        $token = $this->service->mint(self::USER_ID, self::SERVER_ID)['token'];
        $this->db->deleteServerRow(self::SERVER_ID);

        $this->service->validate($token);
        $this->service->validateActiveHashes([hash('sha256', $token)]);

        // Both reads must carry the binding in the SAME statement that finds
        // the token: a separate ownership query after the fact would pass the
        // tests above while reintroducing the per-surface recheck this step
        // retires (every consumer would have to remember it again).
        $joined = 0;
        foreach ($this->db->statements as $statement) {
            if (str_contains($statement, 'JOIN servers s ON s.id = t.server_id AND s.user_id = t.user_id')) {
                $joined++;
            }
        }
        self::assertSame(
            2,
            $joined,
            'validate() and validateActiveHashes() must each answer from one server-joined read',
        );
    }

    public function testDialIsRefusedWhenTheServerRowLeftItsOwner(): void
    {
        $token = $this->service->mint(self::USER_ID, self::SERVER_ID)['token'];

        // The unclaimed / re-claimed shape: the row still exists, but it no
        // longer names this token's user — the join's second arm is what
        // refuses it, and a lookup keyed on server_id alone would not notice.
        $this->db->deleteServerRow(self::SERVER_ID);
        $this->db->seedServer(self::SERVER_ID, self::OTHER_USER_ID);

        self::assertSame(1, $this->db->countActiveTokensInScope(self::USER_ID, self::SERVER_ID));
        self::assertNull($this->service->validate($token));
        self::assertSame([], $this->service->validateActiveHashes([hash('sha256', $token)]));
    }

    public function testRevokeForUserServerKillsTheScopeAndLeavesOtherScopesAlone(): void
    {
        $this->db->seedServer(self::OTHER_SERVER_ID, self::USER_ID);

        $doomedA = $this->service->mint(self::USER_ID, self::SERVER_ID)['token'];
        $doomedB = $this->service->mint(self::USER_ID, self::SERVER_ID)['token'];
        $survivor = $this->service->mint(self::USER_ID, self::OTHER_SERVER_ID)['token'];

        self::assertSame(2, $this->db->countActiveTokensInScope(self::USER_ID, self::SERVER_ID));

        $this->service->revokeForUserServer(self::USER_ID, self::SERVER_ID);

        // The seat's "test proves token death after deregister" measured at the
        // credential layer: the scope is empty of live rows, both plaintexts
        // are dead, and the neighbour scope never felt it.
        self::assertSame(0, $this->db->countActiveTokensInScope(self::USER_ID, self::SERVER_ID));
        self::assertNull($this->service->validate($doomedA));
        self::assertNull($this->service->validate($doomedB));
        self::assertSame(
            [],
            $this->service->validateActiveHashes([
                hash('sha256', $doomedA),
                hash('sha256', $doomedB),
            ]),
        );
        self::assertNotNull($this->service->validate($survivor), 'revocation is keyed by scope, not by user');
    }
}
