-- vps_calls.vps_query_cache (M52): whether the VPS answered a search from its in-process query-vector cache
-- (1 = hit, no embedding), embedded the query (0 = miss) or has no cache (NULL: VPS_QUERY_CACHE_SIZE=0, or a VPS from
-- before M52). The admin panel's VPS page shows the hit rate per window from it.
--
-- Target: MariaDB 10.4+ (ADD COLUMN IF NOT EXISTS). Safe to run any number of times. The table name is fixed.
-- (2026-11-03_vps_calls.sql, rerun, does the same; this file exists so the step has its own rollback.)
--
-- Apply:    mysql search_db < db/migrations/2026-12-08_vps_calls_query_cache.sql
-- Rollback: mysql search_db < db/migrations/2026-12-08_vps_calls_query_cache.down.sql
--
-- Without the column the app keeps recording every call (without this field) and the VPS page shows no hit rate.

SET NAMES utf8mb4;

ALTER TABLE vps_calls
    ADD COLUMN IF NOT EXISTS vps_query_cache TINYINT(1) DEFAULT NULL;
