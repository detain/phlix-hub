-- migration: 067_auth_token_sessions_cleanup
--
-- phlix-hub-edge-034 + phlix-hub-edge-037. Two cleanups on the session-family
-- store 055 introduced, shipped as one ALTER-only follow-on: both legs are
-- guard-and-DDL pairs over the same family tables, and one migration keeps
-- the fingerprint pins in one rotation.
--
-- LEG A (edge-034) -- drop auth_token_sessions.idx_ats_user, the standalone
-- (user_id) key. It is a strict left-prefix of idx_ats_user_status
-- (user_id, status): every lookup the live paths run -- TokenSessionRepository's
-- active listing, touchSession's UPDATE, the retention sweep's DELETE --
-- ranges the composite exactly as it would the standalone key, and the
-- standalone key holds no ordering the composite does not. The FK
-- (user_id -> users.id ON DELETE CASCADE) is satisfied by the composite's
-- leftmost prefix, so the DROP does not orphan the constraint -- the 058 law
-- restated because the table is different.
--
-- WHAT IT COSTS TO KEEP: session writes are not rare on the hub's auth path.
-- createSession, touchSession and revokeSession each maintain a second full
-- copy of the 36-byte user_id key plus its PK pointer on every row mutation,
-- for zero read benefit -- pure write amplification on the one table every
-- authenticated device touches.
--
-- LEG B (edge-037) -- widen auth_refresh_grants.jti from CHAR(32) to
-- VARCHAR(64). The hub declares the same identity in two widths: the
-- revoked-refresh ledger (047) types jti VARCHAR(64), the grants ledger
-- types it CHAR(32). JwtHandler mints 32-hex ids, so no stored value today
-- exceeds 32 characters and no reading is WRONG -- but the pair forces every
-- future jti-width decision (a re-keying, a different token format) to be
-- taken twice. Standardizing on the wider declaration makes the two ledgers
-- interchangeable by shape. The widen is lossless by construction: MySQL
-- reads CHAR values with trailing padding stripped, and VARCHAR(64) admits
-- every value the old column could hold.
--
-- THE GUARD ON LEG B (the estate's replay-safe family, 049/059/064/065):
-- the steady chain is varchar(64) after this file applies once -- that arm
-- lands on the `SELECT 0` no-op. A hand-patched chain that widened jti past
-- 64 characters is the one shape where a MODIFY to VARCHAR(64) could lose
-- data; there the prepared-never-executed guard fires at PREPARE time with
-- an unknown-column error naming the table, the column and the remedy -- an
-- operator-described failure, never a 1406 truncation gamble and never a
-- silent winner-pick. The width scan rides the same conditional as the
-- shape probe: it runs only when the column is not already proven to be the
-- declared shape, so steady-state replays never touch row data at all.
--
-- WHY A NEW FILE: 055 is applied elsewhere and immutable under the checksum
-- re-apply law (041). Both legs are replay-safe in both directions: Leg A
-- probes the non-unique single-column user_id shape in STATISTICS (054/058
-- idiom -- the NON_UNIQUE = 1 filter makes it structurally impossible to
-- aim the DROP at a composite key or the primary key, and the rename-
-- tolerant shape probe still finds the key under any other name); Leg B
-- probes the declared column shape in COLUMNS (065 idiom). InnoDB DROP
-- INDEX is INPLACE/metadata-only on MySQL 8; the CHAR-to-VARCHAR MODIFY
-- rebuilds the table INPLACE with concurrent DML allowed, and the grants
-- ledger is kept bounded by the 056/061-era expiry and retention sweeps, so
-- the rebuild never runs against an unbounded history.
--
-- TWIN NOTE (honest divergence): the server family keeps its own shapes --
-- the hub's session listing already diverged at 061, and the fingerprint
-- pins in TokenSessionFamilyMigration055RealDbTest name each divergence as
-- it moves. Leg B actually pulls the hub's two refresh ledgers onto ONE
-- shape, which is exactly what edge-037 asked for.

SET @phlix_ats_redundant = (
    SELECT MIN(INDEX_NAME)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'auth_token_sessions'
    AND NON_UNIQUE = 1
    GROUP BY INDEX_NAME
    HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'user_id'
    LIMIT 1
);

SET @phlix_ats_sql = IF(
    @phlix_ats_redundant IS NULL,
    'SELECT 0',
    CONCAT('ALTER TABLE auth_token_sessions DROP INDEX `', @phlix_ats_redundant, '`')
);

PREPARE stmt FROM @phlix_ats_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @phlix_arg_jti64 = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'auth_refresh_grants'
    AND COLUMN_NAME = 'jti'
    AND DATA_TYPE = 'varchar'
    AND CHARACTER_MAXIMUM_LENGTH = 64
);

SET @phlix_arg_jti_wide = IF(
    @phlix_arg_jti64 > 0,
    0,
    (
        SELECT EXISTS (
            SELECT 1 FROM auth_refresh_grants
            WHERE CHAR_LENGTH(jti) > 64
        )
    )
);

SET @phlix_arg_jti_guard_sql = IF(
    @phlix_arg_jti_wide = 1,
    'SELECT `auth_refresh_grants: jti values wider than 64 chars - investigate rows`',
    'SELECT 0'
);

PREPARE stmt FROM @phlix_arg_jti_guard_sql;

SET @phlix_arg_jti_sql = IF(
    @phlix_arg_jti64 > 0,
    'SELECT 0',
    'ALTER TABLE auth_refresh_grants MODIFY COLUMN jti VARCHAR(64) NOT NULL'
);

PREPARE stmt FROM @phlix_arg_jti_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
