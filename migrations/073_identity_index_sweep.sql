-- migration: 073_identity_index_sweep
--
-- hub-identity-012 (DBA lens). TokenSessionRepository::pruneRevokedSessions()
-- runs on the maintenance worker's job list (IdleReaper::dbMaintenanceJobs)
-- and every tick asks KeySweeper phase 1:
--
--     SELECT id FROM auth_token_sessions
--     WHERE status = 'revoked' AND revoked_at < NOW() - INTERVAL 7776000 SECOND
--     ORDER BY id LIMIT 1000
--
-- The table's keys all lead elsewhere:
--
--     idx_ats_user_status      (user_id, status)              -- status is the
--         SECOND part, unreachable as a range start without the user_id
--         equality the sweep does not carry
--     idx_ats_user_status_last (user_id, status, last_used_at) -- same lead
--         problem; 061 built it for the device picker, not for this sweep
--     PRIMARY                  (id)                           -- the ORDER BY
--         id home, but only as a filter-everything walk
--
-- (055's standalone idx_ats_user is gone — 068 retired it.) So the tick either
-- full-scans the table or walks the PK and applies the status/revoked_at filter
-- per row AFTER the read — priced against total session history, not against
-- the expired tail. The history is not small by construction: the sweep only
-- deletes beyond a 90-day horizon in bounded batches, so every sign-out inside
-- the horizon still sits in the table with status = 'revoked', and a hub whose
-- devices churn carries all of it.
--
--     INDEX idx_ats_status_revoked (status, revoked_at)
--
-- WHY THIS COLUMN ORDER: `status` is an EQUALITY in every sweep-shaped
-- predicate on this table, so it belongs in the leading part — ENUM
-- ('active','revoked') makes that a two-region key — and `revoked_at` then
-- ranges INSIDE the revoked region. The cutoff is a strict `<`, so the range
-- is contiguous and short: the sweep reads the expired revoked rows and
-- nothing else. NULL revoked_at sorts at the region's front and can never
-- satisfy the cutoff, matching the law that an unstamped row is never
-- collected by claim. The ORDER BY id survivors-sort stays a sort, but over at
-- most one batch of matched rows instead of over history, and the phase-2
-- DELETE stays PK-keyed exactly as SH-053 shaped it.
--
-- THE PER-USER KEYS STAY. idx_ats_user_status and idx_ats_user_status_last are
-- the device-listing and picker homes (061's filesort cure); any redundancy
-- between them and this key is a dedicated cleanup migration of its own — the
-- 054 / 058 / 068 idiom — never a side effect of adding one.
--
-- ONLINE DDL: ADD INDEX on InnoDB (MySQL 8) is INPLACE with concurrent DML
-- permitted, so the apply does not stall live session writes. Under the README
-- least-privilege grant set (SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER,
-- INDEX, REFERENCES — no DROP, no SUPER) the ALTER rides ALTER plus INDEX, and
-- the information_schema.STATISTICS probe needs only the table-level
-- visibility those grants already confer.
--
-- THE GUARD (057 / 061 / 069 / 070 idiom): present under any name with exactly
-- this two-column shape -> `SELECT 0` no-op (covers every checksum re-apply and
-- every healthy boot); missing -> ADD INDEX. The shape probe compares the
-- alphabetically sorted column concatenation, so 055's idx_ats_user_status
-- concatenates to 'status,user_id' and must NOT satisfy the
-- 'revoked_at,status' probe — that key cannot open the sweep's range. Plain DDL
-- otherwise (AGENTS law: never IF [NOT] EXISTS on an index).

SET @phlix_ats_sweep_index = (
    SELECT COUNT(*) FROM (
        SELECT INDEX_NAME
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'auth_token_sessions'
        GROUP BY INDEX_NAME
        HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'revoked_at,status'
    ) phlix_ats_index_shapes
);

SET @phlix_ats_sweep_sql = IF(
    @phlix_ats_sweep_index > 0,
    'SELECT 0',
    'ALTER TABLE auth_token_sessions ADD INDEX idx_ats_status_revoked (status, revoked_at)'
);

PREPARE stmt FROM @phlix_ats_sweep_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
