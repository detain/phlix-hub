-- migration: 074_users_is_admin_index
--
-- hub-identity-013 (DBA lens). UserRepository::lockedAdminIds() runs inside
-- EVERY admin-removal transaction — mutateRemovingAdmin() composes BEGIN, the
-- locking read, the last-admin guard and the persist, and all four guard
-- surfaces (user:promote --revoke, user:delete, PUT /api/v1/admin/users/{id}/
-- admin, DELETE /api/v1/admin/users/{id}) converge there — asking:
--
--     SELECT id FROM users WHERE is_admin = 1 FOR UPDATE
--
-- users carries keys on everything except the column the guard filters:
--
--     PRIMARY           (id)        -- the clustered home
--     uk_users_username (username)  -- identity uniqueness
--     uk_users_email    (email)     -- identity uniqueness
--
-- With no key leading on is_admin, InnoDB answers the locking read with a full
-- clustered-index scan, and a locking read under the REPEATABLE READ default
-- next-key-locks EVERY row it scans plus the supremum — not just the admins.
-- The lock set is therefore the whole table for the lifetime of the
-- transaction: while any admin demote or delete is open, every signup INSERT
-- into users queues behind the guard. The finding is the scan's lock radius,
-- not its read cost: at hub account counts the scan is cheap and the lock is
-- not.
--
--     INDEX idx_users_is_admin (is_admin)
--
-- WHY THIS KEY: the predicate is a single-column equality and the projected id
-- is the PRIMARY KEY, which every secondary index carries in its leaf — so the
-- key is COVERING for the guard's read (index-only scan, zero clustered
-- lookups) and confines the lock set to the is_admin = 1 region: the admin
-- records, their clustered rows, and the one gap below the first admin entry.
-- A signup row carries is_admin = 0 and lands in the other region, so
-- registration proceeds while the admin lock is held. That contrast — INSERT
-- blocked behind a table-wide scan versus INSERT flowing beside a key-range
-- lock — is pinned behaviourally by IdentityStoreIndexRealDbTest on both arms.
--
-- A narrow TINYINT(1) secondary is exactly the shape this predicate wants: two
-- values, the guard reads the small side, and the write cost on signup and on
-- every flag toggle is one extra index entry.
--
-- ONLINE DDL: ADD INDEX on InnoDB (MySQL 8) is INPLACE with concurrent DML
-- permitted — the property matters most HERE, because the file's own subject
-- is signup traffic not queueing behind locks. Under the README least-privilege
-- grant set (SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES —
-- no DROP, no SUPER) the ALTER rides ALTER plus INDEX, and the
-- information_schema.STATISTICS probe needs only the table-level visibility
-- those grants already confer.
--
-- THE GUARD (057 / 061 / 069 / 070 idiom): present under any name with exactly
-- this one-column shape -> `SELECT 0` no-op (covers every checksum re-apply and
-- every healthy boot); missing -> ADD INDEX. The shape probe compares the
-- alphabetically sorted column concatenation, so 001's PRIMARY,
-- uk_users_username and uk_users_email concatenate to 'id', 'username' and
-- 'email' — none satisfies the 'is_admin' probe. Plain DDL otherwise (AGENTS
-- law: never IF [NOT] EXISTS on an index).

SET @phlix_uia_lock_index = (
    SELECT COUNT(*) FROM (
        SELECT INDEX_NAME
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'users'
        GROUP BY INDEX_NAME
        HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'is_admin'
    ) phlix_uia_index_shapes
);

SET @phlix_uia_lock_sql = IF(
    @phlix_uia_lock_index > 0,
    'SELECT 0',
    'ALTER TABLE users ADD INDEX idx_users_is_admin (is_admin)'
);

PREPARE stmt FROM @phlix_uia_lock_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
