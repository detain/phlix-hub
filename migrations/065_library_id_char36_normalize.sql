-- migration: 065_library_id_char36_normalize
--
-- phlix-hub-tunnel-033 (LOW). The hub's library identity is a 36-character
-- server-side UUID, but the column storing it was typed two different ways
-- in two different eras:
--
--   shared_libraries.library_id   (003)  CHAR(36) NOT NULL
--   server_libraries.library_id   (031)  CHAR(36) NOT NULL
--   library_shares.library_id     (009)  VARCHAR(255) NOT NULL
--   invite_links.library_id       (010)  VARCHAR(255) NULL
--
-- Every cross-table equality — redeeming an invite link against a share
-- tuple, joining a grant onto the library inventory — rides MySQL's implicit
-- coercion between a VARCHAR and a CHAR witness of the same value. It works
-- today and it is invisible engineering: a future ALTER, a collation
-- migration, or an index-key change on one side silently moves the join cost
-- surface on the other. The fix makes the declared type match the domain:
-- CHAR(36) everywhere, each column keeping its own nullability.
--
-- THE NULLABILITY IS THE CONVENTION, NOT AN ACCIDENT:
--
--   * library_shares.library_id stays NOT NULL. The all-libraries grant
--     stores the empty-string sentinel '' there — tunnel-001 history: 009
--     declared the column NOT NULL, so '' was chosen over NULL, and 064 made
--     '' occupy its own server-scoped UNIQUE tuple. CHAR(36) holds a
--     zero-length value exactly as VARCHAR did: '' round-trips unchanged,
--     because MySQL reads CHAR values with trailing padding stripped.
--   * invite_links.library_id stays NULL. The creator stores NULL for an
--     all-libraries invitation and the redemption path maps NULL to ''
--     before calling shareLibrary. The two sentinel forms are deliberate and
--     stay deliberately distinct: NULL means "no library picked", '' means
--     "all libraries granted". This migration normalizes WIDTH only; the
--     sentinel split is documented, not unified.
--   * shared_libraries and server_libraries hold real UUIDs only and are
--     already CHAR(36) NOT NULL by birth. Their arms below are the family's
--     repair-on-divergence guarantee: a no-op zero-row SELECT on every
--     healthy chain, and a re-normalization if a hand-patched database
--     drifted the column away from its declared shape.
--
-- WHY THE MODIFY IS SAFE ALONGSIDE 064: the server-scoped UNIQUE
-- uk_library_share_server_scoped has library_id as a member. Narrowing a
-- member from VARCHAR(255) to CHAR(36) keeps the key valid — a 36-character
-- utf8mb4 column is 144 bytes, four members together 576, far under InnoDB's
-- 3072-byte composite-key ceiling — and InnoDB rebuilds the index in place
-- as part of the ALTER. No index statement rides along; the key shape is
-- untouched.
--
-- THE GUARD (049/059/064 replay-safe family). Steady state is "recorded +
-- checksum matches -> never executed again", but a repair re-run after a
-- checksum divergence must not die on already-normalized chains, and a
-- narrow-away must never silently truncate data. Per table the shape of the
-- column is probed in information_schema.COLUMNS — DATA_TYPE char with
-- CHARACTER_MAXIMUM_LENGTH 36, shape-not-name. Outcomes:
--
--   a. healthy chain — every pass after the first, and chains whose tables
--      were always CHAR(36) — lands on the no-op zero-row SELECT,
--   b. column off-shape and no stored value wider than 36 characters: one
--      plain MODIFY with the nullability restated verbatim,
--   c. column off-shape and some stored value wider than 36 characters: the
--      prepared-never-executed guard fires first — an unknown-column error
--      naming the table, the column and the remedy. An operator-described
--      failure, never a 1406 truncation gamble and never a silent
--      winner-pick.
--
-- The width scan rides the same conditional as 049's duplicate scan: it runs
-- only when the constraint is not already proven by the shape probe, so
-- steady-state replays never touch row data at all. Nothing in this file
-- removes a table, a column, an index or a key, and nothing rewrites rows.

-- ---------------------------------------------------------------------------
-- library_shares.library_id -> CHAR(36) NOT NULL  ('' all-libraries sentinel)
-- ---------------------------------------------------------------------------

SET @phlix_ls_id36 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'library_shares'
    AND COLUMN_NAME = 'library_id'
    AND DATA_TYPE = 'char'
    AND CHARACTER_MAXIMUM_LENGTH = 36
);

SET @phlix_ls_id_wide = IF(
    @phlix_ls_id36 > 0,
    0,
    (
        SELECT EXISTS (
            SELECT 1 FROM library_shares
            WHERE CHAR_LENGTH(library_id) > 36
        )
    )
);

SET @phlix_ls_id_guard_sql = IF(
    @phlix_ls_id_wide = 1,
    'SELECT `library_shares: library_id values wider than 36 chars - investigate rows`',
    'SELECT 0'
);

PREPARE stmt FROM @phlix_ls_id_guard_sql;

SET @phlix_ls_id_sql = IF(
    @phlix_ls_id36 > 0,
    'SELECT 0',
    'ALTER TABLE library_shares MODIFY COLUMN library_id CHAR(36) NOT NULL'
);

PREPARE stmt FROM @phlix_ls_id_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- invite_links.library_id -> CHAR(36) NULL  (NULL = no library picked)
-- ---------------------------------------------------------------------------

