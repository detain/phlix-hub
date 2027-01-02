<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Integration\Federation;

use PDO;
use Phlix\Hub\Auth\UserRepository;
use Phlix\Hub\Common\Logger\AuditLogger;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Common\Support\Ids;
use Phlix\Hub\Federation\FederationAdminDelegationConsent;
use Phlix\Hub\Federation\FederationAdminDelegationRepository;
use Phlix\Hub\Federation\FederationAdminDelegationRequestRepository;
use Phlix\Hub\Hub\AuditLogRepository;
use Phlix\Hub\Tests\Support\RealDatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Throwable;

/**
 * Migration 080 and the S-tunnel-011 consent gate against the REAL MySQL venue.
 *
 * The unit suites can pin the SQL text and the row bookkeeping of an in-memory
 * double; they cannot pin what the ENGINE does. These legs are the half of the
 * seat that only a database can answer:
 *
 *  - both identity FKs exist, point at `users(id)` / `federation_peers(id)` and
 *    carry DELETE_RULE = CASCADE, so a pending ask cannot outlive either anchor
 *    (063's law, applied forward to a table that carries it at creation);
 *  - the ask really is unique per (peer_id, user_id): a second row for the pair
 *    is rejected by the constraint, which is what makes the repository's
 *    ON DUPLICATE KEY UPDATE refresh rather than stack;
 *  - the refresh touches the payload only — the row keeps its id, so an admin
 *    looking at one ask is still looking at the same ask after a re-push;
 *  - `claim()` is a single winner on a live connection: the second DELETE
 *    affects zero rows, which is the signal the door mutates nothing on;
 *  - the whole lifecycle end to end: an inbound ask, a local confirm that writes
 *    the privilege and consumes the ask, an audit row carrying the before/after
 *    pair, and a withdrawal that leaves no privilege behind.
 *
 * The static shape of the file is pinned by
 * {@see \Phlix\Hub\Tests\Unit\Migrations\AdminDelegationConsentMigrationTest}.
 *
 * Skipped when `HUB_TEST_DB_*` env vars are not set.
 */
#[Group('integration')]
final class AdminDelegationConsentRealDbTest extends RealDatabaseTestCase
{
    private FederationAdminDelegationRequestRepository $requests;

    private FederationAdminDelegationRepository $delegations;

    private FederationAdminDelegationConsent $consent;

    private string $peerId = '';

    private string $userId = '';

    private string $adminId = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $logger = new StructuredLogger('test', [
            'handlers' => ['stream' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']],
            'processors' => [],
        ]);

        $this->requests = new FederationAdminDelegationRequestRepository($this->db);
        $this->delegations = new FederationAdminDelegationRepository($this->db);
        $this->consent = new FederationAdminDelegationConsent(
            $this->requests,
            $this->delegations,
            new AuditLogger($logger, new AuditLogRepository($this->db)),
        );

        $this->peerId = $this->insertPeer();
        $this->userId = $this->insertUser();
        $this->adminId = $this->insertUser();
    }

    // ------------------------------------------------- the constraints exist

    public function testBothIdentityForeignKeysExistAndCascadeOnDelete(): void
    {
        $rows = $this->fetchRows(
            "SELECT CONSTRAINT_NAME, TABLE_NAME, REFERENCED_TABLE_NAME, DELETE_RULE, UPDATE_RULE"
                . " FROM information_schema.REFERENTIAL_CONSTRAINTS"
                . " WHERE CONSTRAINT_SCHEMA = DATABASE()"
                . " AND CONSTRAINT_NAME IN ("
                . " 'fk_federation_admin_delegation_requests_peer',"
                . " 'fk_federation_admin_delegation_requests_user')",
        );
        self::assertCount(2, $rows, 'migration 080 must attach both identity FKs');

        $expected = [
            'fk_federation_admin_delegation_requests_peer' => 'federation_peers',
            'fk_federation_admin_delegation_requests_user' => 'users',
        ];
        foreach ($expected as $name => $parent) {
            $row = null;
            foreach ($rows as $candidate) {
                if (self::stringField($candidate, 'CONSTRAINT_NAME') === $name) {
                    $row = $candidate;
                }
            }
            self::assertIsArray($row, "{$name} is missing");
            self::assertSame('federation_admin_delegation_requests', self::stringField($row, 'TABLE_NAME'));
            self::assertSame($parent, self::stringField($row, 'REFERENCED_TABLE_NAME'));
            self::assertSame(
                'CASCADE',
                self::stringField($row, 'DELETE_RULE'),
                "{$name} must cascade — the database is the floor, not the app's good intentions",
            );
            self::assertSame('NO ACTION', self::stringField($row, 'UPDATE_RULE'));
        }
    }

