<?php

/**
 * Phlix hub component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Unit\Federation;

use Phlix\Hub\Federation\FederationAdminDelegationRequestRepository;
use Phlix\Shared\Database\UpsertSyntax;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Workerman\MySQL\Connection;

/**
 * SQL-shape tests for {@see FederationAdminDelegationRequestRepository}
 * (S-tunnel-011).
 *
 * The consent gate's guarantees live in the statements: the ask is keyed by
 * (peer_id, user_id) so a re-push cannot stack a second one, a decision
 * CONSUMES the row by id alone so exactly one responder wins, and the upsert
 * touches only the payload column so a refresh can never rewrite a scope or
 * resurrect a decided ask. Those are properties of the SQL TEXT and its named
 * parameters, which is what this file pins; the resulting ROWS are pinned
 * against a live database by
 * {@see \Phlix\Hub\Tests\Integration\Federation\AdminDelegationConsentRealDbTest}.
 *
 * The fake answers with the value the vendor `Connection::query()` actually
 * returns for that statement kind — an int row count for DELETE, a row list for
 * SELECT — including the shapes that are NOT ints. The repository reads the
 * claim verdict through the estate's `is_numeric()` idiom precisely because the
 * untyped driver return cannot be promised, so that idiom is exercised against
 * every shape it exists for.
 *
 * @package Phlix\Hub\Tests\Unit\Federation
 */