SET @phlix_il_id36 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'invite_links'
    AND COLUMN_NAME = 'library_id'
    AND DATA_TYPE = 'char'
    AND CHARACTER_MAXIMUM_LENGTH = 36
);

SET @phlix_il_id_wide = IF(
    @phlix_il_id36 > 0,
    0,
    (
        SELECT EXISTS (
            SELECT 1 FROM invite_links
            WHERE CHAR_LENGTH(library_id) > 36
        )
    )
);

SET @phlix_il_id_guard_sql = IF(
    @phlix_il_id_wide = 1,
    'SELECT `invite_links: library_id values wider than 36 chars - investigate rows`',
    'SELECT 0'
);

PREPARE stmt FROM @phlix_il_id_guard_sql;

SET @phlix_il_id_sql = IF(
    @phlix_il_id36 > 0,
    'SELECT 0',
    'ALTER TABLE invite_links MODIFY COLUMN library_id CHAR(36) NULL'
);

PREPARE stmt FROM @phlix_il_id_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- shared_libraries.library_id — CHAR(36) NOT NULL by birth; repair arm only
--
-- RETIRED PURPOSE (hub-tunnel-052, migration 071): `shared_libraries` is the
-- grant table the hub outgrew — 009/031 carry the sharing surface src/
-- actually serves, and src/ holds zero references to this one. 071 retires
-- the table at the end of the chain, so this arm's job shrinks to one replay
-- window: it still has work on any database whose 071 leg has not run yet.
-- The arm stays in place rather than being edited out because 041 froze this
-- file's checksum and a full-line comment is invisible to that hash.
--
-- WHY IT IS SAFE — AND WHAT THAT SAFETY DEPENDS ON: on a healthy chain this
-- arm never executes again after 071, not because it could survive the drop
-- but because the runner compares the file's recorded checksum, sees a
-- match, and skips it without executing. The arm is NOT replay-safe on a
-- post-071 database: the width scan below names the table in a STATIC
-- subquery, and MySQL resolves table names when it prepares a statement —
-- IF() picks a branch at run time but cannot defer that resolution — so a
-- genuine edit that diverges the checksum and triggers the documented
-- re-apply would die at the scan with 1146, on either branch — eager
-- prepare-time resolution is longstanding MySQL behavior, proven on a live
-- server on 9.7.4 and unchanged on the 8.0.x deploy family. The shape probe
-- above is the only part that reads through the missing table cleanly:
-- information_schema answers a COUNT(*) of zero, and there is no name to
-- resolve. The repair statement below defers resolution to PREPARE time
-- through the prepared family, but that only moves the failure — with the
-- table gone the probe is 0, so the ALTER string is the arm chosen and its
-- PREPARE would 1146 too. Nothing in this arm survives a post-071 replay.
-- Therefore: if this file ever needs a genuine edit after 071, first give
-- the arm the TABLES probe 071 uses, so a missing table lands every SET on
-- its no-op, and route the width scan through the prepared family like the
-- ALTER already is; until then, keep the file checksum-stable and the dead
-- arm stays what it is now — text the chain never runs.
-- ---------------------------------------------------------------------------

SET @phlix_sl_id36 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'shared_libraries'
    AND COLUMN_NAME = 'library_id'
    AND DATA_TYPE = 'char'
    AND CHARACTER_MAXIMUM_LENGTH = 36
);

SET @phlix_sl_id_wide = IF(
    @phlix_sl_id36 > 0,
    0,
    (
        SELECT EXISTS (
            SELECT 1 FROM shared_libraries
            WHERE CHAR_LENGTH(library_id) > 36
        )
    )
);

SET @phlix_sl_id_guard_sql = IF(
    @phlix_sl_id_wide = 1,
    'SELECT `shared_libraries: library_id values wider than 36 chars - investigate rows`',
    'SELECT 0'
);

PREPARE stmt FROM @phlix_sl_id_guard_sql;

SET @phlix_sl_id_sql = IF(
    @phlix_sl_id36 > 0,
    'SELECT 0',
    'ALTER TABLE shared_libraries MODIFY COLUMN library_id CHAR(36) NOT NULL'
);

PREPARE stmt FROM @phlix_sl_id_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- server_libraries.library_id — CHAR(36) NOT NULL by birth; repair arm only
-- ---------------------------------------------------------------------------

SET @phlix_sv_id36 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'server_libraries'
    AND COLUMN_NAME = 'library_id'
    AND DATA_TYPE = 'char'
    AND CHARACTER_MAXIMUM_LENGTH = 36
);

SET @phlix_sv_id_wide = IF(
    @phlix_sv_id36 > 0,
    0,
    (
        SELECT EXISTS (
            SELECT 1 FROM server_libraries
            WHERE CHAR_LENGTH(library_id) > 36
        )
    )
);

SET @phlix_sv_id_guard_sql = IF(
    @phlix_sv_id_wide = 1,
    'SELECT `server_libraries: library_id values wider than 36 chars - investigate rows`',
    'SELECT 0'
);

PREPARE stmt FROM @phlix_sv_id_guard_sql;

SET @phlix_sv_id_sql = IF(
    @phlix_sv_id36 > 0,
    'SELECT 0',
    'ALTER TABLE server_libraries MODIFY COLUMN library_id CHAR(36) NOT NULL'
);

PREPARE stmt FROM @phlix_sv_id_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
