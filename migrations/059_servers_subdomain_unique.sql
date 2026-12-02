-- migration: 059_servers_subdomain_unique
--
-- phlix-hub-tunnel-031 (LOW). `servers.subdomain` — the public hostname claim
-- behind every `<label>.phlix.media` alias — was backed since 008 by a PLAIN
-- (non-unique) index `ix_servers_subdomain`. The allocation path (DnsAliasManager
-- ::allocateSubdomain → ensureUnique → subdomainExists) treats it as unique and
-- the DNS zone is written from that assumption, but nothing at the database
-- layer enforced it. Two defects ride that shape:
--
--  1. Silent duplication. ensureUnique is a check-then-act race: two concurrent
--     allocations (or an out-of-band write / restore) can land the SAME label
--     on two rows. DnsAliasManager::resolve() then returns whichever row the
--     planner happens to read first — one public hostname pointing at two
--     servers, with no error anywhere.
--  2. Lookup theater. `SELECT id FROM servers WHERE subdomain = :subdomain
--     LIMIT 1` promises a deterministic single match; a non-unique index
--     cannot keep that promise.
--
-- THE FIX: UNIQUE KEY uk_servers_subdomain (subdomain), dropping the plain
-- ix_servers_subdomain (the UNIQUE key serves every equality lookup it did —
-- 049's uk_invite_links_token_hash precedent). The column itself is UNTOUCHED:
-- it stays VARCHAR(63) NULL. NULL is the "not yet allocated" state and every
-- unallocated server shares it — MySQL unique semantics admit multiple NULLs,
-- so NULLs keep duplicating freely while any two NON-NULL labels collide as
-- error 1062 naming uk_servers_subdomain.
--
-- THE GUARD (hub 048/049 idiom). A duplicate non-NULL subdomain can exist
-- today only via out-of-band writes (a DB restore, raw SQL) — the deterministic
-- sha256-based label collides only across distinct server UUIDs, which
-- ensureUnique's probe already handles. On such a database the ALTER would fail
-- with an opaque 1062 and ABORT THE WHOLE hub chain (the hub MigrationRunner
-- throws on the first failed statement). That state is data corruption the
-- operator must see described, so the guard PREPAREs (never EXECUTEs) a long
-- backticked identifier carrying the remedy — the error channel 049
-- established, including the reuse of the `stmt` name so a failed PREPARE
-- cascades exactly ONE error. Outcomes:
--
--   a. UNIQUE over {subdomain} present AND no plain {subdomain} index left
--      → SELECT 0 (idempotent under the checksum re-apply law; healthy DBs and
--      fresh installs land here after the first pass).
--   b. duplicate non-NULL subdomain rows → loud failure, nothing altered, file
--      stays un-recorded.
--   c. UNIQUE present but the plain index survived (hand-patched) → drop the
--      plain index only; the constraint itself proves there are no duplicates,
--      so (b) is skipped by construction.
--   d. constraint missing on a clean table → one atomic ALTER: drop the plain
--      index (by whatever non-unique name it actually carries — 049's
--      shape-not-name lesson covers a renamed ix_servers_subdomain) and add
--      the UNIQUE key. A 1062 racing in between rolls the whole ALTER back,
--      so the table is never left with the plain index gone and no constraint
--      in place.
--
-- The application needs NO query change: DnsAliasManager keeps its LIMIT 1
-- clauses as belt-and-braces; under the constraint they can never hide a
-- second row because there can never be one.

-- (a)/(c)/(d) probe: a UNIQUE index covering exactly {subdomain}, under ANY
-- name (shape-not-name, the 049 lesson).
SET @phlix_sub_unique = (
    SELECT COUNT(*) FROM (
        SELECT INDEX_NAME
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'servers'
        AND NON_UNIQUE = 0
        GROUP BY INDEX_NAME
        HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'subdomain'
    ) phlix_sub_unique_shapes
);

-- Name of the plain non-unique index to drop, if one exists (008's name is
-- ix_servers_subdomain, but shape-not-name: honour whatever is really there).
SET @phlix_sub_plain = (
    SELECT MIN(INDEX_NAME)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'servers'
    AND NON_UNIQUE = 1
    GROUP BY INDEX_NAME
    HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'subdomain'
    LIMIT 1
);

-- (b) Duplicates — scanned only when the constraint is missing (the UNIQUE
-- index is itself the proof there are none). NULL subdomains are the
-- unallocated state and NEVER count: GROUP BY treats NULLs as equal, so the
-- scan must exclude them or a hub with two unenrolled servers would refuse
-- the migration for no reason.
SET @phlix_sub_dupes = IF(
    @phlix_sub_unique > 0,
    0,
    (
        SELECT EXISTS (
            SELECT 1 FROM servers
            WHERE subdomain IS NOT NULL
            GROUP BY subdomain
            HAVING COUNT(*) > 1
        )
    )
);

-- Guard (outcome b). Prepared, never executed.
SET @phlix_sub_guard_sql = IF(
    @phlix_sub_dupes = 1,
    'SELECT `servers: duplicate non-null subdomain rows - investigate restore`',
    'SELECT 0'
);

PREPARE stmt FROM @phlix_sub_guard_sql;

-- Outcomes (a), (c), (d). Assembled with CONCAT so the DROP INDEX only appears
-- when a plain index actually exists, under its real name. The ADD is FIRST:
-- MySQL allows no comma between the table name and the first alter
-- specification ('ALTER TABLE servers, DROP ...' is a 1064), so the optional
-- DROP rides as a LATER comma-separated specification. 049's composite ALTER
-- keeps the same comma-free-first-spec shape.
SET @phlix_sub_sql = IF(
    @phlix_sub_unique > 0,
    IF(
        @phlix_sub_plain IS NULL,
        'SELECT 0',
        CONCAT('ALTER TABLE servers DROP INDEX `', @phlix_sub_plain, '`')
    ),
    CONCAT(
        'ALTER TABLE servers ADD UNIQUE KEY uk_servers_subdomain (subdomain)',
        IF(@phlix_sub_plain IS NULL, '', CONCAT(', DROP INDEX `', @phlix_sub_plain, '`'))
    )
);

PREPARE stmt FROM @phlix_sub_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
