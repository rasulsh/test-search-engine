-- Rollback of 2026-12-08_vps_calls_query_cache.sql: drops the column (the other call history stays). Repeatable.
-- Apply: mysql search_db < db/migrations/2026-12-08_vps_calls_query_cache.down.sql

SET NAMES utf8mb4;

ALTER TABLE vps_calls
    DROP COLUMN IF EXISTS vps_query_cache;
