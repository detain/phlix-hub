-- migration: 076_drop_redundant_library_shares_owner_index
--
-- phlix-hub-edge-034 (LOW). `library_shares` (009) shipped
-- INDEX idx_owner (owner_user_id) beside the bare-triple UNIQUE
-- uk_library_share (owner_user_id, collaborator_user_id, library_id), and
-- migration 064 replaced that UNIQUE with
-- uk_library_share_server_scoped (owner_user_id, collaborator_user_id,
-- server_id, library_id). The replacement's leading column IS owner_user_id,
-- so every owner-scoped read the surface issues — LibrarySharingHandler's
-- `ls.owner_user_id = :owner_id` listings, counts and grant checks — ranges
-- the 4-column unique's first span exactly as well as it ranges the standalone
-- key. The standalone key holds no ordering the unique key does not already
-- sort by, and it is a strict left prefix of it.
--
-- THE FK IS NOT STRANDED. MySQL requires an index whose leftmost column is
-- owner_user_id to support fk_ls_owner; the server-scoped UNIQUE satisfies
-- that requirement on its own, so dropping idx_owner leaves the constraint
-- backed. This is the same arithmetic 058 used when it dropped
-- idx_server_libraries_server_id beside UNIQUE (server_id, library_id).
--
-- WHAT IT COSTS TO KEEP: every grant, revoke and re-activation writes a row
-- whose owner_user_id is a 36-byte CHAR(36), and InnoDB maintains the
-- secondary copy of it plus its PK pointer for a read plan the unique key
-- already serves. Shares are written on every collaborator add and on every
-- cascade delete of a user (ON DELETE CASCADE), so the tax rides the busiest
-- sharing paths and buys zero.
--
-- WHAT THIS FILE MUST NOT TOUCH: idx_collaborator (collaborator_user_id).
-- collaborator_user_id is the UNIQUE's SECOND column, so no prefix of
-- uk_library_share_server_scoped orders it — the "shared with me" listing
-- genuinely needs its own key, and 064's header says so. The probe below is
-- pinned to the single-column shape 'owner_user_id', which is structurally
-- incapable of matching idx_collaborator's shape, and NON_UNIQUE = 1 keeps it
-- from ever aiming at a UNIQUE or at PRIMARY (id).
-- tests/Unit/Migrations/DropRedundantSecondaryIndexesMigrationTest.php pins
-- that distinction, and MigrationFileTest's end-state census is what fails if a
-- later edit retires the wrong name.
--
-- WHY A NEW FILE: 009 and 064 are applied and frozen by 041's checksum law,
-- so the correction is forward-only. Replay-safe in both directions via the
-- 054/058 shape probe (never a name probe): a non-unique index whose sole
-- column is owner_user_id, under any name -> DROP INDEX under its real name;
-- already gone (fresh installs land here after the first pass, and every
-- checksum re-apply after that) -> `SELECT 0` no-op. InnoDB DROP INDEX is
-- INPLACE/metadata-only on MySQL 8, so the statement does not rebuild a table
-- that carries live grants.

SET @phlix_ls_owner_redundant = (
    SELECT MIN(INDEX_NAME)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'library_shares'
    AND NON_UNIQUE = 1
    GROUP BY INDEX_NAME
    HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'owner_user_id'
    LIMIT 1
);

SET @phlix_ls_owner_sql = IF(
    @phlix_ls_owner_redundant IS NULL,
    'SELECT 0',
    CONCAT('ALTER TABLE library_shares DROP INDEX `', @phlix_ls_owner_redundant, '`')
);

PREPARE stmt FROM @phlix_ls_owner_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
