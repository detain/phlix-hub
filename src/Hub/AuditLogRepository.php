<?php

/**
 * Phlix hub component: Hub.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Hub;

use Phlix\Hub\Common\Support\Ids;
use Workerman\MySQL\Connection;
use Phlix\Shared\Database\RowMap;

/**
 * Repository for persisting and querying audit log entries (Step H.5b).
 *
 * All audit events that flow through {@see \Phlix\Hub\Common\Logger\AuditLogger}
 * are also written to the `audit_logs` table via this repository. The
 * repository uses the async {@see \Workerman\MySQL\Connection} client with
 * named parameterised queries (no PDO/mysqli, no string interpolation).
 *
 * @package Phlix\Hub\Hub
 * @since   H.5b (Hub audit log infrastructure — DB-backed)
  *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
class AuditLogRepository
{
    /**
     * Allow-listed WHERE fragments for {@see self::find()} (hub-tunnel-070).
     *
     * Every supported filter key maps to exactly one literal SQL predicate plus
     * the name of the bound parameter that predicate already names — no filter
     * VALUE is ever concatenated into the statement text. Keys absent from this
     * map are ignored, so the set of predicates `find()` can emit is closed by
     * the map itself. {@see \Phlix\Hub\Tests\Unit\Hub\AuditLogRepositoryTest}
     * enumerates this constant by reflection and replays every entry through
     * {@see \Phlix\Hub\Tests\Support\BindingContractConnection}, so a key added
     * here is covered by the pin the moment it is added: widening the allow-list
     * is a reviewed act, not an accident. The only values that reach the SQL text
     * are the clamped int LIMIT/OFFSET literals assembled in {@see self::find()}.
     *
     * @var array<string, array{sql: string, param: string}>
     */
    private const array FILTER_FRAGMENTS = [
        'event'    => ['sql' => 'al.event = :event', 'param' => 'event'],
        'user_id'  => ['sql' => 'al.user_id = :userId', 'param' => 'userId'],
        'resource' => ['sql' => 'al.resource = :resource', 'param' => 'resource'],
        'action'   => ['sql' => 'al.action = :action', 'param' => 'action'],
        'success'  => ['sql' => 'al.success = :success', 'param' => 'success'],
        'from'     => ['sql' => 'al.created_at >= FROM_UNIXTIME(:from)', 'param' => 'from'],
        'to'       => ['sql' => 'al.created_at <= FROM_UNIXTIME(:to)', 'param' => 'to'],
    ];

    /**
     * @param Connection $db Async MySQL connection used for all queries.
     *
     * @since H.5b
     */
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Persist a single audit log entry.
     *
     * @param string      $event      Event type slug (e.g. "login", "logout").
     * @param string|null  $userId     Affected user UUID (null for system events).
     * @param string|null  $sessionId  Session ID if applicable.
     * @param string|null  $deviceId    Device/client identifier.
     * @param string|null  $resource   Resource id or path targeted by the action.
     * @param string|null  $action     Action performed (e.g. "request.approve").
     * @param bool         $success    Whether the operation succeeded.
     * @param string|null  $reason     Short machine-friendly reason tag.
     * @param string|null  $ipAddress  IPv4 or IPv6 client address.
     * @param string|null  $userAgent  Client User-Agent string.
     * @param array<string, mixed> $context Additional structured context.
     *
     * @since H.5b
     */
    public function log(
        string $event,
        ?string $userId = null,
        ?string $sessionId = null,
        ?string $deviceId = null,
        ?string $resource = null,
        ?string $action = null,
        bool $success = true,
        ?string $reason = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        array $context = [],
    ): void {
        $id = Ids::uuidV4();
        $contextJson = $context !== [] ? json_encode($context, JSON_THROW_ON_ERROR) : null;

        $this->db->query(
            'INSERT INTO audit_logs'
                . ' (id, event, user_id, session_id, device_id, resource, action,'
                . '  success, reason, ip_address, user_agent, context_json)'
                . ' VALUES (:id, :event, :userId, :sessionId, :deviceId, :resource,'
                . '         :action, :success, :reason, :ipAddress, :userAgent, :contextJson)',
            [
                'id' => $id,
                'event' => $event,
                'userId' => $userId,
                'sessionId' => $sessionId,
                'deviceId' => $deviceId,
                'resource' => $resource,
                'action' => $action,
                'success' => $success ? 1 : 0,
                'reason' => $reason,
                'ipAddress' => $ipAddress,
                'userAgent' => $userAgent,
                'contextJson' => $contextJson,
            ],
        );
    }

    /**
     * Query audit log entries with optional filters.
     *
     * @param array<string, mixed> $filters Supported keys:
     *   - event (string): Filter by event type.
     *   - user_id (string): Filter by user UUID.
     *   - resource (string): Filter by resource id/path.
     *   - action (string): Filter by action tag.
     *   - success (bool): Filter by success flag.
     *   - from (int): Unix timestamp — created_at >= from.
     *   - to (int): Unix timestamp — created_at <= to.
     *   - limit (int): Number of rows to return (1-200, default 50).
     *   - offset (int): Row offset for pagination (default 0).
     *
     * @return array{entries: list<array<string, mixed>>, total: int}
     *
     * @since H.5b
     */
    public function find(array $filters = []): array
    {
        // hub-tunnel-070: the WHERE clause is assembled ONLY from the
        // FILTER_FRAGMENTS allow-list. The predicate TEXT comes from that
        // constant and every filter VALUE leaves through the bound :param the
        // fragment names, so nothing caller-supplied is concatenated into SQL.
        $conditions = ['1=1'];
        $params = [];

        foreach (self::FILTER_FRAGMENTS as $key => $fragment) {
            if (!array_key_exists($key, $filters)) {
                continue;
            }

            $bound = self::bindValueFor($key, $filters[$key]);

            if ($bound === null) {
                continue;
            }

            $conditions[] = $fragment['sql'];
            $params[$fragment['param']] = $bound;
        }

        $where = implode(' AND ', $conditions);
        /** @var mixed $limitRaw */
        $limitRaw = $filters['limit'] ?? null;
        $limit = is_numeric($limitRaw) ? max(1, min(200, (int) $limitRaw)) : 50;
        /** @var mixed $offsetRaw */
        $offsetRaw = $filters['offset'] ?? null;
        $offset = is_numeric($offsetRaw) ? max(0, (int) $offsetRaw) : 0;

        /** @var mixed $countRows */
        $countRows = $this->db->query(
            'SELECT COUNT(*) as cnt FROM audit_logs al WHERE ' . $where,
            $params,
        );
        $total = 0;
        if (is_array($countRows) && isset($countRows[0]) && is_array($countRows[0])) {
            /** @var mixed $cnt */
            $cnt = $countRows[0]['cnt'] ?? null;
            if (is_numeric($cnt)) {
                $total = (int) $cnt;
            }
        }

        /** @var mixed $rows */
        $rows = $this->db->query(
            // M31 law, alias form: `al.*` was the one wildcard projection the
            // SELECT-* sweep left behind (aliased join) — a schema column now
            // leaks into every admin audit response by accident. Explicit set
            // = the 13 audit_logs columns (029) in stored order + the two
            // joined actor fields.
            "SELECT al.id, al.event, al.user_id, al.session_id, al.device_id, al.resource, al.action,"
                . " al.success, al.reason, al.ip_address, al.user_agent, al.context_json, al.created_at,"
                . " u.display_name AS actor_name, u.username AS actor_username"
                . " FROM audit_logs al"
                . " LEFT JOIN users u ON u.id = al.user_id"
                . ' WHERE ' . $where
                . ' ORDER BY al.created_at DESC'
                // hub-tunnel-070: `%d` makes the two clamped ints the only
                // caller-influenced bytes in this statement — a non-int can
                // never survive the format, and both are range-clamped above.
                // Pinned by testLimitAndOffsetAreIntLiteralsOnly().
                . sprintf(' LIMIT %d OFFSET %d', $limit, $offset),
            $params,
        );

        $entries = [];
        if (is_array($rows)) {
            /** @var mixed $row */
            foreach ($rows as $row) {
                if (is_array($row) && is_string(key($row))) {
                    /** @var array<string, mixed> $typedRow */
                    $typedRow = $row;
                    $entries[] = $this->rowToEntry($typedRow);
                }
            }
        }

        return ['entries' => $entries, 'total' => $total];
    }

    /**
     * The typed gate for one allow-listed filter key (hub-tunnel-070).
     *
     * {@see self::find()} binds a predicate ONLY when this returns a value: the
     * caller's raw filter value must have the type that predicate can carry, and
     * what comes back is always a scalar the driver can bind — never SQL text.
     *
     * @param string $key   One of the {@see self::FILTER_FRAGMENTS} keys.
     * @param mixed  $value The caller-supplied filter value.
     *
     * @return string|int|null The bindable value, or null to skip the predicate.
     */
    private static function bindValueFor(string $key, mixed $value): string|int|null
    {
        if ($key === 'success') {
            return is_bool($value) ? ($value ? 1 : 0) : null;
        }

        if ($key === 'from' || $key === 'to') {
            return is_numeric($value) ? (int) $value : null;
        }

        return is_string($value) ? $value : null;
    }

    /**
     * Convert a database row to an entry array with proper type coercion.
     *
     * @param array<string, mixed> $row Raw database row.
     *
     * @return array<string, mixed> Entry array with typed fields.
     *
     * @since H.5b
     */
    private function rowToEntry(array $row): array
    {
        /** @var mixed $contextJson */
        $contextJson = $row['context_json'] ?? null;
        /** @var mixed $context */
        $context = null;
        if ($contextJson !== null && is_string($contextJson) && $contextJson !== '') {
            /** @psalm-suppress MixedAssignment */
            $context = json_decode($contextJson, true);
        }

        /** @var mixed $successRaw */
        $successRaw = $row['success'] ?? 1;
        $successInt = is_numeric($successRaw) ? (int) $successRaw : 1;

        // Friendly actor name from the joined users table: prefer display_name,
        // fall back to username, else null (system events / deleted users).
        /** @var mixed $actorName */
        $actorName = $row['actor_name'] ?? null;
        /** @var mixed $actorUsername */
        $actorUsername = $row['actor_username'] ?? null;
        $actor = null;
        if (is_string($actorName) && $actorName !== '') {
            $actor = $actorName;
        } elseif (is_string($actorUsername) && $actorUsername !== '') {
            $actor = $actorUsername;
        }

        return [
            'id' => RowMap::str($row, 'id', ''),
            'event' => RowMap::str($row, 'event', ''),
            'user_id' => $row['user_id'] ?? null,
            'actor' => $actor,
            'session_id' => $row['session_id'] ?? null,
            'device_id' => $row['device_id'] ?? null,
            'resource' => $row['resource'] ?? null,
            'action' => $row['action'] ?? null,
            'success' => $successInt === 1,
            'reason' => $row['reason'] ?? null,
            'ip_address' => $row['ip_address'] ?? null,
            'user_agent' => $row['user_agent'] ?? null,
            'context' => $context,
            'created_at' => RowMap::nullableStr($row, 'created_at'),
        ];
    }
}
