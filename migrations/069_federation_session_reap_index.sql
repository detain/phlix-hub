-- migration: 069_federation_session_reap_index
--
-- hub-tunnel-017 (DBA lens). FederationSessionManager::reapDeadSessions() runs
-- on a 60-second timer (HubServicesProvider arms it) and every tick asks:
--
--     WHERE alive = 1 AND last_heartbeat_at < DATE_SUB(NOW(), INTERVAL 60 SECOND)
--
-- 028_federation gave federation_sessions two indexes and neither leads that
-- predicate:
--
--     idx_peer_alive     (peer_id, alive)    -- alive is the SECOND part, so it is
--                                             unreachable as a range start without
--                                             a peer_id equality the sweep does
--                                             not carry
--     idx_last_heartbeat (last_heartbeat_at) -- ranges the timestamp, but every
--                                             DEAD-but-unpruned row sits in that
--                                             same key region ahead of the cutoff
--
-- So the tick either walks the whole heartbeat index or full-scans the table, and
-- the alive = 1 filter is applied per row AFTER the read. The dead backlog is not
-- empty by construction: reapDeadSessions() only MARKS rows dead (alive = 0) and
-- their removal is owned by ServerReaper::sweepDeadFederationSessions(), which
-- deletes beyond a DAY window in bounded batches. Between the two legs, a hub
-- whose federation peers have flapped for a week carries a week of rows whose
-- last_heartbeat_at is already past the reap cutoff — precisely the rows the sweep
-- must skip, and the only column saying they are dead is one it cannot range on.
-- The liveness sweep therefore priced itself against total history instead of
-- against the handful of links actually alive.
--
--     INDEX idx_federation_sessions_alive_heartbeat (alive, last_heartbeat_at)
--
-- WHY THIS COLUMN ORDER: `alive` is an EQUALITY in every reap-shaped predicate on
-- this table (= 1 for the liveness sweep, = 0 for the retention sweep), so it
-- belongs in the leading part; that confines the read to one of two small regions
-- of the B-tree, and `last_heartbeat_at` then ranges INSIDE the chosen region. The
-- cutoff is a strict `<`, so the range is contiguous and short — the sweep reads
-- the stale-live rows and nothing else. The same key serves the retention leg's
-- `alive = 0 AND last_heartbeat_at < ... ORDER BY last_heartbeat_at` with no
-- filesort, so one index pays for both timer arms.
--
-- idx_last_heartbeat STAYS. It is the only key that can range last_heartbeat_at
-- when a predicate carries no alive equality at all, and retiring a redundant
-- index is a dedicated cleanup migration of its own — the 054 / 058 idiom — never
-- a side effect of adding one.
--
-- ONLINE DDL: ADD INDEX on InnoDB (MySQL 8) is INPLACE with concurrent DML
-- permitted, so the apply does not stall live federation heartbeat writes. Under
-- the README least-privilege grant set (SELECT, INSERT, UPDATE, DELETE, CREATE,
-- ALTER, INDEX, REFERENCES — no DROP, no SUPER) the ALTER rides ALTER plus INDEX,
-- and the information_schema.STATISTICS probe needs only the table-level
-- visibility those grants already confer.
--
-- THE GUARD (057 / 061 idiom): present under any name with exactly this
-- two-column shape -> `SELECT 0` no-op (covers every checksum re-apply and every
-- healthy boot); missing -> ADD INDEX. The shape probe compares the alphabetically
-- sorted column concatenation, so 028's `idx_peer_alive` concatenates to
-- 'alive,peer_id' and must NOT satisfy the 'alive,last_heartbeat_at' probe — that
-- index cannot range the sweep. Plain DDL otherwise (AGENTS law: never
-- IF [NOT] EXISTS on an index).

SET @phlix_fs_reap_index = (
    SELECT COUNT(*) FROM (
        SELECT INDEX_NAME
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'federation_sessions'
        GROUP BY INDEX_NAME
        HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'alive,last_heartbeat_at'
    ) phlix_fs_index_shapes
);

SET @phlix_fs_reap_sql = IF(
    @phlix_fs_reap_index > 0,
    'SELECT 0',
    'ALTER TABLE federation_sessions ADD INDEX idx_federation_sessions_alive_heartbeat (alive, last_heartbeat_at)'
);

PREPARE stmt FROM @phlix_fs_reap_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
