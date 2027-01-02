<?php

/**
 * Phlix hub test support: Hub.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Tests\Support\Hub;

use RuntimeException;
use Workerman\MySQL\Connection;

use function is_scalar;
use function is_string;
use function ltrim;
use function str_contains;
use function str_starts_with;
use function time;

/**
 * Socket-free {@see Connection} double that emulates the two-table graph
 * `client_relay_tokens` → `servers` well enough for the relay-credential
 * lifecycle to round-trip (phlix-hub-tunnel-008 / S-tunnel-008).
 *
 * ## Why a round-tripping double, not a canned SELECT
 *
 * The claim S-tunnel-008 has to make is a RELATIONSHIP claim: a token stops
 * validating because the `servers` row it was scoped to stopped existing. A
 * stub that answers {@see \Phlix\Hub\Hub\ClientRelayTokenService::validate()}
 * from a token table alone can report that relationship green while the code
 * never reads the server row at all — the exact defect under review. So this
 * double stores BOTH tables and answers the token reads as an actual JOIN over
 * them: a token whose server row is deleted, or whose server row names a
 * different user, is absent from the result because the join finds no partner,
 * not because a stub said so. Delete the join from the service and the
 * lifecycle test reddens; that is what the shape buys.
 *
 * ## Statement coverage
 *
 * Understands exactly the statements the credential lifecycle issues:
 *  - `INSERT INTO client_relay_tokens …` (mint)
 *  - the M-HUB-22 scope-cap `SELECT id FROM client_relay_tokens …` and its
 *    `UPDATE … WHERE id IN (…)` overflow revoke
 *  - the single-read and batched `IN (…)` shapes of
 *    {@see \Phlix\Hub\Hub\ClientRelayTokenService}'s two server-joined lookups
 *  - `UPDATE client_relay_tokens SET revoked_at = NOW() WHERE user_id …`
 *    (the scope revoke — the credential-sever leg)
 *  - `SELECT user_id FROM servers WHERE id = :id LIMIT 1` (the deregister
 *    owner read) and `DELETE FROM servers …` (both delete surfaces)
 *
 * Anything else fails loudly rather than silently returning `[]` — a service
 * that grows a new read must be modelled here deliberately, so the double
 * cannot quietly answer a statement it was never written to understand.
 *
 * ## Strict dialect (finding phlix-hub-tunnel-005, inherited law)
 *
 * Positional `?` placeholders are REJECTED outright: the hub DB dialect is
 * named `:param` only, because the vendored
 * `Workerman\MySQL\Connection::execute()` feeds params through
 * `bindMore()`/`PDO::bindParam()`, which cannot bind a positional list at all.
 * Parameters are read by NAME, so a re-ordered positional list can never
 * silently match.
 *
 * @package Phlix\Hub\Tests\Support\Hub
 */
final class InMemoryRelayGraphConnection extends Connection
{
    /**
     * Minted tokens, keyed by row id.
     *
     * @var array<string, array{
     *     token_hash: string,
     *     user_id: string,
     *     server_id: string,
     *     expires_at: int,
     *     revoked_at: int|null
     * }>
     */
    public array $tokenRows = [];

    /**
     * Claimed servers, keyed by server id.
     *
     * @var array<string, array{user_id: string}>
     */
    public array $serverRows = [];

    /** @var list<string> Ordered log of every statement forwarded here. */
    public array $statements = [];

    /**
     * Fault-injection knob: any statement containing this substring throws
     * instead of executing. Null (the default) never throws.
     *
     * It exists so a test can make the REAL {@see
     * \Phlix\Hub\Hub\ClientRelayTokenService::revokeForUserServer()} fail on a
     * REAL call path. That service is `final`, so it cannot be mocked, and a
     * hand-written fake of it would let the test pass while proving nothing
     * about the statement the leg actually issues.
     */
    public ?string $throwOnStatementContaining = null;

    /**
     * @psalm-suppress MissingParentConstructorCall Intentional: never open a socket.
     */
    public function __construct()
    {
        // Deliberately NOT calling parent::__construct() — no socket in tests.
    }

    /**
     * Seed a `servers` row directly. The lifecycle under test DELETES servers;
     * it never mints them (claiming is a different surface).
     */
    public function seedServer(string $serverId, string $userId): void
    {
        $this->serverRows[$serverId] = ['user_id' => $userId];
    }

    /**
     * Drop a `servers` row the way a bare DBA DELETE would, bypassing every
     * app leg — the shape the join/FK law has to survive.
     */
    public function deleteServerRow(string $serverId): void
    {
        unset($this->serverRows[$serverId]);
    }

