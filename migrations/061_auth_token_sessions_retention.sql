-- migration: 061_auth_token_sessions_retention
--
-- Findings phlix-hub-identity-004 + phlix-hub-identity-018. Two limbs, one
-- file, because both limbs describe the SAME rows of the SAME table: the
-- revoked history that never leaves, and the listing query that must sort
-- around it.
--
-- LIMB 1 — RETENTION (identity-004, medium). `auth_token_sessions` rows are
-- stamped `status = 'revoked'` with a `revoked_at` by the family store
-- (logout, per-device revoke, reuse-kill arm) and NOTHING ever collects
-- them. The D1a design keeps revoked rows deliberately: the live
-- `idx_ats_user_status` listing and the family-isolation reads treat
-- `revoked` as an end state that must remain queryable, and the
-- refresh-grant ledger cascade-keys on the session row. But "kept for the
-- live story" is not "kept forever": nine years after the last revoke the
-- row carries no decision value — the access token it governed died with
-- its TTL and the refresh grant beneath it has its own retention sweep
-- (`TokenSessionRepository::pruneExpired()`). This statement collects that
-- dead tail ONCE at apply, deleting exactly the rows the periodic sweep
-- describes: `status = 'revoked'` AND `revoked_at` older than 90 days on
-- the DATABASE clock. It is idempotent (a second run deletes nothing new),
-- so every replay posture is safe, and it is the deploy-time counterpart of
-- `TokenSessionRepository::pruneRevokedSessions()` — the same predicate the
-- maintenance worker re-runs on its timer for every later row. NULL
-- `revoked_at` never matches (no stamp, no claim to retire), so the sweep
-- can never collect a row whose end-time is unknown. FK: `auth_refresh_grants`
-- cascade-deletes with its session row, and a grant under a revoked session
-- is already dead to the adjudicator (`findGrant` reports `sessionStatus`
-- 'revoked' and the caller refuses), so no live decision loses its evidence.
--
-- LIMB 2 — FILESORT INDEX (identity-018, low). The device picker's read is
--
--     WHERE user_id = ? AND status = 'active' ORDER BY last_used_at DESC
--
-- and 055 shipped only `idx_ats_user (user_id)` and `idx_ats_user_status
-- (user_id, status)`. Either can find the qualifying rows, but neither
-- carries `last_used_at`, so MySQL sorts the user's whole active set on
-- every call. A revoked-heavy user is exactly the case limb 1 shrinks, yet
-- rows younger than the retention window still sort — and the LIMIT 200
-- ceiling cannot stop the sort because the ORDER BY must run before the
-- row-count cut. The composite below serves the equality pair and hands the
-- storage engine the rows already in `last_used_at` order (an InnoDB
-- secondary index sorts DESC as cheaply as ASC — a backward index scan),
-- turning the picker's read into an ordered range probe.
--
-- ONLINE DDL: ADD INDEX on InnoDB (MySQL 8) is INPLACE with concurrent DML
-- permitted. Under the README least-privilege grant set the ALTER rides
-- `ALTER` and the information_schema.STATISTICS probe needs only the
-- table-level visibility those grants already confer.
--
-- THE GUARD (057 idiom): present under any name with exactly this
-- three-column shape -> `SELECT 0` no-op; missing -> ADD INDEX. The shape
-- probe compares the alphabetically sorted column concatenation, so 055's
-- `idx_ats_user_status` concatenates to 'status,user_id' and must NOT
-- satisfy the 'last_used_at,status,user_id' probe — that index cannot order
-- the listing. Plain DDL otherwise (AGENTS law: never IF [NOT] EXISTS on an
-- index).

DELETE FROM auth_token_sessions
WHERE status = 'revoked'
AND revoked_at < NOW() - INTERVAL 90 DAY;

SET @phlix_ats_retention_index = (
    SELECT COUNT(*) FROM (
        SELECT INDEX_NAME
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'auth_token_sessions'
        GROUP BY INDEX_NAME
        HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'last_used_at,status,user_id'
    ) phlix_ats_index_shapes
);

SET @phlix_ats_retention_sql = IF(
    @phlix_ats_retention_index > 0,
    'SELECT 0',
    'ALTER TABLE auth_token_sessions ADD INDEX idx_ats_user_status_last (user_id, status, last_used_at)'
);

PREPARE stmt FROM @phlix_ats_retention_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