    public function testTheAskIsUniquePerPeerAndUserPair(): void
    {
        $rows = $this->fetchRows(
            "SELECT COLUMN_NAME, SEQ_IN_INDEX FROM information_schema.STATISTICS"
                . " WHERE TABLE_SCHEMA = DATABASE()"
                . " AND TABLE_NAME = 'federation_admin_delegation_requests'"
                . " AND INDEX_NAME = 'uq_federation_admin_delegation_requests_peer_user'"
                . " ORDER BY SEQ_IN_INDEX",
        );
        self::assertSame(
            ['peer_id', 'user_id'],
            array_map(static fn (array $r): string => self::stringField($r, 'COLUMN_NAME'), $rows),
            'the unique key must lead with peer_id — the FK needs it and the ask is scoped by the pair',
        );
    }

    /**
     * The constraint, not the intention: a second row for the same pair must be
     * refused by the ENGINE. The repository's upsert relies on this existing —
     * without it, two pushes for one pair would be two asks and an admin could
     * confirm a stale one after a fresher one arrived.
     */
    public function testASecondAskForTheSamePairIsRejectedByTheConstraint(): void
    {
        $this->insertRawRequest(Ids::uuidV4(), $this->peerId, $this->userId, 'grant');

        try {
            $this->insertRawRequest(Ids::uuidV4(), $this->peerId, $this->userId, 'revoke');
        } catch (Throwable $throwable) {
            self::assertStringContainsString('1062', $throwable->getMessage());
            self::assertStringContainsString(
                'uq_federation_admin_delegation_requests_peer_user',
                $throwable->getMessage(),
            );

            return;
        }

        self::fail('a duplicate (peer_id, user_id) ask must violate the unique key');
    }

    /**
     * The column is an ENUM over the wire grammar, so a peer cannot even be
     * remembered as having asked for something the envelope has no word for.
     */
    public function testAHostileActionValueCannotBeStored(): void
    {
        try {
            $this->insertRawRequest(Ids::uuidV4(), $this->peerId, $this->userId, 'demote');
        } catch (Throwable $throwable) {
            self::assertStringContainsString('demote', $throwable->getMessage());

            return;
        }

        // If the engine accepted it, the column is no longer bounded — check
        // what actually landed rather than letting the leg pass on a swallow.
        self::assertSame(
            '0',
            $this->scalar("SELECT COUNT(*) FROM federation_admin_delegation_requests WHERE action = 'demote'"),
            "an action outside the envelope's grammar must not be storable",
        );
    }

    // ------------------------------------------------------- the row bookkeeping

    /**
     * A re-push refreshes the master's latest WORD and nothing else: one row,
     * the ORIGINAL id (so an admin looking at an ask is still looking at it),
     * the same scope. This is the ON DUPLICATE clause measured against the
     * engine that has to execute it.
     */
    public function testARePushRefreshesTheActionOnTheOneRow(): void
    {
        $this->requests->recordRequest('req-first', $this->peerId, $this->userId, 'grant');
        $this->requests->recordRequest('req-second', $this->peerId, $this->userId, 'grant');

        self::assertSame(
            '1',
            $this->scalar(
                "SELECT COUNT(*) FROM federation_admin_delegation_requests"
                    . " WHERE peer_id = '" . $this->peerId . "'",
            ),
            'two pushes, one ask',
        );
        self::assertSame(
            'req-first',
            $this->scalar(
                "SELECT id FROM federation_admin_delegation_requests WHERE peer_id = '" . $this->peerId . "'",
            ),
            'the duplicate-key clause must not rewrite the id',
        );
    }

