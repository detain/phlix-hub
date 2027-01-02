-- migration: 079_client_relay_server_fk
--
-- S-tunnel-008 (review phlix-hub-tunnel-008). 063 anchored every bare
-- `user_id` of the relay identity tables to users(id); the OTHER half of a
-- client relay token's binding — the server it is scoped to — is still a bare
-- CHAR(36) with no database-level link to `servers`.
--
-- client_relay_tokens.server_id (032) therefore outlives the row it names.
-- Deregistration (DeregisterHandler) and the delete surface
-- (ServerManageController::deleteServer) remove the `servers` row and leave
-- every token minted for that server_id standing as an ACTIVE row: not
-- revoked, not expired, and — because validate() is a join-free lookup on
-- token_hash — still resolvable to a {user_id, server_id} identity.
--
-- What refuses the dial today is the mount's own re-confirmation:
-- ClientRelayWorker::validateClientAuth() and the SyncPlayRelayWorker twin
-- read the server row through ServerInfoHandler::getOwnerAndStatus() and fail
-- closed when it is gone. That is a PER-SURFACE law, restated on each mount,
-- and a mount that forgets to restate it inherits no protection. This file
-- makes the database itself refuse the orphan: a real FOREIGN KEY
-- ... ON DELETE CASCADE from server_id to servers(id), so a token can never
-- outlive the server it is scoped to — on any surface, including the ones not
-- written yet.
--
-- WHY FK AND NOT A SCHEDULED SWEEP (the NOTE choice this migration carries):
-- a sweep is eventually-consistent by construction. The reaper tick is 60 s,
-- so a deregistered server's tokens would stay ACTIVE for a tick, and a mount
-- that skipped the ownership recheck would dial straight through that window.
-- The cascade is synchronous with the DELETE that killed the row: there is no
-- interval in which the orphan exists. 063 made the same choice on the same
-- table for the user axis, so the two now read as one rule — relay identity
-- rows follow their anchor out of the database.
--
-- WHY AN INDEX RIDES ALONG: InnoDB requires an index whose first column is the
-- referencing column, and client_relay_tokens has none — 032 keys
-- idx_client_relay_tokens_user_server (user_id, server_id), which leads with
-- user_id and cannot serve a lookup by server id, which is exactly what the
-- cascade must run to find every token naming one server. Without this file's
-- ADD INDEX, InnoDB mints an implicit index named after the constraint: the
-- un-scoped, table-invisible key shape phlix-hub-edge-039 retired. The index
-- is declared explicitly with the table-scoped name and the FK reuses it.
--
-- WHY A PROBE GUARD RATHER THAN A BARE ALTER: the re-run-safe migration
-- contract (041 lineage) — 051's shape probe for the index, 063's
-- TABLE_CONSTRAINTS name probe for the constraint. Steady state is
-- "recorded + checksum matches -> never executed again", but a repair re-run
-- after a checksum divergence must not die with errno 1061 "Duplicate key
-- name" or 1826 "Duplicate foreign key constraint name" on an object that is
-- already present. Each block probes, and either no-ops via 'SELECT 0' or
-- runs its ALTER through PREPARE.
--
-- WHY THE ORPHAN PURGE COMES FIRST: the ADD CONSTRAINT fails with errno 1452
-- on any database that already carries a server_id whose servers row is gone —
-- precisely the residue this finding documents. The LEFT JOIN sweep deletes
-- those orphans before the constraint is asserted, so one file does both the
-- backfill and the hardening, and a healthy database pays nothing for the
-- sweep (the join matches every row and the WHERE arm keeps all of them).
--
-- The FK declares ON DELETE only: servers.id is an immutable UUID minted at
-- claim, so the delete rule is the entire contract — no other propagation is
-- configured. The app half (revokeForUserServer at both delete sites) stays:
-- it is what makes the intent legible at the call site and the guarantee on a
-- database that has not applied this file yet.

-- ---------------------------------------------------------------------------
-- client_relay_tokens.server_id -> servers(id)
-- ---------------------------------------------------------------------------

DELETE client_relay_tokens
FROM client_relay_tokens
LEFT JOIN servers ON servers.id = client_relay_tokens.server_id
WHERE servers.id IS NULL;

SET @phlix_crt_server_index = (
    SELECT COUNT(*) FROM (
        SELECT INDEX_NAME
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'client_relay_tokens'
        GROUP BY INDEX_NAME
        HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'server_id'
    ) phlix_crt_server_index_shapes
);

SET @phlix_crt_index_sql = IF(
    @phlix_crt_server_index > 0,
    'SELECT 0',
    'ALTER TABLE client_relay_tokens ADD INDEX idx_client_relay_tokens_server_id (server_id)'
);

PREPARE stmt FROM @phlix_crt_index_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @phlix_crt_server_fk = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'client_relay_tokens'
    AND CONSTRAINT_NAME = 'fk_client_relay_tokens_server'
    AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);

SET @phlix_crt_server_sql = IF(
    @phlix_crt_server_fk > 0,
    'SELECT 0',
    'ALTER TABLE client_relay_tokens ADD CONSTRAINT fk_client_relay_tokens_server FOREIGN KEY (server_id) REFERENCES servers(id) ON DELETE CASCADE'
);

PREPARE stmt FROM @phlix_crt_server_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