    /**
     * Count the ACTIVE (unrevoked, unexpired) rows in one (user, server) scope
     * — the end-state probe the lifecycle tests assert against.
     */
    public function countActiveTokensInScope(string $userId, string $serverId): int
    {
        $now = time();
        $count = 0;
        foreach ($this->tokenRows as $row) {
            if (
                $row['user_id'] === $userId
                && $row['server_id'] === $serverId
                && $row['revoked_at'] === null
                && $row['expires_at'] > $now
            ) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param string                        $query
     * @param array<int|string, mixed>|null $params
     * @param int                           $fetchmode
     *
     * @return mixed
     */
    #[\Override]
    public function query($query = '', $params = null, $fetchmode = \PDO::FETCH_ASSOC)
    {
        $this->statements[] = $query;

        if ($this->throwOnStatementContaining !== null && str_contains($query, $this->throwOnStatementContaining)) {
            throw new RuntimeException(
                'InMemoryRelayGraphConnection: injected fault for statement matching '
                . '\'' . $this->throwOnStatementContaining . '\''
            );
        }

        if (str_contains($query, '?')) {
            throw new RuntimeException(
                'InMemoryRelayGraphConnection: positional \'?\' placeholders are rejected — the hub '
                . 'DB dialect is named :param only (the vendored bindMore()/bindParam path cannot '
                . 'carry positional lists). Statement: ' . $query
            );
        }

        $named = self::normalizeNamedParams($params);
        $now = time();

        // ── client_relay_tokens: mint ──────────────────────────────────────
        if (str_contains($query, 'INSERT INTO client_relay_tokens')) {
            $id = self::scalarParam($named, 'id', $query);
            $this->tokenRows[$id] = [
                'token_hash' => self::scalarParam($named, 'token_hash', $query),
                'user_id'    => self::scalarParam($named, 'user_id', $query),
                'server_id'  => self::scalarParam($named, 'server_id', $query),
                'expires_at' => (int) self::scalarParam($named, 'expires_at', $query),
                'revoked_at' => null,
            ];

            return true;
        }

        // ── client_relay_tokens: the M-HUB-22 scope-cap read ───────────────
        if (str_contains($query, 'SELECT id FROM client_relay_tokens')) {
            return $this->capOverflowRows(
                self::scalarParam($named, 'uid', $query),
                self::scalarParam($named, 'sid', $query),
                self::scalarParam($named, 'fresh', $query),
                $now,
            );
        }

        // ── client_relay_tokens: the cap's overflow revoke ──────────────────
        if (str_contains($query, 'UPDATE client_relay_tokens SET revoked_at = NOW() WHERE id IN (')) {
            $count = 0;
            foreach ($named as $key => $value) {
                if (!is_string($key) || !str_starts_with($key, 'id_') || !is_scalar($value)) {
                    continue;
                }
                $id = (string) $value;
                if (isset($this->tokenRows[$id])) {
                    $this->tokenRows[$id]['revoked_at'] = $now;
                    $count++;
                }
            }

            return $count;
        }

        // ── client_relay_tokens: scope revoke (the credential-sever leg) ───
        if (
            str_contains($query, 'UPDATE client_relay_tokens SET revoked_at = NOW()')
            && str_contains($query, 'user_id = :user_id')
        ) {
            $uid = self::scalarParam($named, 'user_id', $query);
            $sid = self::scalarParam($named, 'server_id', $query);
            $count = 0;
            foreach ($this->tokenRows as $id => $row) {
                if ($row['user_id'] === $uid && $row['server_id'] === $sid && $row['revoked_at'] === null) {
                    $this->tokenRows[$id]['revoked_at'] = $now;
                    $count++;
                }
            }

            return $count;
        }

        // ── client_relay_tokens JOIN servers: the two reads ─────────────────
        if (str_contains($query, 'JOIN servers s ON s.id = t.server_id AND s.user_id = t.user_id')) {
            return $this->joinedTokenRows($query, $named, $now);
        }

        // ── servers: the deregister owner read ──────────────────────────────
        if (str_contains($query, 'SELECT user_id FROM servers WHERE id = :id')) {
            $server = $this->serverRows[self::scalarParam($named, 'id', $query)] ?? null;

            return $server === null ? [] : [['user_id' => $server['user_id']]];
        }

        // ── servers: both delete surfaces ───────────────────────────────────
        if (str_contains($query, 'DELETE FROM servers WHERE id = :id')) {
            return $this->deleteServerStatement($named);
        }

        throw new RuntimeException('InMemoryRelayGraphConnection: unexpected statement: ' . $query);
    }

    /**
     * The cap read: every ACTIVE row of the scope except the freshly minted
     * one, past the newest 19 others (the production statement's
     * `OFFSET 19`, which keeps the scope at MAX_ACTIVE_TOKENS_PER_SCOPE).
     *
     * @return list<array{id: string}>
     */
    private function capOverflowRows(string $userId, string $serverId, string $freshId, int $now): array
    {
        $ids = [];
        foreach ($this->tokenRows as $id => $row) {
            if (
                $id !== $freshId
                && $row['user_id'] === $userId
                && $row['server_id'] === $serverId
                && $row['revoked_at'] === null
                && $row['expires_at'] > $now
            ) {
                $ids[] = $id;
            }
        }

        $rows = [];
        foreach (array_slice($ids, 19) as $id) {
            $rows[] = ['id' => $id];
        }

        return $rows;
    }

    /**
     * The two server-joined lookups, answered as an actual join.
     *
     * @param array<string, mixed> $named
     *
     * @return list<array<string, string>>
     */
    private function joinedTokenRows(string $query, array $named, int $now): array
    {
        $wanted = [];
        if (str_contains($query, 'WHERE t.token_hash = :token_hash')) {
            $wanted[self::scalarParam($named, 'token_hash', $query)] = true;
        } else {
            foreach ($named as $key => $value) {
                if (is_string($key) && str_starts_with($key, 'token_hash_') && is_scalar($value)) {
                    $wanted[(string) $value] = true;
                }
            }
        }

        $batched = str_contains($query, 'SELECT t.token_hash');
        $rows = [];
        foreach ($this->tokenRows as $row) {
            if (!isset($wanted[$row['token_hash']]) || $row['revoked_at'] !== null) {
                continue;
            }
            if ($row['expires_at'] <= $now) {
                continue;
            }

            // THE JOIN: no partner row, no answer. A token outliving its
            // server, or whose server names a different user, is simply not
            // returned — which is the whole law this step exists to install.
            $server = $this->serverRows[$row['server_id']] ?? null;
            if ($server === null || $server['user_id'] !== $row['user_id']) {
                continue;
            }

            $rows[] = $batched
                ? ['token_hash' => $row['token_hash'], 'user_id' => $row['user_id'], 'server_id' => $row['server_id']]
                : ['user_id' => $row['user_id'], 'server_id' => $row['server_id']];
        }

        return $rows;
    }

    /**
     * `DELETE FROM servers WHERE id = :id [AND user_id = :user_id]` — the
     * affected-row verdict both delete surfaces decide on.
     *
     * @param array<string, mixed> $named
     */
    private function deleteServerStatement(array $named): int
    {
        $id = self::scalarParam($named, 'id', 'DELETE FROM servers');
        $server = $this->serverRows[$id] ?? null;
        if ($server === null) {
            return 0;
        }

        // The /me surface scopes its DELETE by user_id as a second guard; when
        // the statement carries it, honour it.
        if (array_key_exists('user_id', $named)) {
            if (!is_scalar($named['user_id']) || (string) $named['user_id'] !== $server['user_id']) {
                return 0;
            }
        }

        unset($this->serverRows[$id]);

        return 1;
    }

    /**
     * Accept the repo-side param shape (colon-free keys, per the vendored
     * bind()'s colon-prefixing) and tolerate colon-prefixed spellings, so
     * lookups are by bare name either way.
     *
     * @param array<int|string, mixed>|null $params
     *
     * @return array<string, mixed>
     */
    private static function normalizeNamedParams(?array $params): array
    {
        $named = [];
        foreach ($params ?? [] as $name => $value) {
            $bare = is_string($name) ? ltrim($name, ':') : (string) $name;
            $named[$bare] = $value;
        }

        return $named;
    }

    /**
     * Required scalar named parameter — missing, non-scalar, or an int key
     * (i.e. a positional list that slipped past the '?' guard) all fail loud.
     *
     * @param array<string, mixed> $named
     */
    private static function scalarParam(array $named, string $name, string $query): string
    {
        if (!array_key_exists($name, $named) || !is_scalar($named[$name])) {
            throw new RuntimeException(
                'InMemoryRelayGraphConnection: required named parameter :' . $name
                . ' is missing or non-scalar. Statement: ' . $query
            );
        }

        return (string) $named[$name];
    }
}