    /**
     * The single-winner boundary, on a live connection: the first claim takes the
     * row, the second finds nothing to take. Everything the door does with a
     * false — mutating nothing, auditing nothing — rests on this count.
     */
    public function testClaimIsASingleWinnerOnALiveDatabase(): void
    {
        $this->requests->recordRequest('req-1', $this->peerId, $this->userId, 'grant');

        self::assertTrue($this->requests->claim('req-1'), 'the first responder wins the ask');
        self::assertFalse($this->requests->claim('req-1'), 'the second has nothing to decide');
        self::assertSame(
            '0',
            $this->scalar("SELECT COUNT(*) FROM federation_admin_delegation_requests WHERE id = 'req-1'"),
        );
    }

    // ------------------------------------------------------------- the lifecycle

    /**
     * The seat's acceptance, end to end on real tables: a confirm consumes the
     * ask, writes the privilege, and leaves an audit row whose context carries
     * the before/after pair. The trail is the durable record precisely because
     * the request row is gone — so it has to survive in the database, not just
     * in a logger call.
     */
    public function testConfirmWritesThePrivilegeConsumesTheAskAndAuditsThePair(): void
    {
        $this->requests->recordRequest('req-1', $this->peerId, $this->userId, 'grant');
        self::assertFalse($this->delegations->isUserAdminOnPeer($this->peerId, $this->userId));

        self::assertSame(
            FederationAdminDelegationConsent::OUTCOME_APPLIED,
            $this->consent->confirm('req-1', $this->adminId),
        );

        self::assertTrue(
            $this->delegations->isUserAdminOnPeer($this->peerId, $this->userId),
            'the confirm is what turns the ask into a privilege',
        );
        self::assertSame('0', $this->scalar("SELECT COUNT(*) FROM federation_admin_delegation_requests"));

        $context = $this->consentAuditContext();
        self::assertBoolField($context, 'admin_before', false, 'the hub did not hold it before');
        self::assertBoolField($context, 'admin_after', true, 'and does after');
        self::assertSame('confirmed', $context['action'] ?? null);
        self::assertSame($this->adminId, $context['decided_by'] ?? null);
    }

    /**
     * A refused ask writes nothing at all — the privilege table stays empty and
     * the ask is still consumed, so a rejection is a decision rather than a
     * deferral.
     */
    public function testRejectWritesNoPrivilege(): void
    {
        $this->requests->recordRequest('req-1', $this->peerId, $this->userId, 'grant');

        self::assertSame(
            FederationAdminDelegationConsent::OUTCOME_APPLIED,
            $this->consent->reject('req-1', $this->adminId),
        );

        self::assertFalse($this->delegations->isUserAdminOnPeer($this->peerId, $this->userId));
        self::assertSame('0', $this->scalar('SELECT COUNT(*) FROM federation_admin_delegations'));
        self::assertSame('0', $this->scalar('SELECT COUNT(*) FROM federation_admin_delegation_requests'));

        $context = $this->consentAuditContext();
        self::assertBoolField($context, 'admin_before', false, 'nothing was held when the refusal was recorded');
        self::assertBoolField(
            $context,
            'admin_after',
            false,
            'a rejection changes nothing on either side',
        );
    }

