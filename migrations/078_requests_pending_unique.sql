-- migration: 078_requests_pending_unique
--
-- phlix-hub-edge-037 (MEDIUM). The M-HUB-23 dedup probe
-- (RequestManager::findPendingDuplicate) is a check-then-act: two concurrent
-- submits of the SAME target by the SAME member can both miss the probe and
-- both INSERT, landing twin `pending` rows for one request. The probe's own
-- docblock admitted the door was open ("no UNIQUE index on the queue") and
-- bounded the blast radius to the per-member time-window limiter. This
-- migration closes the door at the database.
--
-- WHY NOT A PLAIN UNIQUE OVER THE TUPLE: the occupancy the application
-- manages is PENDING-ONLY. An approved, available or rejected row for the
-- same (user, type, tmdb, season, episode) tuple is a legitimate fact - a
-- member may re-request after release - so a UNIQUE over the bare tuple
-- would refuse the next honest request forever. MySQL has no partial index,
-- so the pending-only law is materialised the way 059 materialised its
-- NULLable-unique law: in a generated column.
--
--   pending_dedup_key VARCHAR(127) GENERATED ALWAYS AS
--       (IF(status = 'pending', CONCAT(user_id, ':', type, ':', tmdb_id,
--            ':', COALESCE(season, -2147483648),
--            ':', COALESCE(episode, -2147483648)), NULL)) VIRTUAL
--
-- with UNIQUE KEY uk_requests_pending_dedup over it. Non-pending rows
-- compute NULL and share it freely (MySQL unique semantics admit multiple
-- NULLs - the same law 059 exploited for unallocated subdomains); pending
-- rows compute the tuple string and collide as error 1062 naming
-- uk_requests_pending_dedup. The COALESCE sentinel is the probe's OWN
-- sentinel, character for character (RequestManager::findPendingDuplicate):
-- NULL season/episode must render exactly like each other or the constraint
-- and the probe disagree about what a duplicate is. The sentinel's
-- documented weakness carries over unchanged - a member literally requesting
-- season -2147483648 collides with the NULL arm; the failure mode is a
-- suppressed duplicate, never data loss. VIRTUAL, not STORED: InnoDB
-- indexes virtual generated columns natively, and the key stays
-- derived-by-construction - it cannot drift from `status`.
--
-- THE RETIREMENT ARM (runs first, unconditionally): the race this closes is
-- documented, so live databases can ALREADY carry pending twins, and CREATE
-- UNIQUE over them would die 1062 and abort the whole hub chain
-- (MigrationRunner law: a 1062 inside a migration is a real failure,
-- deliberately never replayed). 059 refused to auto-pick winners because its
-- twins were two DIFFERENT facts reaching one public hostname; these twins
-- are one fact written twice - the younger row exists only because the probe
-- lost - so the migration retires them itself: every pending row with a
-- STRICTLY EARLIER pending twin (ordered by created_at, then id) is flipped
-- to 'rejected' with a reason naming this file, keeping the oldest row that
-- the application would have echoed back. UPDATE, not DELETE: the retired
-- twin stays visible in the admin queue as the audit fact it is. The leg is
-- a self-join with no guard: with no twins it matches nothing, so it is
-- replay-safe by construction.
--
-- THE GUARD (059/064/067/070 family, shape-not-name): COLUMNS is probed for
-- the generated column and STATISTICS for a UNIQUE over exactly
-- {pending_dedup_key}. Fresh apply: ONE atomic ALTER adds column and key
-- together - no window where the key lands over rows the retirement arm has
-- not yet retired, and no window where the column stands unindexed for a
-- racing twin. Replay / healthy boot: SELECT 0. Hand-patched column-present
-- key-missing state: the key alone is added. Plain DDL otherwise (AGENTS
-- law: never IF [NOT] EXISTS on a column or key).
--
-- The application half lands in the same change: createRequest() catches the
-- 1062 naming this key, re-reads the winner through the probe, and surfaces
-- it so the controller answers the loser with the SAME 200 echo frame the
-- pre-probe path gives - advisory response, no twin, no second notification.

SET @phlix_guard_requests_pending_col = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'requests'
    AND COLUMN_NAME = 'pending_dedup_key'
);

SET @phlix_guard_requests_pending_uk = (
    SELECT COUNT(*) FROM (
        SELECT INDEX_NAME
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'requests'
        AND NON_UNIQUE = 0
        GROUP BY INDEX_NAME
        HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'pending_dedup_key'
    ) phlix_requests_pending_uk_shapes
);

UPDATE requests a
JOIN requests b
  ON  b.user_id = a.user_id
  AND b.type = a.type
  AND b.tmdb_id = a.tmdb_id
  AND COALESCE(b.season, -2147483648) = COALESCE(a.season, -2147483648)
  AND COALESCE(b.episode, -2147483648) = COALESCE(a.episode, -2147483648)
  AND (b.created_at < a.created_at OR (b.created_at = a.created_at AND b.id < a.id))
SET a.status = 'rejected',
    a.rejection_reason = 'pending duplicate retired by migration 078 (oldest kept)'
WHERE a.status = 'pending'
  AND b.status = 'pending';

SET @phlix_guard_requests_pending_sql = IF(
    @phlix_guard_requests_pending_col = 0,
    'ALTER TABLE requests ADD COLUMN pending_dedup_key VARCHAR(127) GENERATED ALWAYS AS (IF(status = ''pending'', CONCAT(user_id, '':'', type, '':'', tmdb_id, '':'', COALESCE(season, -2147483648), '':'', COALESCE(episode, -2147483648)), NULL)) VIRTUAL, ADD UNIQUE KEY uk_requests_pending_dedup (pending_dedup_key)',
    IF(@phlix_guard_requests_pending_uk = 0,
       'ALTER TABLE requests ADD UNIQUE KEY uk_requests_pending_dedup (pending_dedup_key)',
       'SELECT 0')
);

PREPARE phlix_guard_requests_pending FROM @phlix_guard_requests_pending_sql;
EXECUTE phlix_guard_requests_pending;
DEALLOCATE PREPARE phlix_guard_requests_pending;
