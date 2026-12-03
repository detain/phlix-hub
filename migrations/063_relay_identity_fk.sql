-- migration: 063_relay_identity_fk
--
-- S-tunnel-25 (review phlix-hub-tunnel-008). Three tables carry a bare
-- `user_id CHAR(36)` with no database-level link to `users`:
--
--   * client_relay_tokens (032)     — the hashed bearer tokens a client
--     presents to open relay tunnels;
--   * relay_user_quotas (035)       — the per-user per-period relay byte
--     accounting rows;
--   * federation_admin_delegations (028) — the "this user is an admin on
--     that peer" rows.
--
-- A deleted user therefore LEFT ORPHANS in every one of them unless the
-- deletion surface remembers to clean each table by hand. UserRepository's
-- delete primitive now purges all three in the same transaction (the app
-- half of this change), but the app half only covers paths that route
-- through that class — a restore applied under the DBA's hands, a raw SQL
-- repair, a future bulk-prune script: any of them can remove a `users` row
-- and silently strand a live relay token behind it. That is the security
-- shape of the defect: an orphaned client_relay_tokens row still satisfies
-- validate()'s join-free lookup, and identity is resolved by the row, not
-- by the (missing) user.
--
-- This file makes the database itself refuse the orphan: a real FOREIGN KEY
-- ... ON DELETE CASCADE from each user_id to users(id). After it lands, the
-- cascade is the floor — the app purge is the politeness, not the guarantee.
--
-- WHY A PROBE GUARD RATHER THAN A BARE ALTER: the re-run-safe migration
-- contract (041 lineage, same shape as 054's guarded DROP). Steady state is
-- "recorded + checksum matches -> never executed again", but a repair re-run
-- after a checksum divergence must not die with errno 121
-- "Duplicate key name" / 1826 "Duplicate foreign key constraint name" on a
-- constraint that is already present. Each block: probe
-- information_schema.TABLE_CONSTRAINTS for the constraint NAME (unique per
-- schema, so a name hit IS the object); present -> 'SELECT 0' no-op;
-- absent -> ALTER TABLE ... ADD CONSTRAINT executed via PREPARE.
--
-- WHY THE ORPHAN PURGE COMES FIRST: the ADD CONSTRAINT below fails with
-- errno 1452 on any database that already carries a user_id whose users row
-- is gone — exactly the residue this finding documents. The LEFT JOIN sweep
-- deletes those orphans (never a live row: the join matches on id) before
-- the constraint is asserted, so one file does both the backfill and the
-- hardening, and a healthy database pays nothing for the sweep (the join
-- matches every row and the WHERE arm keeps all of them).
--
-- WHY NO INDEX DDL RIDES ALONG: InnoDB requires an index on each
-- referencing column and already has one in every case — client_relay_tokens
-- keys idx_client_relay_tokens_user_server (user_id, server_id) with user_id
-- leading, relay_user_quotas keys PRIMARY KEY (user_id, period_start) with
-- the same leading column (054 dropped the redundant secondary precisely
-- because the PK prefix serves every user_id access), and
-- federation_admin_delegations keys idx_user (user_id). The referenced side
-- is users's PRIMARY KEY. Charsets match estate-wide
-- (utf8mb4 / utf8mb4_unicode_ci), so the FK adds are metadata-only INPLACE
-- operations on MySQL 8.
--
-- The FKs deliberately declare ON DELETE only: relay identity rows follow
-- their user OUT of the database, and users.id is an immutable UUID, so the
-- delete rule is the entire contract — no other propagation is configured.

-- ---------------------------------------------------------------------------
-- client_relay_tokens.user_id -> users.id
-- ---------------------------------------------------------------------------

DELETE client_relay_tokens
FROM client_relay_tokens
LEFT JOIN users ON users.id = client_relay_tokens.user_id
WHERE users.id IS NULL;

SET @phlix_crt_fk = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'client_relay_tokens'
    AND CONSTRAINT_NAME = 'fk_client_relay_tokens_user'
    AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);

SET @phlix_crt_sql = IF(
    @phlix_crt_fk > 0,
    'SELECT 0',
    'ALTER TABLE client_relay_tokens ADD CONSTRAINT fk_client_relay_tokens_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE'
);

PREPARE stmt FROM @phlix_crt_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- relay_user_quotas.user_id -> users.id
-- ---------------------------------------------------------------------------

DELETE relay_user_quotas
FROM relay_user_quotas
LEFT JOIN users ON users.id = relay_user_quotas.user_id
WHERE users.id IS NULL;

SET @phlix_ruq_fk = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'relay_user_quotas'
    AND CONSTRAINT_NAME = 'fk_relay_user_quotas_user'
    AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);

SET @phlix_ruq_sql = IF(
    @phlix_ruq_fk > 0,
    'SELECT 0',
    'ALTER TABLE relay_user_quotas ADD CONSTRAINT fk_relay_user_quotas_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE'
);

PREPARE stmt FROM @phlix_ruq_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- federation_admin_delegations.user_id -> users.id
-- ---------------------------------------------------------------------------

DELETE federation_admin_delegations
FROM federation_admin_delegations
LEFT JOIN users ON users.id = federation_admin_delegations.user_id
WHERE users.id IS NULL;

SET @phlix_fad_fk = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'federation_admin_delegations'
    AND CONSTRAINT_NAME = 'fk_federation_admin_delegations_user'
    AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);

SET @phlix_fad_sql = IF(
    @phlix_fad_fk > 0,
    'SELECT 0',
    'ALTER TABLE federation_admin_delegations ADD CONSTRAINT fk_federation_admin_delegations_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE'
);

PREPARE stmt FROM @phlix_fad_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
