-- migration: 072_drop_vestigial_dead_columns
--
-- hub-tunnel-049 (DBA lens, phlix-hub__tunnel::S-tunnel-032). Three columns
-- carry payload no live code path reads any more:
--
--   * servers.jwks_json        — 002 created it NOT NULL; 007 introduced
--     public_key_jwk as the pairing key and 030 relaxed jwks_json to NULL
--     precisely because the current code never populates it.
--   * server_claims.jwks_json  — same birth (002), same relaxation (030),
--     same replacement (007's public_key_jwk).
--   * relay_user_quotas.throttle_bps — 042 added it as the per-period
--     throttle home; 043 moved the durable throttle to relay_user_settings
--     and declared this column "no longer read for throttle after this
--     migration". It has been frozen payload at the rollup's default value
--     ever since.
--
-- THE PLAN CALL (recorded per the seat's acceptance — same release, honest
-- docblock, not a deferred migration): the code-drop lands in the SAME commit.
-- The three hot server_claims SELECTs in ClaimRequestHandler stop projecting
-- jwks_json (they never consumed it — the key was dead payload riding a
-- FOR UPDATE / dedupe-scan / poll round-trip), and a src/ sweep confirms zero
-- remaining readers of all three columns: no RowMap access, no SELECT *, no
-- DTO hydration touches them. The hub deploys code and migrations together
-- (`php bin/phlix migrate` at install, same release), so there is no window
-- where deployed code still names a column the schema has dropped.
--
-- WHY THE FRESH-CHAIN ORDER IS SAFE: on an empty database the chain replays
-- 042 (ADD the throttle column) -> 043 (backfill reads it) -> ... -> 072 (this
-- file, drops it). The 043 backfill runs while its source column still exists,
-- so the historical migration event is unchanged; this file only removes the
-- corpse after every statement that could legitimately read it has run.
--
-- THE 043 INTERACTION, STATED PLAINLY (docs/db-migration-debt.md carries the
-- roster row): 043 is checksum-frozen and never edited, so it applies exactly
-- once everywhere and never re-runs. If someone ever DID diverge its checksum,
-- the warn + re-apply would now fail LOUD (1054 unknown column) instead of
-- silently resurrecting a stale period-scoped throttle over the durable
-- relay_user_settings value — the data-regression hazard the debt roster
-- documents. A wedged chain that an operator repairs beats a silent revert;
-- the debt doc's re-verify row is annotated with this change in hazard shape.
--
-- PRIVILEGE: every statement here is an ALTER TABLE ... DROP COLUMN — the same
-- privilege class as the 054/058 index drops (README *Database migrations*:
-- column and index drops ride ALTER; only 071's TABLE drop moved the recipe to
-- require DROP). The existing grant recipe already carries ALTER, so no
-- operator action is needed for this file.
--
-- THE GUARD (054/058/071 replay-safe family): a per-column
-- information_schema.COLUMNS probe decides each statement — column present ->
-- the plain ALTER DROP runs; column already gone -> a `SELECT 0` no-op. Every
-- apply after the first, and every checksum re-apply of this file, reads the
-- probes, sees nothing, and no-ops. The DDL itself stays plain — AGENTS law:
-- never IF [NOT] EXISTS on a column, an index or a key; that is MariaDB-only
-- and the MySQL 8 deploy target rejects it with 1064.

SET @phlix_dd_servers_jwks = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'servers'
    AND COLUMN_NAME = 'jwks_json'
);

SET @phlix_dd_servers_jwks_sql = IF(
    @phlix_dd_servers_jwks = 0,
    'SELECT 0',
    'ALTER TABLE servers DROP COLUMN jwks_json'
);

PREPARE phlix_dd_servers_jwks FROM @phlix_dd_servers_jwks_sql;
EXECUTE phlix_dd_servers_jwks;
DEALLOCATE PREPARE phlix_dd_servers_jwks;

SET @phlix_dd_claims_jwks = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'server_claims'
    AND COLUMN_NAME = 'jwks_json'
);

SET @phlix_dd_claims_jwks_sql = IF(
    @phlix_dd_claims_jwks = 0,
    'SELECT 0',
    'ALTER TABLE server_claims DROP COLUMN jwks_json'
);

PREPARE phlix_dd_claims_jwks FROM @phlix_dd_claims_jwks_sql;
EXECUTE phlix_dd_claims_jwks;
DEALLOCATE PREPARE phlix_dd_claims_jwks;

SET @phlix_dd_quota_throttle = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'relay_user_quotas'
    AND COLUMN_NAME = 'throttle_bps'
);

SET @phlix_dd_quota_throttle_sql = IF(
    @phlix_dd_quota_throttle = 0,
    'SELECT 0',
    'ALTER TABLE relay_user_quotas DROP COLUMN throttle_bps'
);

PREPARE phlix_dd_quota_throttle FROM @phlix_dd_quota_throttle_sql;
EXECUTE phlix_dd_quota_throttle;
DEALLOCATE PREPARE phlix_dd_quota_throttle;
