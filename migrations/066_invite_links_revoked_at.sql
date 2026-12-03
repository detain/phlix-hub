-- migration: 066_invite_links_revoked_at
-- tunnel-018 cure: a durable revocation fact on invite_links.
--
-- revokeInviteLink used to revoke by rewriting the counter: `max_uses =
-- use_count`. That encoding is a guess about future state, not a stamp of
-- the present one, and the redeem path's failure refund undid it silently:
-- an in-flight redemption whose grant threw AFTER the owner had already
-- revoked ran `use_count = use_count - 1`, pulling the counter back below
-- the revoked-max and making the link redeemable again. A revoked invite
-- link resurrecting itself is the whole security value of revocation gone.
--
-- revoked_at is the durable fact: an epoch stamp, INT UNSIGNED like the
-- table's other time columns, NULL until revoked. The handler's burn and
-- refund predicates both gain `revoked_at IS NULL`, so no counter
-- arithmetic can reopen a revoked row — revocation wins over the counters
-- in every interleaving. Re-revoking keeps the FIRST stamp via COALESCE, so
-- the column records when revocation actually happened, not the last time
-- somebody clicked revoke.
--
-- The supporting index follows the 051 rationale for the token-store prune
-- indexes: NULLs stay contiguous at the range start, so a future sweep
-- selecting revoked rows with `revoked_at IS NOT NULL` runs as an index
-- range scan over the revoked tail instead of a full table scan.
--
-- Replay-safe per the 036/051/056 guard idiom: each statement decides its
-- own object — a COLUMNS probe for the column, a STATISTICS shape probe for
-- the index; present objects skip, fresh applies run verbatim. Plain DDL
-- otherwise (AGENTS law: never IF [NOT] EXISTS on columns or indexes).
--
-- @copyright 2026 Joe Huss <detain@interserver.net>
-- @license   MPL-2.0

SET @phlix_guard_invite_revoked = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
       WHERE TABLE_SCHEMA = DATABASE()
         AND TABLE_NAME = 'invite_links'
         AND COLUMN_NAME = 'revoked_at') = 0,
    'ALTER TABLE invite_links ADD COLUMN revoked_at INT UNSIGNED NULL',
    'SELECT 0');
PREPARE phlix_guard FROM @phlix_guard_invite_revoked;
EXECUTE phlix_guard;
DEALLOCATE PREPARE phlix_guard;

SET @phlix_guard_invite_revoked_index = (
    SELECT COUNT(*) FROM (
        SELECT INDEX_NAME
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'invite_links'
        GROUP BY INDEX_NAME
        HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'revoked_at'
    ) phlix_invite_revoked_shapes
);
SET @phlix_guard_invite_revoked_index_sql = IF(
    @phlix_guard_invite_revoked_index > 0,
    'SELECT 0',
    'ALTER TABLE invite_links ADD INDEX idx_invite_revoked_at (revoked_at)'
);
PREPARE phlix_guard_index FROM @phlix_guard_invite_revoked_index_sql;
EXECUTE phlix_guard_index;
DEALLOCATE PREPARE phlix_guard_index;
