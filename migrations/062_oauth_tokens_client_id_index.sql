-- migration: 062_oauth_tokens_client_id_index
--
-- Finding phlix-hub-identity-011 (medium). `OAuthTokenService::revokeForClient()`
-- is the compromised-client cut-off: `oauth:client:disable --revoke-tokens` and
-- the admin client controller both stamp `revoked_at = NOW()` over every live
-- row of one client. Until now that statement filtered on `client_id` alone —
-- and 045 indexed `oauth_tokens` on `(user_id, client_id)`, `token_hash`,
-- `code_id`, `expires_at`, plus 053's `revoked_at`. None LEADS on `client_id`,
-- so MySQL 8 cannot range the predicate: the UPDATE full-scanned the table and
-- next-key-locked the rows it examined, scaling lock pressure against every
-- UNRELATED client's tokens. The family was already noticed for the pruners
-- (051/053's rationale); this is the revocation-path counterpart.
--
-- `revokeForClient()` is simultaneously being reworked into the two-phase
-- keyed sweep (non-locking SELECT of a PK batch, then UPDATE ... WHERE id IN
-- (...)), but the phase-1 key read is only cheap when it can range over an
-- index: without this key, a bounded sweep repeats a full scan per batch
-- instead of one, which is worse, not better. The index is the precondition
-- for the batched statement, not an alternative to it.
--
-- `idx_oauth_tokens_user_client (user_id, client_id)` cannot serve the
-- read: its leading column is not in the predicate, and the equality is on
-- `client_id` alone. The composite below ranges the exact access path.
--
-- ONLINE DDL: ADD INDEX on InnoDB (MySQL 8) is INPLACE with concurrent DML
-- permitted. Under the README least-privilege grant set the ALTER rides
-- `ALTER` + `INDEX`, and the information_schema.STATISTICS probe needs only
-- the table-level visibility those grants already confer.
--
-- THE GUARD (053 idiom): present-in-any-name with exactly the single-column
-- shape -> `SELECT 0` no-op (covers every checksum re-apply and every healthy
-- boot); missing -> ADD INDEX. Plain DDL otherwise (AGENTS law: never
-- IF [NOT] EXISTS on an index).

SET @phlix_oauth_client_index = (
    SELECT COUNT(*) FROM (
        SELECT INDEX_NAME
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'oauth_tokens'
        GROUP BY INDEX_NAME
        HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'client_id'
    ) phlix_oauth_client_index_shapes
);

SET @phlix_oauth_client_sql = IF(
    @phlix_oauth_client_index > 0,
    'SELECT 0',
    'ALTER TABLE oauth_tokens ADD INDEX idx_oauth_tokens_client_id (client_id)'
);

PREPARE stmt FROM @phlix_oauth_client_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
