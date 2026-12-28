<?php

/**
 * Phlix hub component: Hub.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Hub;

use Phlix\Shared\Database\UpsertSyntax;
use Phlix\Hub\Auth\RateLimitException;
use Phlix\Hub\Common\Database\KeySweeper;
use Phlix\Hub\Common\RateLimit\RateLimiterInterface;
use Phlix\Hub\Common\Support\Ids;
use InvalidArgumentException;
use Phlix\Hub\Common\Logger\StructuredLogger;
use Phlix\Hub\Jwt\JwtHeader;
use Phlix\Shared\Hub\HeartbeatDto;
use Phlix\Shared\Hub\LibraryRef;
use Workerman\MySQL\Connection;

/**
 * Processes server heartbeat messages from enrolled servers.
 *
 * On `handle`:
 *   1. Validates the enrollment JWT (signature + expiry).
 *   2. Finds the server by serverId.
 *   3. Updates servers.last_seen_at, status='online', version,
 *      hostname_candidates_json, heartbeat_interval.
 *   4. Syncs the cached server_libraries set (bounded by the
 *      MAX_LIBRARY_* caps enforced at the HTTP boundary; stale rows
 *      pruned whenever an accepted set changes).
 *
 * @package Phlix\Hub\Hub
  *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
class HeartbeatHandler
{
    /**
     * M-HUB-15: hard cap on how many libraries one heartbeat may report.
     *
     * A real server exposes a handful of libraries; 500 is a ~5x headroom over
     * any realistic worst case while keeping the accepted set a BOUNDED amount
     * of upsert work per beat. Together with the stale-row prune in
     * {@see self::updateServerLibraries()} this makes server_libraries growth
     * per enrolled server finite: rows ≤ MAX_LIBRARY_COUNT at all times.
     */
    public const int MAX_LIBRARY_COUNT = 500;

    /**
     * M-HUB-15: maximum CHARACTER count of a reported library_id, pinned to the
     * server_libraries.library_id column width CHAR(36) (migration 031).
     * utf8mb4 columns measure in characters, so the check counts characters
     * (mb_strlen), not bytes.
     */
    public const int MAX_LIBRARY_ID_CHARS = 36;

    /**
     * M-HUB-15: maximum CHARACTER count of a reported library_name, pinned to
     * the server_libraries.library_name column width VARCHAR(255) (migration 031).
     */
    public const int MAX_LIBRARY_NAME_CHARS = 255;

    /**
     * hub-tunnel-036: maximum CHARACTER count of a reported version, pinned to
     * the servers.version / server_heartbeats.version column width VARCHAR(32)
     * (migration 002) — the same 32-char cap the claim path enforces in
     * {@see ClaimRequestHandler::validateClaimRequest()}. utf8mb4 columns
     * measure in characters, so the guard counts characters (mb_strlen), not
     * bytes — the {@see self::libraryListViolation()} precedent.
     */
    public const int MAX_VERSION_CHARS = 32;

    /**
     * hub-tunnel-016: upper bound of stale rows one
     * {@see self::pruneAllServerHeartbeats()} sweep may delete per tick.
     * Matches the family precedent ({@see \Phlix\Hub\ServerReaper::HEARTBEAT_SWEEP_BATCH_SIZE}
     * and every KeySweeper-backed pruner's 1000): the cap bounds one tick's
     * lock footprint; any leftover backlog drains on the next tick.
     */
    private const int PRUNE_ALL_BATCH_SIZE = 1000;

    /**
     * @param Connection           $db         MySQL connection.
     * @param EnrollmentJwtService $jwtService JWT validation service.
     * @param StructuredLogger     $logger     Application logger.
     * @param RateLimiterInterface $rateLimiter Bounded, TTL-windowed rate limiter keyed by server id.
     */
    public function __construct(
        private readonly Connection $db,
        private readonly EnrollmentJwtService $jwtService,
        private readonly StructuredLogger $logger,
        private readonly RateLimiterInterface $rateLimiter,
    ) {
    }

    /**
     * Boundary check for the heartbeat libraries list (M-HUB-15).
     *
     * The shared HeartbeatDto guarantees TYPES only; the hub owns the SIZE
     * limits because they are properties of its own storage schema. The single
     * HTTP boundary (ServerController::heartbeat) calls this after DTO parsing
     * and answers 400 Bad Request on a violation, so nothing oversized ever
     * reaches updateServerLibraries() and the write leg may trust its input.
     *
     * @param list<LibraryRef> $libraries
     *
     * @return string|null A descriptive violation message, or null when the
     *                     list is within every limit.
     */
    public static function libraryListViolation(array $libraries): ?string
    {
        if (count($libraries) > self::MAX_LIBRARY_COUNT) {
            return sprintf(
                'Heartbeat "libraries" exceeds the maximum of %d entries (got %d).',
                self::MAX_LIBRARY_COUNT,
                count($libraries),
            );
        }

        foreach ($libraries as $index => $ref) {
            $idChars = mb_strlen($ref->libraryId, 'UTF-8');
            if ($idChars > self::MAX_LIBRARY_ID_CHARS) {
                return sprintf(
                    'Heartbeat library at index %d: "library_id" exceeds the maximum length of %d characters (got %d).',
                    $index,
                    self::MAX_LIBRARY_ID_CHARS,
                    $idChars,
                );
            }

            $nameChars = mb_strlen($ref->libraryName, 'UTF-8');
            if ($nameChars > self::MAX_LIBRARY_NAME_CHARS) {
                return sprintf(
                    'Heartbeat library at index %d: "library_name" '
                    . 'exceeds the maximum length of %d characters (got %d).',
                    $index,
                    self::MAX_LIBRARY_NAME_CHARS,
                    $nameChars,
                );
            }
        }

        return null;
    }

    /**
     * Boundary check for the heartbeat scalar fields (hub-tunnel-036).
     *
     * The claim path bounds `version` at 32 chars and every hostname candidate
     * at {@see ClaimRequestHandler::MAX_HOSTNAME_LENGTH} before its INSERT;
     * the heartbeat rewrites the SAME columns straight from the
     * JWT-authenticated payload, and until now carried no length guard at all,
     * so an over-long version or candidate reached MySQL and answered 1406 →
     * 500 — a self-DoS per beat from a misbehaving server. This mirrors the
     * claim-path 32/253 caps with the {@see self::libraryListViolation()}
     * shape (mb_strlen character counts, descriptive message, null when the
     * beat is within every limit) so the HTTP boundary can refuse the beat
     * with the registered 400 invalid_payload frame instead of eating a 500.
     *
     * The CANDIDATE-COUNT cap stays where S-tunnel-23 put it (the truncating
     * leg inside {@see self::handle()} — over-advertisement must not silence
     * a beat); this guard covers the two LENGTH caps that cannot be truncated
     * honestly: a clipped version string or clipped hostname is a lie about
     * the server, so the beat is refused outright.
     *
     * @param string       $version            Reported server version.
     * @param list<string> $hostnameCandidates Reported hostname candidates.
     *
     * @return string|null A descriptive violation message, or null when every
     *                     field is within its cap.
     */
    public static function heartbeatFieldViolation(string $version, array $hostnameCandidates): ?string
    {
        $versionChars = mb_strlen($version, 'UTF-8');
        if ($versionChars > self::MAX_VERSION_CHARS) {
            return sprintf(
                'Heartbeat "version" exceeds the maximum length of %d characters (got %d).',
                self::MAX_VERSION_CHARS,
                $versionChars,
            );
        }

        foreach ($hostnameCandidates as $index => $candidate) {
            $candidateChars = mb_strlen($candidate, 'UTF-8');
            if ($candidateChars > ClaimRequestHandler::MAX_HOSTNAME_LENGTH) {
                return sprintf(
                    'Heartbeat "hostnameCandidates" at index %d exceeds the maximum length of %d characters (got %d).',
                    $index,
                    ClaimRequestHandler::MAX_HOSTNAME_LENGTH,
                    $candidateChars,
                );
            }
        }

        return null;
    }

    /**
     * Process a heartbeat from a server.
     *
     * @param string      $serverId       Server UUID from the hub.
     * @param string      $enrollmentJwt  The server's enrollment JWT.
     * @param HeartbeatDto $heartbeat      Heartbeat payload.
     *
     * @throws InvalidArgumentException When JWT is refused (401 — the message is the
     *                                  truthful reason string, see
     *                                  {@see self::enrollmentRejection()}) or server
     *                                  not found (404).
     * @throws RateLimitException When the heartbeat rate limit for this server is exceeded (429).
     */
    public function handle(string $serverId, string $enrollmentJwt, HeartbeatDto $heartbeat): void
    {
        $tokenKid = JwtHeader::kid($enrollmentJwt);
        if ($tokenKid === null) {
            // No parsable kid: JwtHeader::kid() returns null only for an
            // unparsable/absent header, so this leg is malformed, never
            // expired or an unknown key.
            throw new InvalidArgumentException($this->enrollmentRejection($serverId, $enrollmentJwt, null));
        }
        $payload = $this->jwtService->validateEnrollmentJwt($enrollmentJwt, $tokenKid);
        if ($payload === null) {
            throw new InvalidArgumentException($this->enrollmentRejection($serverId, $enrollmentJwt, $tokenKid));
        }

        if (($payload['server_id'] ?? '') !== $serverId) {
            throw new InvalidArgumentException('SERVER_NOT_FOUND');
        }

        // HB-4.6c: rate limit keyed by the JWT-proven server id, AFTER the
        // enrollment-JWT validation above so an unproven id can never mint a
        // bucket. The `rate_limiter.heartbeat` profile is 30/60s — generous
        // for the legitimate ~60s heartbeat cadence (the old 5/900 login-grade
        // limiter tripped normal heartbeats).
        $state = $this->rateLimiter->hit('heartbeat:' . $serverId);
        if ($state->limited) {
            throw new RateLimitException(
                resetAt: $state->resetAt,
                remaining: 0,
            );
        }

        // S-tunnel-23 (hub__tunnel-007): heartbeat hostname-candidates belt.
        // The claim path bounds hostnameCandidates at
        // ClaimRequestHandler::MAX_HOSTNAME_CANDIDATES (M-HUB-13) and
        // servers.hostname_candidates_json is seeded from that validated
        // list — but a heartbeat REWRITES the same column (and every
        // server_heartbeats row) straight from the JWT-authenticated payload
        // with no count bound, so an enrolled server could park an
        // arbitrarily long array there on every beat. Cap parity: drop the
        // excess at this boundary and warn — never reject, a heartbeat must
        // not be silenced for an over-advertisement. Both writes below bind
        // this one capped JSON. The root-cause list bound in phlix-shared
        // HostGrammar is owned by that target's lane, deliberately not
        // re-implemented here.
        $hostnameCandidates = $heartbeat->hostnameCandidates;
        $reportedCandidates = count($hostnameCandidates);
        if ($reportedCandidates > ClaimRequestHandler::MAX_HOSTNAME_CANDIDATES) {
            $this->logger->warning('Heartbeat hostname candidates exceed the shared claim-path cap; excess dropped', [
                'server_id' => $serverId,
                'reported'  => $reportedCandidates,
                'cap'       => ClaimRequestHandler::MAX_HOSTNAME_CANDIDATES,
            ]);
            $hostnameCandidates = array_slice(
                $hostnameCandidates,
                0,
                ClaimRequestHandler::MAX_HOSTNAME_CANDIDATES,
            );
        }
        $hostnameJson = json_encode($hostnameCandidates, JSON_THROW_ON_ERROR);

        // Wrap the SELECT … FOR UPDATE existence check and the dependent
        // UPDATE/INSERT in an explicit transaction. Under autocommit the
        // FOR UPDATE row lock would be released the instant the SELECT
        // returned, so it could not actually serialise a concurrent
        // deregister/update of the same server against this heartbeat;
        // PhlixMySQLConnection::beginTrans() additionally holds the
        // per-connection coroutine mutex for the whole transaction so no
        // other coroutine can interleave a query onto the shared socket
        // between the existence check and the writes.
        $this->db->beginTrans();
        try {
            /** @var list<array<string, mixed>> $rows */
            $rows = $this->db->query(
                'SELECT id FROM servers WHERE id = :id FOR UPDATE',
                ['id' => $serverId],
            );

            if (empty($rows)) {
                throw new InvalidArgumentException('SERVER_NOT_FOUND');
            }

            // R19-04: servers.last_seen_at is stamped with the DATABASE clock
            // (NOW()), not PHP's `date()`. The reaper compares this column
            // against MySQL's NOW() (ServerReaper::markStaleServersOffline());
            // a PHP-written value formats in the PHP process timezone while
            // NOW() formats in the MySQL session timezone, and any skew — e.g.
            // host TZ ≠ container TZ — silently shifts the freshness margin
            // and false-flips servers offline (or keeps ghosts online).
            // Single clock, single source of truth.
            $this->db->query(
                "UPDATE servers SET status = 'online', last_seen_at = NOW(), version = :version,
                 hostname_candidates_json = :hostname_candidates_json WHERE id = :id",
                [
                    'version' => $heartbeat->version,
                    'hostname_candidates_json' => $hostnameJson,
                    'id' => $serverId,
                ],
            );

            $this->db->query(
                "INSERT INTO server_heartbeats (id, server_id, version, uptime_seconds, active_sessions,
                 active_transcodes, hostname_candidates_json, received_at)
                 VALUES (:id, :server_id, :version, :uptime_seconds, :active_sessions, :active_transcodes,
                 :hostname_candidates_json, NOW())",
                [
                    // R19-04: server_heartbeats.received_at is stamped with the
                    // DATABASE clock (NOW() in the VALUES list) — the same
                    // column the retention sweep (ServerReaper::sweepHeartbeats)
                    // ages against NOW(). No PHP-clock param rides this write.
                    'id' => Ids::uuidV4(),
                    'server_id' => $serverId,
                    'version' => $heartbeat->version,
                    'uptime_seconds' => $heartbeat->uptimeSeconds,
                    'active_sessions' => $heartbeat->activeSessions,
                    'active_transcodes' => $heartbeat->activeTranscodes,
                    'hostname_candidates_json' => $hostnameJson,
                ],
            );

            // Store libraries reported by the server (same transaction so the
            // cached library list is consistent with the heartbeat row).
            if (!empty($heartbeat->libraries)) {
                $this->updateServerLibraries($serverId, $heartbeat->libraries);
            }

            $this->db->commitTrans();
        } catch (\Throwable $e) {
            // hub-tunnel-006: when the pooled connection died first (MySQL
            // 2006/2013) rollBackTrans() itself throws — that secondary
            // failure must not mask the original, diagnosable error. Roll
            // back best-effort, announce the rollback failure, and rethrow
            // $e (mirrors AuthManager::register()'s rollback shape).
            try {
                $this->db->rollBackTrans();
            } catch (\Throwable $rollbackError) {
                $this->logger->error('Failed to roll back failed heartbeat', [
                    'server_id'      => $serverId,
                    'rollback_error' => $rollbackError->getMessage(),
                ]);
            }

            throw $e;
        }

        $this->logger->debug('Heartbeat received', [
            'server_id' => $serverId,
            'version' => $heartbeat->version,
        ]);
    }

    /**
     * Update the cached libraries for a server — upsert the reported set AND
     * prune rows the server no longer reports (M-HUB-15).
     *
     * Computes a SHA-256 hash of the library list (sorted by libraryId) and
     * compares it against the last stored hash. When the hash matches the
     * previous heartbeat's hash, ALL library-table writes are skipped (no
     * upserts, no prune, no hash-row update) — the cached set is provably
     * already exactly what was reported.
     *
     * When the hash differs, the accepted set is written in the caller's
     * transaction: every reported library is upserted, then a single DELETE
     * prunes every server_libraries row whose library_id was NOT reported.
     * The cache therefore always mirrors the last accepted set, and per-server
     * growth is hard-bounded: the HTTP boundary caps the reported list via
     * {@see self::libraryListViolation()} (count ≤ MAX_LIBRARY_COUNT, fields
     * within the column widths), so a hostile server rotating unique ids each
     * beat churns a bounded window instead of accumulating rows forever.
     *
     * Honest edge of the story: an EMPTY reported list never reaches here (the
     * caller skips it), because the shared DTO cannot distinguish "server
     * reported no libraries" from "server omitted the key" — treating omission
     * as an erasure would wipe caches on every library-less beat. A server that
     * genuinely drops all its libraries keeps the last cached rows until the
     * next non-empty report or until server deletion (FK ON DELETE CASCADE).
     *
     * @param string          $serverId  Server UUID.
     * @param list<LibraryRef> $libraries Library list (non-empty; pre-checked
     *                                    against the size caps at the boundary).
     */
    private function updateServerLibraries(string $serverId, array $libraries): void
    {
        $hash = $this->computeLibraryListHash($libraries);

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT hash FROM server_library_hashes WHERE server_id = :server_id',
            ['server_id' => $serverId],
        );

        /** @var string|null $previousHash */
        $previousHash = $rows[0]['hash'] ?? null;

        // Hash matches previous heartbeat — nothing changed, skip upserts.
        if ($previousHash === $hash) {
            return;
        }

        // Minor 40 — ONE multi-row upsert instead of one statement per
        // library. The generated named placeholders follow the same
        // RelaySessionManager ladder as the prune DELETE below; the list is
        // hard-bounded by MAX_LIBRARY_COUNT at the HTTP boundary, so the
        // single statement can never grow unbounded. The new_row alias in the update
        // clause keeps each conflicting row updating from its own tuple
        // (byte-identical effect to the old per-row :library_name_update).
        /** @var array<string, mixed> $upsertParams */
        $upsertParams = [];
        /** @var list<string> $tuples */
        $tuples = [];
        foreach ($libraries as $i => $ref) {
            $tuples[] = sprintf(
                '(:id_%d, :server_id_%d, :library_id_%d, :library_name_%d, NOW(), NOW())',
                $i,
                $i,
                $i,
                $i
            );
            $upsertParams['id_' . $i] = Ids::uuidV4();
            $upsertParams['server_id_' . $i] = $serverId;
            $upsertParams['library_id_' . $i] = $ref->libraryId;
            $upsertParams['library_name_' . $i] = $ref->libraryName;
        }

        $this->db->query(
            UpsertSyntax::adapt(
                'INSERT INTO server_libraries (id, server_id, library_id, library_name, created_at, updated_at)
                 VALUES ' . implode(', ', $tuples) .
                ' AS new_row ON DUPLICATE KEY UPDATE library_name = new_row.library_name, updated_at = NOW()'
            ),
            $upsertParams,
        );

        // M-HUB-15: prune stale rows — every cached library this server did NOT
        // report is removed, in the same transaction as the upserts above.
        // Generated named placeholders (one per reported id) follow the
        // RelaySessionManager NOT IN precedent; the list is guaranteed
        // non-empty by both the caller and the boundary caps.
        /** @var array<string, string> $pruneParams */
        $pruneParams = ['server_id' => $serverId];
        $keepPlaceholders = [];
        foreach ($libraries as $index => $ref) {
            $key = 'keep_library_id_' . $index;
            $keepPlaceholders[] = ':' . $key;
            $pruneParams[$key] = $ref->libraryId;
        }
        $this->db->query(
            'DELETE FROM server_libraries
             WHERE server_id = :server_id
               AND library_id NOT IN (' . implode(', ', $keepPlaceholders) . ')',
            $pruneParams,
        );

        // Persist the new hash so the next heartbeat can skip upserts when unchanged.
        // FX-HUB (2026-11-20): the old `hash = :hash_update` double-bind shape was
        // the one raw-ODKU survivor that the shared kernel can rewrite; converted
        // behind adapt() after a real-MySQL zero-drift differential (final state
        // and raw affectedRows compared by value across bound/alias/VALUES arms —
        // gates/FXHUB-diff-mysql.log). The alias arm is also warning-clean, unlike
        // the VALUES() rendering which carries engine-advertised 1287 debt.
        $this->db->query(
            UpsertSyntax::adapt(
                'INSERT INTO server_library_hashes (server_id, hash, updated_at)
                 VALUES (:server_id, :hash, NOW())
                  AS new_row
                 ON DUPLICATE KEY UPDATE hash = new_row.hash, updated_at = NOW()'
            ),
            [
                'server_id' => $serverId,
                'hash' => $hash,
            ],
        );
    }

    /**
     * Compute a SHA-256 hash of the library list.
     *
     * The list is canonicalised by sorting on libraryId before hashing so that
     * semantically identical lists always produce the same hash regardless of
     * the order in which the server sent them.
     *
     * @param list<LibraryRef> $libraries
     */
    private function computeLibraryListHash(array $libraries): string
    {
        // Sort by libraryId for stable, deterministic ordering.
        usort(
            $libraries,
            static fn(LibraryRef $a, LibraryRef $b): int => $a->libraryId <=> $b->libraryId,
        );

        $canonical = array_map(
            static fn(LibraryRef $ref): array => $ref->toPayload(),
            $libraries,
        );

        return hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
    }

    /**
     * Check whether a server is owned by a specific user.
     *
     * @param string $serverId Server UUID.
     * @param string $userId  User UUID.
     */
    public function isServerOwnedByUser(string $serverId, string $userId): bool
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT id FROM servers WHERE id = :id AND user_id = :user_id LIMIT 1',
            ['id' => $serverId, 'user_id' => $userId],
        );
        return !empty($rows);
    }

    /**
     * Get recent heartbeat history for a server.
     *
     * M-HUB-19 encoding law: `received_at` (a DATETIME column) is converted
     * SQL-side via `UNIX_TIMESTAMP()` — the hub's established idiom for
     * shipping timestamps as unix seconds (cf. ServerInfoHandler's
     * `UNIX_TIMESTAMP(s.last_seen_at)` and this manager's own
     * `UNIX_TIMESTAMP(opened_at)` idle probe). A non-numeric value (DB
     * anomaly) yields null — an honest unknown — never the fake 0 that the
     * old `is_numeric ? (int) : 0` mapper shipped for EVERY row, since a
     * raw DATETIME string is never numeric.
     *
     * @param string $serverId Server UUID.
     * @param int    $limit    Maximum number of rows to return.
     *
     * @return list<array<string, mixed>> Rows with `received_at` as
     *                                    unix-seconds int|null.
     */
    public function getHeartbeatHistory(string $serverId, int $limit = 20): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT id, version, uptime_seconds, active_sessions, active_transcodes,
                    UNIX_TIMESTAMP(received_at) AS received_at
             FROM server_heartbeats
             WHERE server_id = :server_id
             ORDER BY received_at DESC
             LIMIT :limit',
            ['server_id' => $serverId, 'limit' => $limit],
        );

        /** @var list<array<string, mixed>> $result */
        $result = [];
        $int = fn (mixed $v): int => is_numeric($v) ? (int) $v : 0;
        /** @var \Closure(mixed): ?int */
        $unixOrNull = static fn (mixed $v): ?int => is_numeric($v) ? (int) $v : null;
        foreach ($rows as $row) {
            /** @var array<string, mixed> $typedRow */
            $typedRow = $row;
            $result[] = [
                'id'               => $typedRow['id'],
                'version'         => $typedRow['version'],
                'uptime_seconds'  => $int($typedRow['uptime_seconds'] ?? ''),
                'active_sessions' => $int($typedRow['active_sessions'] ?? ''),
                'active_transcodes' => $int($typedRow['active_transcodes'] ?? ''),
                'received_at'     => $unixOrNull($typedRow['received_at'] ?? null),
            ];
        }
        return $result;
    }

    /**
     * Prune old heartbeat rows for a specific server, keeping only the most
     * recent N rows (ring-delete pattern).
     *
     * Only executes the DELETE when the server has more than $keepLast rows,
     * so the query is a no-op for servers with few heartbeats.
     *
     * The ring-delete query uses a double-nested subquery to work around
     * MySQL's restriction on DELETE from a table that appears in a subquery.
     *
     * @param string $serverId Server UUID.
     * @param int    $keepLast Number of most-recent rows to keep per server.
     *
     * @return int Number of rows deleted (0 if not enough rows to prune).
     */
    public function pruneServerHeartbeats(string $serverId, int $keepLast = 100): int
    {
        // Early exit: only prune when there are more rows than we want to keep.
        /** @var list<array<string, mixed>> $countRows */
        $countRows = $this->db->query(
            'SELECT COUNT(*) AS cnt FROM server_heartbeats WHERE server_id = :server_id',
            ['server_id' => $serverId],
        );
        /** @var int|numeric-string|null $rawCount */
        $rawCount = $countRows[0]['cnt'] ?? null;
        $count = is_numeric($rawCount) ? (int) $rawCount : 0;
        if ($count <= $keepLast) {
            return 0;
        }

        /** @var mixed $result */
        $result = $this->db->query(
            'DELETE FROM server_heartbeats
             WHERE server_id = :server_id
               AND id NOT IN (
                   SELECT id FROM (
                       SELECT id FROM server_heartbeats
                       WHERE server_id = :server_id2
                       ORDER BY received_at DESC
                       LIMIT :keep_last
                   ) AS t
               )',
            [
                'server_id' => $serverId,
                'server_id2' => $serverId,
                'keep_last' => $keepLast,
            ],
        );

        $deleted = is_numeric($result) ? (int) $result : 0;

        if ($deleted > 0) {
            $this->logger->debug('HeartbeatHandler: pruned server heartbeats', [
                'server_id' => $serverId,
                'deleted' => $deleted,
                'kept' => $keepLast,
            ]);
        }

        return $deleted;
    }

    /**
     * Prune old heartbeat rows for all servers, keeping only the most recent
     * N rows per server.
     *
     * hub-tunnel-016: set-based retention prune. The old sweep re-discovered
     * every server each 60s tick (`SELECT DISTINCT server_id`) and then ran
     * TWO queries per server — a COUNT probe plus a per-server ring-delete
     * anti-join — an O(servers) N+1 storm on the maintenance worker. The
     * retain-k law now folds into ONE stale-id discovery statement: a window
     * function ranks each server's rows newest-first
     * (`ROW_NUMBER() OVER (PARTITION BY server_id ORDER BY received_at DESC,
     * id DESC)`) and every row ranked past $keepLast is stale for the whole
     * fleet at once. The stale ids leave through the shared
     * {@see KeySweeper} — the same Minor-42 two-phase shape every other hub
     * pruner uses: one non-locking, PK-ordered, batch-capped SELECT, then one
     * `DELETE … WHERE id IN (:id_0, …)` that locks exactly the named PRIMARY
     * KEY rows in PK order, deadlock-retried. The sweep therefore issues a
     * FIXED number of statements per tick regardless of server count
     * (pinned by HeartbeatHandlerTest); the {@see self::PRUNE_ALL_BATCH_SIZE}
     * cap bounds one tick's work and any leftover backlog drains next tick.
     *
     * The `id DESC` tie-break keeps the ranking deterministic within one
     * snapshot, so a row judged stale is stale for every reader of it.
     *
     * Twin-sweep disclosure: {@see \Phlix\Hub\ServerReaper::sweepHeartbeats()}
     * sweeps the SAME table under the OTHER retention law — a time-based
     * `received_at < NOW() - INTERVAL n DAY` purge, not this per-server row
     * window. The two are complementary (a burst of beats inside the day
     * window is pruned here; aged rows outside it are purged there) and the
     * outside-group consolidation note stays in the plan.
     *
     * @param int $keepLast Number of most-recent rows to keep per server.
     *
     * @return int Total number of rows deleted across all servers.
     */
    public function pruneAllServerHeartbeats(int $keepLast = 100): int
    {
        $sweeper = new KeySweeper($this->db, 'server_heartbeats', self::PRUNE_ALL_BATCH_SIZE);

        $totalDeleted = $sweeper->sweep(
            'id IN (SELECT id FROM (SELECT id,'
            . ' ROW_NUMBER() OVER (PARTITION BY server_id ORDER BY received_at DESC, id DESC)'
            . ' AS rn FROM server_heartbeats) AS ranked WHERE ranked.rn > :keep_last)',
            ['keep_last' => $keepLast],
        );

        if ($totalDeleted > 0) {
            $this->logger->info('HeartbeatHandler: heartbeat prune sweep complete', [
                'total_deleted' => $totalDeleted,
                'keep_last' => $keepLast,
            ]);
        }

        return $totalDeleted;
    }

    /**
     * Truthful rejection reason for a refused enrollment JWT
     * (hub-tunnel-039 / S-tunnel-023).
     *
     * Only a token that genuinely aged out reports `ENROLLMENT_TOKEN_EXPIRED`;
     * a forged signature, an unknown kid, or a malformed token report the
     * existing `ENROLLMENT_TOKEN_INVALID` — the same pair
     * {@see \Phlix\Hub\Http\Middleware\EnrollmentJwtMiddleware} already
     * speaks, so no new wire codes are minted. The granular
     * {@see EnrollmentJwtService::classifyEnrollmentJwt()} verdict is logged
     * server-side, which is what ends the "operators chase expiry when the
     * key is the problem" symptom: the log names the exact reason even though
     * the wire carries the two-string vocabulary.
     *
     * @param string|null $tokenKid The header kid, or null when no kid could
     *                              be parsed at all — there is nothing to
     *                              classify against, so the granular reason
     *                              is 'malformed' by construction.
     */
    private function enrollmentRejection(string $serverId, string $enrollmentJwt, ?string $tokenKid): string
    {
        $reason = $tokenKid === null
            ? 'malformed'
            : $this->jwtService->classifyEnrollmentJwt($enrollmentJwt, $tokenKid);
        $this->logger->warning('Enrollment JWT rejected at heartbeat', [
            'server_id' => $serverId,
            'reason'    => $reason,
        ]);

        return $reason === 'expired' ? 'ENROLLMENT_TOKEN_EXPIRED' : 'ENROLLMENT_TOKEN_INVALID';
    }
}
