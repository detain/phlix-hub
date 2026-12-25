-- migration: 070_server_claims_dedupe_index
--
-- hub-tunnel-047 (DBA lens). ClaimRequestHandler::findExistingPendingClaim()
-- runs on EVERY pairing request — the retry path that reuses a live claim for
-- the same public-key fingerprint — and asks:
--
--     WHERE claimed_by IS NULL AND expires_at > :now ORDER BY created_at DESC LIMIT 50
--
-- server_claims carried no key that leads that pair:
--
--     ix_server_claims_status_expires (status, expires_at) -- expires_at is the
--                                             SECOND part, unreachable as a
--                                             range start without a status
--                                             equality the dedupe scan does
--                                             not carry (its liveness test is
--                                             claimed_by IS NULL, not
--                                             status = 'pending')
--     uk_server_claims_code_hash      (claim_code_hash)    -- a point key for
--                                             the redeem path; no help here
--
-- So each pairing request full-scans the table and sorts the survivors by
-- created_at for a 50-row window. The blast radius is bounded by the 1000-row
-- aggregate floor (assertRoomForNewClaim) — the reason the finding is Low —
-- but the scan is per-request, not per-pressure-moment, and the floor only
-- caps the pile-up, it never shrinks the live window the scan walks.
--
--     INDEX idx_server_claims_claimed_expires (claimed_by, expires_at)
--
-- WHY THIS COLUMN ORDER: `claimed_by IS NULL` is an equality against NULL, and
-- InnoDB stores NULL keys together at the front of the B-tree, so the leading
-- part lands the scan directly in the unclaimed region; `expires_at` (INT
-- UNSIGNED since 030) then ranges INSIDE that region, and the rows read are
-- exactly the live pending pairings the window is drawn from. The same key
-- changes nothing for the floor legs: the pressure DELETE (`WHERE expires_at
-- <= :now`) cannot range past a claimed_by lead and keeps its current plan,
-- and the floor COUNT(*) is a whole-table aggregate either way (InnoDB
-- answers it from the shortest secondary index, which this one only helps by
-- being narrower than the clustered row). Both floor legs stay correct and
-- are pinned as such by ServerClaimsDedupeIndexRealDbTest.
--
-- ONLINE DDL: ADD INDEX on InnoDB (MySQL 8) is INPLACE with concurrent DML
-- permitted, so the apply does not stall live pairing traffic. Under the
-- README least-privilege grant set (SELECT, INSERT, UPDATE, DELETE, CREATE,
-- ALTER, INDEX, REFERENCES — no DROP, no SUPER) the ALTER rides ALTER plus
-- INDEX, and the information_schema.STATISTICS probe needs only the
-- table-level visibility those grants already confer.
--
-- THE GUARD (057 / 061 / 069 idiom): present under any name with exactly this
-- two-column shape -> `SELECT 0` no-op (covers every checksum re-apply and
-- every healthy boot); missing -> ADD INDEX. The shape probe compares the
-- alphabetically sorted column concatenation, so 002's
-- `ix_server_claims_status_expires` concatenates to 'expires_at,status' and
-- must NOT satisfy the 'claimed_by,expires_at' probe — that key cannot open
-- the dedupe range. Plain DDL otherwise (AGENTS law: never
-- IF [NOT] EXISTS on an index).

SET @phlix_sc_dedupe_index = (
    SELECT COUNT(*) FROM (
        SELECT INDEX_NAME
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'server_claims'
        GROUP BY INDEX_NAME
        HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'claimed_by,expires_at'
    ) phlix_sc_index_shapes
);

SET @phlix_sc_dedupe_sql = IF(
    @phlix_sc_dedupe_index > 0,
    'SELECT 0',
    'ALTER TABLE server_claims ADD INDEX idx_server_claims_claimed_expires (claimed_by, expires_at)'
);

PREPARE stmt FROM @phlix_sc_dedupe_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
