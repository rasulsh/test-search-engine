<?php

declare(strict_types=1);

namespace App;

/**
 * Owner-curated map from an intent word or phrase to categories and / or tag names (M34), shipped in the
 * bundle as intent_map.json and, since M51, edited in the panel (server/storage/intent_map.json,
 * {@see IntentStore}):
 *
 *   {"کامیونی": {"category_ids": [12], "tags": ["truck simulator"]}}
 *   {"فرمون": {"category": ["لوازم جانبی گیمینگ"], "tags": ["فرمان بازی"]}}   (names: files from before M51)
 *
 * For a word the shopper types that is in none of the product's own fields ("کامیونی" for a truck
 * simulator), {@see resolve()} returns the mapped categories and tags; the Ranker then treats them as if
 * the query had named that category / tag, so its existing match boosts apply, and the search lists their
 * products when it found too few (the intent fill, M51; SearchController).
 *
 * The panel's file is merged over the bundle's: per key (normalized), the panel's entry wins whole.
 * Keys are matched as whole token sequences, never substrings. Everything is normalized on load
 * (idempotent on the pipeline's output) so an entry edited by hand on the server still matches the
 * normalized query.
 */
final class IntentMap
{
    public const FILE = 'intent_map.json';
    /** A key longer than this (in words) is not an intent word; the panel refuses it. */
    public const MAX_KEY_WORDS = 4;

    /** @var array<string, self> keyed by the files' identity */
    private static array $cache = [];

    /** @var array<string, array{categories: list<string>, tags: list<string>, ids: list<int>, source: string}> */
    private array $entries = [];
    private int $longestPhrase = 0;

    /**
     * @param array<string, array{category_ids?: list<int>, category?: list<string>, tags?: list<string>}> $entries
     *        the bundle's entries
     * @param array<string, array{category_ids?: list<int>, category?: list<string>, tags?: list<string>}> $panel
     *        the panel's entries: a key in both is the panel's
     */
    public function __construct(array $entries, array $panel = [])
    {
        foreach (['bundle' => $entries, 'panel' => $panel] as $source => $layer) {
            foreach ($layer as $phrase => $entry) {
                $key = self::key((string) $phrase);
                $categories = self::names($entry['category'] ?? []);
                $tags = self::names($entry['tags'] ?? []);
                $ids = array_values(array_unique(array_map('intval', $entry['category_ids'] ?? [])));
                if ($key === '' || ($categories === [] && $tags === [] && $ids === [])) {
                    continue;
                }
                $this->entries[$key] = ['categories' => $categories, 'tags' => $tags, 'ids' => $ids,
                    'source' => $source];
                $this->longestPhrase = max($this->longestPhrase, count(Tokenizer::split($key)));
            }
        }
    }

    /**
     * The map of the bundle in $dataDir, with the panel's file (when given) merged over it. A missing or
     * unreadable file is an empty layer (search must never fail on it: /reload validates the bundle's file,
     * the panel writes only valid ones). Cached per worker, keyed by both files' identity, so the reload swap
     * and a panel save are picked up unaided.
     */
    public static function fromDirectory(string $dataDir, ?string $panelFile = null): self
    {
        $path = $dataDir . '/' . self::FILE;
        $key = self::identity($path) . '|' . ($panelFile === null ? '' : self::identity($panelFile));
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }
        $read = static function (?string $file): array {
            $json = $file !== null && is_file($file) ? @file_get_contents($file) : false;

            return ($json === false ? null : self::parse($json)) ?? [];
        };
        self::$cache = []; // only the live files' entry is worth keeping

        return self::$cache[$key] = new self($read($path), $read($panelFile));
    }

    /** Drop the cached map (POST /reload, after the swap). */
    public static function clearCache(): void
    {
        self::$cache = [];
    }

    /**
     * Parse a file: a JSON object from term to {category_ids?: [int, ..], category?: [..], tags?: [..]} with
     * at least one of the three. Null when the JSON or its shape is invalid.
     *
     * @return array<string, array{category_ids?: list<int>, category?: list<string>, tags?: list<string>}>|null
     */
    public static function parse(string $json): ?array
    {
        $data = json_decode($json, true);
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            return null;
        }
        foreach ($data as $entry) {
            if (
                !is_array($entry) || $entry === []
                || array_diff(array_keys($entry), ['category_ids', 'category', 'tags']) !== []
            ) {
                return null;
            }
            foreach ($entry as $field => $values) {
                if (!is_array($values) || !array_is_list($values)) {
                    return null;
                }
                foreach ($values as $value) {
                    $ok = $field === 'category_ids' ? is_int($value) && $value > 0 : is_string($value);
                    if (!$ok) {
                        return null;
                    }
                }
            }
        }

        return $data;
    }

    /** The normalized form a key is matched in ('' for a key of no word). */
    public static function key(string $phrase): string
    {
        return implode(' ', Tokenizer::split(Normalizer::normalize($phrase)));
    }

    public function isEmpty(): bool
    {
        return $this->entries === [];
    }

    /**
     * Every entry, keyed by its normalized key, with where it comes from (`bundle` or `panel`).
     *
     * @return array<string, array{categories: list<string>, tags: list<string>, ids: list<int>, source: string}>
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /**
     * The categories (names and ids) and tag names mapped from every intent key found whole in the query,
     * left to right and longest first, from at most $maxTerms keys; `keys` lists the keys found.
     *
     * @return array{categories: list<string>, tags: list<string>, category_ids: list<int>, keys: list<string>}
     */
    public function resolve(string $normalizedQuery, int $maxTerms): array
    {
        $resolved = ['categories' => [], 'tags' => [], 'category_ids' => [], 'keys' => []];
        if ($this->entries === [] || $maxTerms < 1) {
            return $resolved;
        }
        $tokens = Tokenizer::split($normalizedQuery);
        $count = count($tokens);
        for ($start = 0; $start < $count && count($resolved['keys']) < $maxTerms;) {
            for ($length = min($this->longestPhrase, $count - $start); $length > 0; $length--) {
                $phrase = implode(' ', array_slice($tokens, $start, $length));
                if (isset($this->entries[$phrase])) {
                    break;
                }
            }
            if ($length === 0) {
                $start++;
                continue;
            }
            $resolved['keys'][] = $phrase;
            $entry = $this->entries[$phrase];
            foreach (['categories' => 'categories', 'tags' => 'tags', 'category_ids' => 'ids'] as $kind => $field) {
                $resolved[$kind] = array_values(array_unique(array_merge($resolved[$kind], $entry[$field])));
            }
            $start += $length;
        }

        return $resolved;
    }

    /**
     * @param list<string> $names
     * @return list<string> normalized, non-empty, unique
     */
    private static function names(array $names): array
    {
        $result = [];
        foreach ($names as $name) {
            $key = self::key((string) $name);
            if ($key !== '') {
                $result[$key] = true;
            }
        }

        return array_map('strval', array_keys($result));
    }

    private static function identity(string $path): string
    {
        clearstatcache(true, $path);
        $stat = @stat($path);

        return $stat === false ? '-' : $path . ':' . $stat['ino'] . ':' . $stat['size'] . ':' . $stat['mtime'];
    }
}
