-- migration: 071_drop_shared_libraries
--
-- hub-tunnel-052 (DBA lens). `shared_libraries` was the hub's first attempt at
-- a sharing grant: 003 created it, while library_shares (009) plus
-- server_libraries (031) is the surface the hub actually serves. src/ carries
-- ZERO references to `shared_libraries` — no handler, no DTO, no query reads or
-- writes it — yet every fresh install still creates the table and 065 still
-- carries a repair arm normalising its library_id column. Dead weight that
-- earns DDL on every live chain.
--
-- WHY A NEW FILE RATHER THAN DELETING 003: migrations already applied elsewhere
-- are immutable under the checksum re-apply law (041) — editing 003 would
-- diverge every healthy database's recorded checksum. 003's text stays as
-- authored history; this file is the correction. A fresh install replays 003
-- and then lands here, so the END state of the chain carries no
-- `shared_libraries` — which is all "fresh installs no longer carry the table"
-- can mean for a chain that cannot be rewritten.
--
-- THE GUARD (054/058 replay-safe family, with a TABLES probe in place of the
-- STATISTICS one): table present -> remove it; table already gone -> `SELECT 0`
-- no-op. Every apply after the first, and every checksum re-apply of this file,
-- reads the probe, sees nothing, and executes a no-op. The DDL itself stays
-- plain — AGENTS law: never IF [NOT] EXISTS on a column, an index or a key.
--
-- WHAT THE DROP ORPHANS: nothing. No other migration declares a foreign key
-- referencing this table, so no constraint on a surviving table changes. Its
-- own three child-side keys leave with it — fk_shared_libraries_owner,
-- fk_shared_libraries_grantee and fk_shared_libraries_server — which is why
-- they disappear from the constraint inventory the chain produces after 071.
--
-- PRIVILEGE: this is the first migration in the chain that removes a TABLE.
-- Index drops ride ALTER — measured on MySQL 8.0.46 with a user holding no DROP
-- grant, see the README least-privilege note — but removing a table needs the
-- DROP privilege itself. The README grant recipe, the README backup-restore
-- recipe and scripts/install.sh gained DROP alongside this file; a hub user
-- still holding the pre-071 set fails here with a 1142 naming the privilege,
-- the user and the table — an operator-described repair, one GRANT, never a
-- silent skip.

SET @phlix_sl_present = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'shared_libraries'
);

SET @phlix_sl_drop_sql = IF(
    @phlix_sl_present = 0,
    'SELECT 0',
    'DROP TABLE shared_libraries'
);

PREPARE stmt FROM @phlix_sl_drop_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