final class FederationAdminDelegationRequestRepositoryTest extends TestCase
{
    /**
     * Recorded statements: SQL text plus the named param list it was handed.
     *
     * @var list<array{sql: string, params: array<int|string, mixed>|null}>
     */
    private array $seen = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->seen = [];
    }

    /**
     * Socket-free fake connection that records every statement and answers from
     * a caller-supplied script.
     *
     * @param (callable(): mixed)|null $answer null answers "no rows", the shape
     *        a SELECT of a missing row gets.
     */
    private function db(?callable $answer = null): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /**
             * @param string                        $sql
             * @param array<int|string, mixed>|null $params
             *
             * @return mixed
             */
            function ($sql, $params = null, $fetchmode = \PDO::FETCH_ASSOC) use ($answer) {
                $this->seen[] = ['sql' => (string) $sql, 'params' => $params];

                return $answer === null ? [] : $answer();
            },
        );

        return $db;
    }

    private function repo(?callable $answer = null): FederationAdminDelegationRequestRepository
    {
        return new FederationAdminDelegationRequestRepository($this->db($answer));
    }

    /** The SQL of the n-th recorded statement. */
    private function sql(int $n = 0): string
    {
        $row = $this->seen[$n] ?? null;
        if ($row === null) {
            self::fail('expected a recorded statement at offset ' . $n . ', saw ' . count($this->seen));
        }

        return $row['sql'];
    }

    /** Whitespace-flattened SQL — the authored statements span lines. */
    private function flatSql(int $n = 0): string
    {
        return (string) preg_replace('/\s+/', ' ', trim($this->sql($n)));
    }

    /**
     * The named param list of the n-th recorded statement.
     *
     * @return array<int|string, mixed>
     */
    private function params(int $n = 0): array
    {
        $row = $this->seen[$n] ?? null;
        if ($row === null) {
            self::fail('expected a recorded statement at offset ' . $n . ', saw ' . count($this->seen));
        }
        $params = $row['params'];
        if (!is_array($params)) {
            self::fail('the statement was sent with no named param list: ' . $row['sql']);
        }

        return $params;
    }

    public function testRecordRequestInsertsTheAskUnderNamedParams(): void
    {
        $this->repo()->recordRequest('req-1', 'peer-1', 'user-1', 'grant');

        self::assertCount(1, $this->seen, 'one push is one statement');
        self::assertStringContainsString('INSERT INTO federation_admin_delegation_requests', $this->sql());
        self::assertSame(
            ['id' => 'req-1', 'peer_id' => 'peer-1', 'user_id' => 'user-1', 'action' => 'grant'],
            $this->params(),
            'the dialect is named-param only — a positional list cannot bind at all',
        );
        self::assertStringNotContainsString(
            '?',
            $this->sql(),
            'a positional placeholder here would fail at bind time, silently',
        );
    }

    /**
     * The convergence clause: a re-push refreshes the master's latest WORD
     * (`action`) and nothing else. Rewriting `id` would orphan the row a local
     * admin is looking at; rewriting `peer_id`/`user_id` would move the ask
     * between scopes; refreshing `requested_at` would let a busy peer keep an
     * old ask at the front of the queue forever.
     */
    public function testTheUpsertUpdatesTheActionColumnAlone(): void
    {
        $this->repo()->recordRequest('req-1', 'peer-1', 'user-1', 'grant');

        $update = $this->duplicateKeyClause($this->sql());
        self::assertStringContainsString('action = new_row.action', $update);
        foreach (['id =', 'peer_id =', 'user_id =', 'requested_at ='] as $forbidden) {
            self::assertStringNotContainsString(
                $forbidden,
                $update,
                "the duplicate-key clause must not rewrite {$forbidden}",
            );
        }
    }

    /**
     * The full row shape the ask is written with — the column list is the
     * UNIQUE KEY's other half, so pin it where the SQL is visible.
     */
    public function testRecordRequestCarriesTheWholeRowShape(): void
    {
        $this->repo()->recordRequest('req-1', 'peer-1', 'user-1', 'grant');

        self::assertStringContainsString(
            '(id, peer_id, user_id, action) VALUES (:id, :peer_id, :user_id, :action)',
            $this->flatSql(),
        );
    }

    /**
     * Under the MariaDB flavor the row-alias grammar is rewritten away, and the
     * single-column update law must survive the rewrite rather than quietly
     * becoming a whole-row replace.
     */
    public function testTheActionOnlyUpdateSurvivesTheMariaDbFlavor(): void
    {
        UpsertSyntax::detect('10.6.18-MariaDB-0ubuntu0.22.04.1');
        try {
            $this->repo()->recordRequest('req-1', 'peer-1', 'user-1', 'grant');

            self::assertStringNotContainsString('new_row', $this->sql());
            self::assertStringContainsString(
                'action = VALUES(action)',
                $this->duplicateKeyClause($this->sql()),
            );
            self::assertStringContainsString(':peer_id', $this->sql(), 'named slots must survive the rewrite');
            self::assertStringNotContainsString('requested_at = VALUES(', $this->sql());
        } finally {
            // Restore by DETECTING the tested engine rather than through a
            // reset helper: the installed vendor copy of UpsertSyntax calls it
            // reset() and the workspace copy calls it resetForTesting(), and
            // detect('8.0.46') is the default state on both.
            UpsertSyntax::detect('8.0.46');
        }
    }

    /**
     * Everything after ON DUPLICATE KEY UPDATE. The "refreshes the payload
     * only" law is about that clause, so the legs assert on it rather than on
     * the whole statement — the column list names the same fields and would
     * trip the forbidden-substring pins.
     */
    private function duplicateKeyClause(string $sql): string
    {
        if (preg_match('/ON DUPLICATE KEY UPDATE(.*)$/is', $sql, $m) !== 1) {
            self::fail('the upsert carries no ON DUPLICATE KEY UPDATE clause: ' . $sql);
        }

        return trim((string) $m[1]);
    }

    public function testGetRequestByIdReturnsTheFirstRowOrNull(): void
    {
        $row = ['id' => 'req-1', 'peer_id' => 'peer-1', 'user_id' => 'user-1', 'action' => 'grant'];

        self::assertSame($row, $this->repo(static fn (): array => [$row])->getRequestById('req-1'));
        self::assertStringContainsString('WHERE id = :id', $this->sql());
        self::assertSame(['id' => 'req-1'], $this->params());

        self::assertNull(
            $this->repo()->getRequestById('gone'),
            'a decided ask has no row to hand back',
        );
    }

    public function testListRequestsReadsEveryPendingAskOldestFirst(): void
    {
        self::assertSame(
            [['id' => 'req-1']],
            $this->repo(static fn (): array => [['id' => 'req-1']])->listRequests(),
        );
        self::assertStringContainsString('ORDER BY requested_at ASC', $this->sql());
        self::assertStringNotContainsString('WHERE', $this->sql(), 'the list is hub-wide, not per-peer');
    }

    /**
     * The claim is the single-winner boundary, so its verdict is load bearing
     * for every shape the untyped driver can hand back — and the shape that is
     * NOT a 1 must never read as a win.
     *
     * @param mixed  $affected the driver's return for the DELETE
     * @param bool   $expected the verdict the door must act on
     * @param string $why      shown in the failure line
     */
    #[DataProvider('claimVerdictProvider')]
    public function testClaimReadsTheAffectedRowCount(mixed $affected, bool $expected, string $why): void
    {
        self::assertSame($expected, $this->repo(static fn (): mixed => $affected)->claim('req-1'), $why);
        self::assertStringContainsString('DELETE FROM federation_admin_delegation_requests', $this->sql());
    }

    /**
     * @return array<string, array{mixed, bool, string}>
     */
    public static function claimVerdictProvider(): array
    {
        return [
            'one row taken' => [1, true, 'the winner of the race'],
            'no row left' => [0, false, 'someone else decided first, so this responder mutates nothing'],
            'numeric string' => ['1', true, 'the driver may hand back a numeric string'],
            'two rows' => [2, false, 'a multi-row delete is not a single winner'],
            'null' => [null, false, 'a non-numeric return is never a win — a bare (int) cast reads 0 and null alike'],
            'an object' => [new stdClass(), false, 'an uncountable return fails closed'],
        ];
    }

    /**
     * The claim consumes by ID ALONE: adding a scope predicate would let two
     * responders each "win" whatever matched their own view of the pair, which
     * is the race this design exists to close.
     */
    public function testClaimIsScopedToTheRequestIdAlone(): void
    {
        $this->repo()->claim('req-1');

        self::assertSame(
            'DELETE FROM federation_admin_delegation_requests WHERE id = :id',
            $this->flatSql(),
        );
        self::assertSame(['id' => 'req-1'], $this->params());
    }

    public function testDropRequestsForRemovesBothScopesAndReportsTheCount(): void
    {
        self::assertSame(1, $this->repo(static fn (): int => 1)->dropRequestsFor('peer-1', 'user-1'));

        self::assertStringContainsString('DELETE FROM federation_admin_delegation_requests', $this->sql());
        self::assertStringContainsString('peer_id = :peer_id', $this->sql());
        self::assertStringContainsString('user_id = :user_id', $this->sql());
        self::assertSame(['peer_id' => 'peer-1', 'user_id' => 'user-1'], $this->params());
    }

    /**
     * A withdrawal for one (peer, user) pair is scoped by BOTH columns and by
     * the LOCAL peer row id — never a wire identity — so it cannot sweep
     * another peer's pending asks away.
     */
    public function testDropRequestsForCarriesNoUnscopedPath(): void
    {
        self::assertSame(0, $this->repo(static fn (): mixed => null)->dropRequestsFor('peer-1', 'user-1'));

        $sql = $this->flatSql();
        self::assertStringContainsString('WHERE peer_id = :peer_id AND user_id = :user_id', $sql);
        self::assertStringNotContainsString(' OR ', $sql, 'an OR would widen the sweep to either scope alone');
    }
}
