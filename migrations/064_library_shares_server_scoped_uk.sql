-- migration: 064_library_shares_server_scoped_uk
--
-- phlix-hub-tunnel-001 (HIGH). `library_shares` (009) keys its permanent
-- UNIQUE `uk_library_share` on (owner_user_id, collaborator_user_id,
-- library_id) — the bare triple, WITHOUT `server_id`. The tuple the index
-- enforces is broader than the tuple the application manages: every grant
-- check, count and anchor in LibrarySharingHandler is scoped by SERVER, so a
-- hub serving two servers hits two defects:
--
--  1. Permanent 409. The all-libraries grant uses library_id '' as a
--     sentinel. Sharing ALL of server A with a collaborator, then trying to
--     share ALL of server B with them: the B lookup is server-scoped and
--     finds nothing, the INSERT then dies on A's row, and the belt maps that
--     1062 to a 'Share already exists' 409 no user action can clear — the
--     two grants live on different servers.
--  2. Audit re-homing. A revoked server-A row still occupies the bare
--     triple, so the next server-B grant of the same tuple reactivates that
--     row IN PLACE, rewriting server_id from A to B: the revoked A grant
--     silently ceases to exist as an audit fact.
--
-- THE FIX: UNIQUE KEY uk_library_share_server_scoped (owner_user_id,
-- collaborator_user_id, server_id, library_id) — the tuple the application
-- already treats as the unit of occupancy — and a drop of the bare triple
-- (059's shape-not-name lesson: the DROP honours whatever index actually
-- carries that column shape, under any name). The application half lands in
-- the same change: the tuple lookup gains its server predicate and the
-- reactivation path refuses to move a row between servers.
--
-- WHY NO DUPLICATE SCAN RIDES ALONG (unlike 059): the new key's columns are
-- a strict superset of the old key's. Two rows agreeing on all four columns
-- agree on the old three, so while the bare-triple constraint is enforced a
-- 4-tuple duplicate CANNOT exist and the ADD can never fail on data. The
-- only state where it could is a hand-patched database whose bare triple was
-- removed out of band — there the ALTER dies with a raw 1062 and aborts the
-- chain loudly, the same operator-visibility contract 059 chose for its
-- duplicate state (an unresolved conflict must be investigated, never
-- silently resolved by picking a winner).
--
-- THE GUARD (hub 049/059 replay-safe family). Steady state is
-- "recorded + checksum matches -> never executed again", but a repair
-- re-run after a checksum divergence must not die with errno 121
-- "Duplicate key name" on a key that is already present. Probe
-- information_schema.STATISTICS for the SHAPE (NON_UNIQUE = 0, GROUP_CONCAT
-- of the column set), never for a name. Outcomes:
--
--   a. 4-column UNIQUE present and no bare-triple UNIQUE left -> a no-op
--      zero-row SELECT (idempotent — healthy databases and fresh installs
--      land here after the first pass),
--   b. 4-column UNIQUE present but a bare-triple survivor (hand-patched)
--      -> drop the survivor only,
--   c. 4-column UNIQUE absent -> one atomic ALTER: ADD the new key first
--      and, when a bare triple exists, drop it as a later comma-separated
--      specification. MySQL allows no comma between the table name and the
--      FIRST alter specification ('ALTER TABLE library_shares, DROP ...'
--      is a 1064), hence ADD-first. A 1062 racing in between rolls the
--      whole ALTER back, so the table is never left with the bare triple
--      gone and no constraint in place.
--
-- DROPPING `uk_library_share` strands no reader and no key: every access
-- path is updated in the same change, the owner/collaborator listings ride
-- idx_owner / idx_collaborator (009 shipped them as standalone keys), and
-- the server_id FK keeps its own auto-generated index. On MySQL 8 both
-- halves of the ALTER are INPLACE/metadata-only operations.

-- (a)/(b)/(c) probe for the server-scoped shape: a UNIQUE index covering
-- exactly {collaborator_user_id, library_id, owner_user_id, server_id}
-- (sorted column set), under ANY name — shape-not-name, the 049 lesson.
SET @phlix_ls_scoped = (
    SELECT COUNT(*) FROM (
        SELECT INDEX_NAME
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'library_shares'
        AND NON_UNIQUE = 0
        GROUP BY INDEX_NAME
        HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'collaborator_user_id,library_id,owner_user_id,server_id'
    ) phlix_ls_scoped_shapes
);

-- Name of the bare-triple UNIQUE to drop, if one exists (009's name is
-- uk_library_share, but shape-not-name: honour whatever really carries the
-- three-column shape).
SET @phlix_ls_bare = (
    SELECT MIN(INDEX_NAME)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'library_shares'
    AND NON_UNIQUE = 0
    GROUP BY INDEX_NAME
    HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'collaborator_user_id,library_id,owner_user_id'
    LIMIT 1
);

-- Outcomes (a), (b), (c). Assembled with CONCAT so the DROP INDEX only
-- appears when a bare triple actually exists, under its real name. The ADD
-- is FIRST (comma-placement law above); 059's composite ALTER keeps the
-- same comma-free-first-spec shape.
SET @phlix_ls_sql = IF(
    @phlix_ls_scoped > 0,
    IF(
        @phlix_ls_bare IS NULL,
        'SELECT 0',
        CONCAT('ALTER TABLE library_shares DROP INDEX `', @phlix_ls_bare, '`')
    ),
    CONCAT(
        'ALTER TABLE library_shares ADD UNIQUE KEY uk_library_share_server_scoped (owner_user_id, collaborator_user_id, server_id, library_id)',
        IF(@phlix_ls_bare IS NULL, '', CONCAT(', DROP INDEX `', @phlix_ls_bare, '`'))
    )
);

PREPARE stmt FROM @phlix_ls_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
