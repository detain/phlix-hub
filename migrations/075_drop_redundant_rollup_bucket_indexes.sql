-- migration: 075_drop_redundant_rollup_bucket_indexes
--
-- phlix-hub-edge-008 (MEDIUM). The 033 telemetry rollups each carry a
-- standalone key on `bucket_started_at` beside a PRIMARY KEY that STARTS with
-- that same column: metrics_rollup is keyed (bucket_started_at, worker_id) and
-- metrics_route_rollup is keyed (bucket_started_at, worker_id, method, route).
-- InnoDB can use ANY left prefix of a composite index, and the PK is the
-- table's clustered ordering, so a `bucket_started_at <op> ?` range is already
-- the PK's own leading span. The secondary keys hold no ordering the PKs do
-- not already sort by.
--
-- WHAT IT COSTS TO KEEP: MetricsFlushService ticks every 5 s per armed process
-- and upserts one row per bucket, so each INSERT .. ON DUPLICATE KEY UPDATE
-- maintains a second copy of the bucket key plus its PK pointer — extra page
-- writes, extra change-buffer pressure, extra gap locks on the secondary
-- during concurrent flushes. The retention sweep pays it too:
-- pruneRollupsBounded() issues batched DELETEs on `bucket_started_at < cutoff`
-- and locks both trees per batch. Pure write tax, zero read benefit.
--
-- EVERY READER KEEPS ITS PLAN. The read side is MetricsRepository's windowed
-- aggregates — `WHERE bucket_started_at >= (NOW() - INTERVAL :n …)`, with and
-- without GROUP BY — and the prune above. All of them ride the PK prefix, the
-- same way 054 left the quota rollups on their PK after dropping
-- ix_relay_user_quotas_user and 058 left the heartbeat listings on
-- unique_server_library after dropping its standalone server_id key.
--
-- WHY NEW FILES RATHER THAN FIXING 033: 041 froze every applied file's
-- checksum, so the correction is forward-only. 033's index names are also
-- pinned as shared server/hub vocabulary by
-- tests/Unit/Stats/Metrics/MetricsVocabularyParityTest, which reads 033's DDL
-- TEXT and not the live schema — so the pin stays green by design: the names
-- remain what the chain creates, and this file is the chain's end state that
-- removes them. The server repo carries the same two keys in its own
-- 046_metrics_schema.sql; retiring them there is that repo's call, not this
-- migration's.
--
-- THE GUARD (the 054/058 replay-safe family). Steady state is "recorded +
-- checksum matches -> never executed again", but a repair re-run after a
-- checksum divergence must not die with errno 1091 "Can't DROP; check that
-- column/field exists" on an index that is already gone. Probe
-- information_schema.STATISTICS for the SHAPE, never for a name: a NON_UNIQUE
-- index whose column set is exactly {bucket_started_at}. Neither PRIMARY can
-- answer to that shape (two and four columns, and NON_UNIQUE = 0), so it is
-- structurally impossible for this file to aim a DROP at a primary key.
-- Outcomes: index present, under any name -> DROP INDEX under its real name;
-- already gone (fresh installs land here after the first pass, and every
-- checksum re-apply after that) -> `SELECT 0` no-op. InnoDB DROP INDEX is
-- INPLACE/metadata-only on MySQL 8, so neither statement rebuilds a hot
-- telemetry table.
--
-- PRIVILEGES: an index drop rides ALTER (071 measured the contrast — a TABLE
-- drop is what needs the DROP grant), so the README's grant recipe needs no
-- change for this file.

SET @phlix_mrb_redundant = (
    SELECT MIN(INDEX_NAME)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'metrics_rollup'
    AND NON_UNIQUE = 1
    GROUP BY INDEX_NAME
    HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'bucket_started_at'
    LIMIT 1
);

SET @phlix_mrb_sql = IF(
    @phlix_mrb_redundant IS NULL,
    'SELECT 0',
    CONCAT('ALTER TABLE metrics_rollup DROP INDEX `', @phlix_mrb_redundant, '`')
);

PREPARE stmt FROM @phlix_mrb_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @phlix_mrrb_redundant = (
    SELECT MIN(INDEX_NAME)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'metrics_route_rollup'
    AND NON_UNIQUE = 1
    GROUP BY INDEX_NAME
    HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY COLUMN_NAME) = 'bucket_started_at'
    LIMIT 1
);

SET @phlix_mrrb_sql = IF(
    @phlix_mrrb_redundant IS NULL,
    'SELECT 0',
    CONCAT('ALTER TABLE metrics_route_rollup DROP INDEX `', @phlix_mrrb_redundant, '`')
);

PREPARE stmt FROM @phlix_mrrb_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
