<?php

declare(strict_types=1);

namespace App;

use PDO;
use PDOException;
use Throwable;

/**
 * Writes one row per PHP -> VPS call to vps_calls (db/migrations/2026-11-03_vps_calls.sql), the evidence
 * behind the admin panel's VPS page. Only cache misses reach the VPS, so a row per call is cheap.
 *
 * Fail-soft by construction: record() never throws and never changes what /search returns; a failed
 * insert (a missing table, a full disk) is one error_log line. Timestamps are UTC. Retention is purged
 * on a small share of the writes (a bounded DELETE on idx_ts), so no write pays for it every time.
 * The table name is fixed: this feature has one config key, vps.log_retention_days.
 *
 * M52 adds `vps_query_cache` (db/migrations/2026-12-08_vps_calls_query_cache.sql). A table without it (42S22) still
 * gets every row, without that field: the first such failure switches this instance to the older column list.
 */
final class VpsCallLog
{
    public const TABLE = 'vps_calls';
    public const KINDS = ['search', 'reload', 'probe'];
    public const OUTCOMES = ['ok', 'timeout', 'unreachable', 'http_error', 'bad_body', 'not_configured', 'skipped'];
    /** live = a real call; cache / stale are for a later raw-response cache; none = no call was made. */
    public const SOURCES = ['live', 'cache', 'stale', 'none'];

    private const ERROR_LIMIT = 200;
    private const QUERY_LIMIT = 120;
    private const PURGE_BATCH = 500;
    /** Columns added after the table's first release, dropped from the insert when the table lacks them. */
    private const OPTIONAL_COLUMNS = ['vps_query_cache'];

    private bool $legacyTable = false;

    /**
     * @param int $purgeOneIn one write in this many also purges old rows (1 = every write; tests)
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly int $retentionDays,
        private readonly int $purgeOneIn = 50
    ) {
    }

    /**
     * @param array{
     *     kind: string,
     *     outcome: string,
     *     source?: string,
     *     http_status?: ?int,
     *     duration_ms?: ?int,
     *     namelookup_ms?: ?int,
     *     connect_ms?: ?int,
     *     appconnect_ms?: ?int,
     *     ttfb_ms?: ?int,
     *     timeout_ms?: ?int,
     *     error?: ?string,
     *     response_bytes?: ?int,
     *     neighbours?: ?int,
     *     request_id?: ?string,
     *     vps_queue_ms?: ?float,
     *     vps_embed_ms?: ?float,
     *     vps_search_ms?: ?float,
     *     vps_took_ms?: ?float,
     *     vps_inflight?: ?int,
     *     normalized_q?: ?string,
     *     sent_differs?: bool,
     *     sent_hash?: ?string,
     *     vps_query_cache?: ?bool
     * } $call
     */
    public function record(array $call): void
    {
        try {
            $query = $call['normalized_q'] ?? null;
            if ($query !== null) {
                // The same privacy rule as search_logs: a long paste or a phone-like number is not stored.
                $query = mb_strlen($query) > Logger::MASK_LONG_QUERY
                    ? Logger::LONG_PLACEHOLDER
                    : mb_substr(Logger::maskDigits($query), 0, self::QUERY_LIMIT);
            }
            $error = $call['error'] ?? null;
            $row = [
                'kind' => in_array($call['kind'], self::KINDS, true) ? $call['kind'] : 'search',
                'outcome' => in_array($call['outcome'], self::OUTCOMES, true) ? $call['outcome'] : 'unreachable',
                'source' => in_array($call['source'] ?? '', self::SOURCES, true) ? $call['source'] : 'live',
                'http_status' => $call['http_status'] ?? null,
                'duration_ms' => $call['duration_ms'] ?? null,
                'namelookup_ms' => $call['namelookup_ms'] ?? null,
                'connect_ms' => $call['connect_ms'] ?? null,
                'appconnect_ms' => $call['appconnect_ms'] ?? null,
                'ttfb_ms' => $call['ttfb_ms'] ?? null,
                'timeout_ms' => $call['timeout_ms'] ?? null,
                'error' => $error === null || $error === '' ? null : mb_substr($error, 0, self::ERROR_LIMIT),
                'response_bytes' => $call['response_bytes'] ?? null,
                'neighbours' => $call['neighbours'] ?? null,
                'request_id' => $call['request_id'] ?? null,
                'vps_queue_ms' => $call['vps_queue_ms'] ?? null,
                'vps_embed_ms' => $call['vps_embed_ms'] ?? null,
                'vps_search_ms' => $call['vps_search_ms'] ?? null,
                'vps_took_ms' => $call['vps_took_ms'] ?? null,
                'vps_inflight' => $call['vps_inflight'] ?? null,
                'normalized_q' => $query,
                'sent_differs' => ($call['sent_differs'] ?? false) ? 1 : 0,
                'sent_hash' => isset($call['sent_hash']) ? mb_substr((string) $call['sent_hash'], 0, 8) : null,
                'vps_query_cache' => isset($call['vps_query_cache']) ? (int) (bool) $call['vps_query_cache'] : null,
            ];
            try {
                $this->insert($row);
            } catch (PDOException $e) {
                if ($this->legacyTable || $e->getCode() !== '42S22') {
                    throw $e;
                }
                $this->legacyTable = true;
                $this->insert($row);
            }
            if ($this->purgeOneIn <= 1 || random_int(1, $this->purgeOneIn) === 1) {
                $this->purge();
            }
        } catch (Throwable $e) {
            error_log('vps_calls: could not record a call (' . get_class($e) . ')');
        }
    }

    /** @param array<string, mixed> $row */
    private function insert(array $row): void
    {
        if ($this->legacyTable) {
            $row = array_diff_key($row, array_flip(self::OPTIONAL_COLUMNS));
        }
        $columns = array_keys($row);
        $this->pdo->prepare(
            'INSERT INTO ' . self::TABLE . ' (ts, ' . implode(', ', $columns) . ') VALUES (UTC_TIMESTAMP(), :'
            . implode(', :', $columns) . ')'
        )->execute($row);
    }

    /**
     * A search whose semantic tier was not called by design (`reason`: not_configured, disabled, empty_query):
     * one row, so "skipped" is told apart from "failed". Same fail-soft rules as record().
     */
    public function skipped(string $reason, string $normalizedQuery): void
    {
        $this->record([
            'kind' => 'search', 'outcome' => 'skipped', 'source' => 'none', 'error' => $reason,
            'normalized_q' => $normalizedQuery,
        ]);
    }

    /** Deletes up to a batch of rows older than the retention; returns how many went. */
    public function purge(): int
    {
        $days = max(1, $this->retentionDays);

        return (int) $this->pdo->exec(
            'DELETE FROM ' . self::TABLE . " WHERE ts < UTC_TIMESTAMP() - INTERVAL {$days} DAY LIMIT "
            . self::PURGE_BATCH
        );
    }
}
