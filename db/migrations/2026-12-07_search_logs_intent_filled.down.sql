-- Rollback of 2026-12-07_search_logs_intent_filled.sql: drops the column (its data is lost).
-- Safe to run repeatedly. Apply: mysql search_db < db/migrations/2026-12-07_search_logs_intent_filled.down.sql

SET NAMES utf8mb4;

ALTER TABLE search_logs
  DROP COLUMN IF EXISTS intent_filled;