    /**
     * The full arc the seat asks for: an inbound ask that is NOT confirmed
     * leaves this hub with no admin flag; confirming and then withdrawing ends
     * with no privilege either, and the ask table is empty at every step after
     * the push.
     */
    public function testNoPrivilegeExistsWithoutAConfirmAndNoneSurvivesAWithdrawal(): void
    {
        $this->requests->recordRequest('req-1', $this->peerId, $this->userId, 'grant');

        self::assertFalse(
            $this->delegations->isUserAdminOnPeer($this->peerId, $this->userId),
            'the push alone never grants',
        );
        self::assertSame(
            '0',
            $this->scalar('SELECT COUNT(*) FROM federation_admin_delegations'),
            'and there is no delegation row of any shape to read',
        );

        $this->consent->confirm('req-1', $this->adminId);
        self::assertTrue($this->delegations->isUserAdminOnPeer($this->peerId, $this->userId));

        $rows = $this->fetchRows(
            "SELECT id FROM federation_admin_delegations"
                . " WHERE peer_id = '" . $this->peerId . "' AND user_id = '" . $this->userId . "'",
        );
        self::assertCount(1, $rows);
        $delegationId = self::stringField($rows[0], 'id');

        $this->delegations->revoke($delegationId);

        self::assertFalse(
            $this->delegations->isUserAdminOnPeer($this->peerId, $this->userId),
            'a soft-revoked row answers no authorization question',
        );
        self::assertSame(
            '1',
            $this->scalar(
                "SELECT COUNT(*) FROM federation_admin_delegations WHERE revoked_at IS NOT NULL",
            ),
            'the row is kept as history, and the read filters it out',
        );
    }

    /**
     * A user deleted out from under a pending ask takes the ask with them:
     * confirming afterwards must be impossible rather than merely unlikely, and
     * another user's ask must survive the cascade untouched.
     */
    public function testDeletingTheUserCascadesTheirPendingAskAndSparesAnotherUsers(): void
    {
        $otherUser = $this->insertUser();
        $this->requests->recordRequest('req-dead', $this->peerId, $this->userId, 'grant');
        $this->requests->recordRequest('req-live', $this->peerId, $otherUser, 'grant');

        (new UserRepository($this->db))->delete($this->userId);

        self::assertSame(
            '0',
            $this->scalar("SELECT COUNT(*) FROM federation_admin_delegation_requests WHERE id = 'req-dead'"),
            'the ask followed its anchor out of the database',
        );
        self::assertSame(
            '1',
            $this->scalar("SELECT COUNT(*) FROM federation_admin_delegation_requests WHERE id = 'req-live'"),
        );
    }

    /**
     * The peer axis, same law: an operator removing the peer row must not leave
     * an ask from a channel that no longer exists standing in the pending list.
     */
    public function testDeletingThePeerRowCascadesItsPendingAsks(): void
    {
        $otherPeer = $this->insertPeer();
        $this->requests->recordRequest('req-dead', $this->peerId, $this->userId, 'grant');
        $this->requests->recordRequest('req-live', $otherPeer, $this->userId, 'grant');

        $this->db->query('DELETE FROM federation_peers WHERE id = :id', ['id' => $this->peerId]);

        self::assertSame(
            '0',
            $this->scalar("SELECT COUNT(*) FROM federation_admin_delegation_requests WHERE id = 'req-dead'"),
        );
        self::assertSame(
            '1',
            $this->scalar("SELECT COUNT(*) FROM federation_admin_delegation_requests WHERE id = 'req-live'"),
        );
    }

    /**
     * An ask naming a user this hub does not have cannot be stored at all — the
     * FK is the floor under the R17-07 probe, so a future caller that forgets to
     * validate still cannot strand a dangling privilege request.
     */
    public function testAnAskForAnUnknownUserIsRejectedByTheForeignKey(): void
    {
        try {
            $this->insertRawRequest(Ids::uuidV4(), $this->peerId, $this->uuid(), 'grant');
        } catch (Throwable $throwable) {
            self::assertStringContainsString('1452', $throwable->getMessage());
            self::assertStringContainsString('fk_federation_admin_delegation_requests_user', $throwable->getMessage());

            return;
        }

        self::fail('a pending ask without its user must violate the user FK');
    }

    // ------------------------------------------------------------------ helpers

    /**
     * @param array<string, mixed> $context
     */
    private static function assertBoolField(array $context, string $field, bool $expected, string $why): void
    {
        $value = $context[$field] ?? null;
        if (!is_bool($value)) {
            throw new RuntimeException(
                "{$field} must round-trip through JSON as a bool, got " . get_debug_type($value),
            );
        }

        self::assertSame($expected, $value, $why);
    }

