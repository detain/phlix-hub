-- migration: 077_drop_redundant_audit_session_index
--
-- phlix-hub-edge-035 (LOW). `audit_logs` (029) carries
-- INDEX idx_session_id (session_id) on a VARCHAR(255) NULL column — a
-- secondary key whose widest possible entry is ~1020 bytes plus the 36-byte
-- PK pointer. No reader in the repository ever asks for it:
-- AuditLogRepository::find() assembles its WHERE clause ONLY from the closed
-- FILTER_FRAGMENTS allow-list (event, user_id, resource, action, success,
-- created_at range), session_id appears in that class exactly twice — the
-- INSERT column list and the SELECT projection — and the retention sweep
-- deletes on created_at. Every audit INSERT therefore maintains a fat index
-- nothing can use.
--
-- THE COLUMN STAYS. session_id is a provenance fact: AuditLogger records the
-- session a mutation rode, and the row map hands it back to the admin audit
-- UI. This file removes the write tax, never the data — a forensic question
-- about which session performed an action must stay answerable from the row.
-- That is the same line 072 drew when it dropped dead columns it could prove
-- unreadable: this one cannot, so only the index goes.
--
-- WHY IT IS SAFE TO DROP WHILE THE COLUMN LIVES: an index drop takes no data
-- with it, and no plan in src/ depends on this key — the filters that do
-- exist ride idx_event, idx_user_id and idx_created_at, none of which this
-- file can touch (see the probe below).
--
-- WHY A NEW FILE: 029 is applied and frozen by 041's checksum law, so the
-- correction is forward-only. Replay-safe in both directions via the
-- 054/058 shape probe (never a name probe): a non-unique index whose sole
-- column is session_id, under any name -> DROP INDEX under its real name;
-- already gone (fresh installs land here after the first pass, and every
-- checksum re-apply after that) -> `SELECT 0` no-op. The shape string pins
-- ONE column, so the composite-free audit keys on event, user_id and
-- created_at cannot answer to it, and NON_UNIQUE = 1 keeps PRIMARY out of
-- reach. InnoDB DROP INDEX is INPLACE/metadata-only on MySQL 8, so a table
-- that only ever grows does not get rebuilt to shed the key.

SET @phlix_al_session_redundant = (
    SELECT MIN(INDEX_NAME)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'audit_logs'
    AND NON_UNIQUE = 1
    GROUP BY INDEX_NAME
    HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'session_id'
    LIMIT 1
);

SET @phlix_al_session_sql = IF(
    @phlix_al_session_redundant IS NULL,
    'SELECT 0',
    CONCAT('ALTER TABLE audit_logs DROP INDEX `', @phlix_al_session_redundant, '`')
);

PREPARE stmt FROM @phlix_al_session_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
