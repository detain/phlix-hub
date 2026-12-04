-- migration: 067_requests_arr_dedup
-- edge-018 cure: approval idempotency facts on the requests row.
--
-- approveRequest() claimed the row (pending -> approved), dialed the arr
-- backend's add endpoint, and — on any Throwable — reverted the row to
-- 'pending'. When the throw was a transport death AFTER the add had already
-- reached Sonarr/Radarr (cURL timeout, aborted coroutine), the backend now
-- holds a copy the hub forgot: the next admin click re-issued the add, and
-- the title was imported twice. There was no persisted arr item id anywhere
-- to recognize a landed add, and no state between 'pending' and 'approved'
-- to bank an answer the hub could not read.
--
-- Two facts close the pair:
--
--   * arr_item_id — the backend's own id for the created item, returned in
--     the add response body, persisted while the row is still 'approved'.
--     An approval that finds it set returns Applied WITHOUT dialing add
--     again: the dedup key makes a re-click a no-op on real rows.
--   * status 'unknown' — the banked transport-uncertain state. An add whose
--     fate the hub cannot read is neither 'failed' (revert invites the
--     duplicate) nor silently 'approved' (the row would flow through the
--     availability sweep as if answered). 'unknown' freezes the row for
--     operator inspection: it re-approves to nothing (status != 'pending'),
--     and the sweep and markAvailable arms are keyed on 'approved' so they
--     skip it by construction.
--
-- The enum widening lists ALL FIVE states explicitly: MODIFY COLUMN replaces
-- the domain wholesale, so the original four values from 011_media_requests
-- are restated verbatim before the addition — a restate-that-drops would
-- truncate live rows.
--
-- Replay-safe per the 036/051/056/066 guard idiom: a COLUMNS presence probe
-- for the column, a COLUMNS COLUMN_TYPE probe for the enum domain (absent
-- 'unknown' => fresh apply restates the domain; present => replay is a
-- no-op). Present objects skip, fresh applies run verbatim. Plain DDL
-- otherwise (AGENTS law: never IF [NOT] EXISTS on columns).
--
-- @copyright 2026 Joe Huss <detain@interserver.net>
-- @license   MPL-2.0

SET @phlix_guard_requests_arr_item = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
       WHERE TABLE_SCHEMA = DATABASE()
         AND TABLE_NAME = 'requests'
         AND COLUMN_NAME = 'arr_item_id') = 0,
    'ALTER TABLE requests ADD COLUMN arr_item_id INT UNSIGNED NULL',
    'SELECT 0');
PREPARE phlix_guard FROM @phlix_guard_requests_arr_item;
EXECUTE phlix_guard;
DEALLOCATE PREPARE phlix_guard;

SET @phlix_guard_requests_status_unknown = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
       WHERE TABLE_SCHEMA = DATABASE()
         AND TABLE_NAME = 'requests'
         AND COLUMN_NAME = 'status'
         AND COLUMN_TYPE LIKE '%unknown%') = 0,
    'ALTER TABLE requests MODIFY COLUMN status ENUM(''pending'',''approved'',''available'',''rejected'',''unknown'') NOT NULL DEFAULT ''pending''',
    'SELECT 0');
PREPARE phlix_guard_status FROM @phlix_guard_requests_status_unknown;
EXECUTE phlix_guard_status;
DEALLOCATE PREPARE phlix_guard_status;