    /**
     * The consent decision's audit row, as the database stored it: event
     * `admin_delegation`, with the before/after pair inside `context_json`.
     *
     * @return array<string, mixed>
     */
    private function consentAuditContext(): array
    {
        $rows = $this->fetchRows(
            "SELECT action, context_json FROM audit_logs"
                . " WHERE event = 'admin_delegation' AND action IN ('confirmed', 'rejected')",
        );
        self::assertCount(1, $rows, 'exactly one consent line, no more');

        $row = $rows[0];
        $raw = self::stringField($row, 'context_json');
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('the consent audit row carries unparseable context: ' . $raw);
        }

        $context = [];
        foreach ($decoded as $key => $value) {
            $context[(string) $key] = $value;
        }
        $context['action'] = self::stringField($row, 'action');

        return $context;
    }

    private function insertRawRequest(string $id, string $peerId, string $userId, string $action): void
    {
        $this->db->query(
            'INSERT INTO federation_admin_delegation_requests (id, peer_id, user_id, action)'
                . " VALUES ('" . $id . "', '" . $peerId . "', '" . $userId . "', '" . $action . "')",
        );
    }

    private function insertUser(): string
    {
        $id = $this->uuid();
        $this->db->query(
            'INSERT INTO users (id, username, email, password_hash)'
                . " VALUES ('" . $id . "', 't011-" . substr($id, 0, 8) . "',"
                . " 't011-" . substr($id, 0, 8) . "@example.com', 'not-a-real-hash')",
        );

        return $id;
    }

    private function insertPeer(): string
    {
        $id = $this->uuid();
        // 050 put a UNIQUE key on a SHA-2 of public_key, so two fixture peers
        // cannot share a key material string — each gets its own.
        $this->db->query(
            'INSERT INTO federation_peers (id, name, url, public_key, status)'
                . " VALUES ('" . $id . "', 't011-" . substr($id, 0, 8) . "',"
                . " 'https://t011-" . substr($id, 0, 8) . ".example.test',"
                . " 't011-pubkey-" . $id . "', 'connected')",
        );

        return $id;
    }

    private function uuid(): string
    {
        return Ids::uuidV4();
    }

    /** One scalar cell from a query, as a string. */
    private function scalar(string $sql): string
    {
        $rows = $this->fetchRows($sql);
        self::assertNotEmpty($rows, 'the probe returned no row at all: ' . $sql);
        $first = $rows[0];
        $value = $first[array_key_first($first)];

        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        throw new RuntimeException('expected a scalar COUNT cell, got ' . get_debug_type($value) . ': ' . $sql);
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function fetchRows(string $sql): array
    {
        $statement = $this->pdo()->query($sql);
        self::assertNotFalse($statement, 'the probe must execute: ' . $sql);

        return self::parseRows($statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Parse a raw PDO fetch result into trusted associative rows (the estate
     * precedent: RelayIdentityFkRealDbTest).
     *
     * @return list<array<array-key, mixed>>
     */
    private static function parseRows(mixed $rows): array
    {
        if (!is_array($rows)) {
            throw new RuntimeException('expected a result set, got ' . get_debug_type($rows));
        }

        $parsed = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new RuntimeException('expected an associative row, got ' . get_debug_type($row));
            }
            $parsed[] = $row;
        }

        return $parsed;
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private static function stringField(array $row, string $field): string
    {
        $value = $row[$field] ?? null;
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        throw new RuntimeException(sprintf(
            'Expected a scalar string column %s, got %s.',
            $field,
            get_debug_type($value),
        ));
    }

    private function pdo(): PDO
    {
        return new PDO(
            sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                (string) getenv('HUB_TEST_DB_HOST'),
                (int) (getenv('HUB_TEST_DB_PORT') ?: '3306'),
                (string) getenv('HUB_TEST_DB_NAME'),
            ),
            (string) getenv('HUB_TEST_DB_USER'),
            getenv('HUB_TEST_DB_PASSWORD') !== false ? (string) getenv('HUB_TEST_DB_PASSWORD') : null,
        );
    }
}
