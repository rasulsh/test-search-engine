-- search_logs.intent_filled (M51): how many intent-map products the search appended after its ranked rows
-- because it found fewer than search.intent_fill_min_results products (the intent fill). 0 = no fill.
--
-- Target: MariaDB 10.4+ (ADD COLUMN IF NOT EXISTS). Safe to run any number of times. The table name below is the
-- default (db.search_logs_table); rename it to match your config.php before running if you changed it.
--
-- Apply:    mysql search_db < db/migrations/2026-12-07_search_logs_intent_filled.sql
-- Rollback: mysql search_db < db/migrations/2026-12-07_search_logs_intent_filled.down.sql
--
-- The app also adds the column itself on its first log write (Logger), when its database user may ALTER.

SET NAMES utf8mb4;

ALTER TABLE search_logs
  ADD COLUMN IF NOT EXISTS intent_filled SMALLINT UNSIGNED NOT NULL DEFAULT 0;
