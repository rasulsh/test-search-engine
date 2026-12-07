<?php

declare(strict_types=1);

namespace App;

use PDO;
use Throwable;

/**
 * The intent map page's actions (M51, `?p=intents`, "نیت جستجو"): add, edit and delete an entry of
 * storage/intent_map.json ({@see IntentStore}: lock, stale check, backup, atomic write), preview and import
 * the candidates of pipeline/gen_intents.py, and the per-key test. One audit row per save
 * (`intent_map_save`, the keys only); a save that changes the file flushes the result cache and asks the
 * cron job for a warm-up ({@see AdminOps::refreshResults()}, reason `intent_map`). The result-cache key also
 * carries the file's version, so an entry written before the save is never served even when the flush fails.
 *
 * An entry is a normalized key (at most {@see IntentMap::MAX_KEY_WORDS} words) mapped to category ids of the
 * bundle's categories.json and / or tags that some live product carries; the panel writes ids, never names.
 */
final class AdminIntents
{
    public const SAVE = 'intents_save';
    public const DELETE = 'intents_delete';
    public const PREVIEW = 'intents_preview';
    public const IMPORT = 'intents_import';
    /** The reason the warm-up flag records after a save (WarmQueue). */
    public const WARM_REASON = 'intent_map';
    public const MAX_KEY_CHARS = 60;
    public const MAX_ITEMS = 20;
    /** A pasted candidate file larger than this is refused. */
    public const MAX_IMPORT_BYTES = 262144;
    public const MAX_IMPORT_ENTRIES = 500;
    /** admin_audit.detail holds 512 characters: list at most this many keys. */
    private const AUDIT_KEYS = 15;
    private const AUDIT_BUDGET = 400;

    private IntentStore $store;
    private Categories $categories;
    private ?Keyword $keyword = null;

    /** @param array<string, mixed> $config the loaded server config */
    public function __construct(
        private readonly array $config,
        private readonly PDO $pdo,
        private readonly Audit $audit,
        private readonly string $ip,
        ?IntentStore $store = null,
        ?Categories $categories = null,
        private readonly ?AdminOps $ops = null
    ) {
        $this->store = $store ?? IntentStore::fromConfig($config);
        $this->categories = $categories ?? Categories::fromDirectory((string) $config['paths']['data']);
    }

    public function store(): IntentStore
    {
        return $this->store;
    }

    public function categories(): Categories
    {
        return $this->categories;
    }

    /** The live map: the bundle's file with the panel's merged over it. */
    public function map(): IntentMap
    {
        return IntentMap::fromDirectory((string) $this->config['paths']['data'], $this->store->path());
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed> status: saved | deleted | imported | preview | invalid | rejected | stale | busy
     *         | io | nothing; errors (field => list of [code, args]), form (what was typed), preview (rows),
     *         version, and the refresh flags after a save that changed the file
     */
    public function handle(array $post): array
    {
        $action = (string) ($post['action'] ?? '');
        $version = (string) ($post['version'] ?? '');
        $result = ['status' => 'rejected', 'errors' => [], 'form' => [], 'preview' => null, 'version' => $version,
            'action' => $action];
        $current = $this->store->read()['entries'];

        if ($action === self::SAVE) {
            $ids = $post['cat'] ?? [];
            if (!is_array($ids) || !is_string($post['key'] ?? null) || !is_string($post['tags'] ?? '')) {
                return $result;
            }
            $form = [
                'key' => (string) $post['key'], 'original' => (string) ($post['original'] ?? ''),
                'cat' => array_values(array_filter(array_map('strval', $ids), 'ctype_digit')),
                'tags' => (string) ($post['tags'] ?? ''),
            ];
            $checked = $this->check($form['key'], array_map('intval', $form['cat']), self::splitTags($form['tags']));
            $result['form'] = $form;
            if ($checked['errors'] !== []) {
                return ['status' => 'invalid', 'errors' => $checked['errors']] + $result;
            }
            $next = $current;
            $original = IntentMap::key($form['original']);
            if ($original !== '' && $original !== $checked['key']) {
                unset($next[self::storedKey($current, $original)]);
            }
            unset($next[self::storedKey($next, $checked['key'])]);
            $next[$checked['key']] = $checked['entry'];

            return $this->write($next, $version, 'saved', [$checked['key']]) + $result;
        }
        if ($action === self::DELETE) {
            $key = IntentMap::key((string) ($post['key'] ?? ''));
            $stored = self::storedKey($current, $key);
            if ($key === '' || !isset($current[$stored])) {
                return $result;
            }
            $next = $current;
            unset($next[$stored]);

            return $this->write($next, $version, 'deleted', [$key]) + $result;
        }
        if ($action === self::PREVIEW || $action === self::IMPORT) {
            $json = (string) ($post['json'] ?? '');
            $result['form'] = ['json' => $json];
            $preview = $this->preview($json);
            if ($preview === null) {
                return ['status' => 'invalid', 'errors' => ['json' => [['bad_json', []]]]] + $result;
            }
            $result['preview'] = $preview;
            if ($action === self::PREVIEW) {
                return ['status' => 'preview'] + $result;
            }
            $accepted = $post['accept'] ?? [];
            if (!is_array($accepted)) {
                return $result;
            }
            $accepted = array_flip(array_map(static fn (mixed $k): string => IntentMap::key((string) $k), $accepted));
            $next = $current;
            $keys = [];
            foreach ($preview as $row) {
                if ($row['errors'] === [] && isset($accepted[$row['key']])) {
                    unset($next[self::storedKey($next, $row['key'])]);
                    $next[$row['key']] = $row['entry'];
                    $keys[] = $row['key'];
                }
            }
            if ($keys === []) {
                return ['status' => 'nothing'] + $result;
            }

            return $this->write($next, $version, 'imported', $keys) + $result;
        }

        return $result;
    }

    /**
     * One entry checked as the page saves it.
     *
     * @param list<int> $ids category ids
     * @param list<string> $tags tag names as typed
     * @return array{key: string, entry: array{category_ids?: list<int>, tags?: list<string>},
     *     errors: array<string, list<array{0: string, 1: list<string>}>>}
     */
    public function check(string $rawKey, array $ids, array $tags): array
    {
        $errors = [];
        $key = IntentMap::key($rawKey);
        if ($key === '') {
            $errors['key'][] = ['key_empty', []];
        } elseif (count(Tokenizer::split($key)) > IntentMap::MAX_KEY_WORDS || mb_strlen($key) > self::MAX_KEY_CHARS) {
            $errors['key'][] = ['key_long', [(string) IntentMap::MAX_KEY_WORDS]];
        }
        $ids = array_values(array_unique($ids));
        $unknown = array_values(array_filter($ids, fn (int $id): bool => !$this->categories->has($id)));
        if ($unknown !== []) {
            $errors['cat'][] = ['unknown_category', [implode(', ', $unknown)]];
        }
        $names = [];
        foreach ($tags as $tag) {
            $name = IntentMap::key($tag);
            if ($name !== '') {
                $names[$name] = true;
            }
        }
        $names = array_map('strval', array_keys($names));
        $missing = array_values(array_filter($names, fn (string $name): bool => !$this->tagExists($name)));
        if ($missing !== []) {
            $errors['tags'][] = ['unknown_tag', [implode('، ', $missing)]];
        }
        if (count($ids) > self::MAX_ITEMS || count($names) > self::MAX_ITEMS) {
            $errors['cat'][] = ['too_many', [(string) self::MAX_ITEMS]];
        }
        if ($ids === [] && $names === []) {
            $errors['cat'][] = ['empty_entry', []];
        }
        sort($ids);
        $entry = array_filter(['category_ids' => $ids, 'tags' => $names], static fn (array $v): bool => $v !== []);

        return ['key' => $key, 'entry' => $entry, 'errors' => $errors];
    }

    /**
     * The candidate file (gen_intents.py, or any intent map) as preview rows: every entry checked like a save,
     * category names mapped to ids through categories.json. Null when the text is not an intent map.
     *
     * @return list<array{key: string, entry: array<string, list<int|string>>,
     *     errors: array<string, list<array{0: string, 1: list<string>}>>, replaces: bool}>|null
     */
    public function preview(string $json): ?array
    {
        if (strlen($json) > self::MAX_IMPORT_BYTES) {
            return null;
        }
        $parsed = IntentMap::parse($json);
        if ($parsed === null || $parsed === [] || count($parsed) > self::MAX_IMPORT_ENTRIES) {
            return null;
        }
        $live = $this->map()->entries();
        $rows = [];
        $seen = [];
        foreach ($parsed as $key => $entry) {
            $names = array_map([IntentMap::class, 'key'], $entry['category'] ?? []);
            $known = $this->categories->idsFor($names);
            $ids = array_merge($entry['category_ids'] ?? [], $known['ids']);
            $checked = $this->check((string) $key, $ids, $entry['tags'] ?? []);
            if ($known['unknown'] !== []) {
                $checked['errors']['cat'][] = ['unknown_category', [implode('، ', $known['unknown'])]];
            }
            if ($checked['key'] !== '' && isset($seen[$checked['key']])) {
                $checked['errors']['key'][] = ['duplicate', []];
            }
            $seen[$checked['key']] = true;
            $rows[] = $checked + ['replaces' => isset($live[$checked['key']])];
        }

        return $rows;
    }

    /**
     * What the search does with a key: the intent map's answer and the first products the full search returns
     * for it (the tester's controller: no log row, no result cache).
     *
     * @return array{key: string, resolved: array<string, list<int|string>>, ids: list<int>,
     *     rows: list<array<string, mixed>>, titles: array<int, string>, error: bool}
     */
    public function test(string $rawKey, int $show = 10): array
    {
        $key = IntentMap::key($rawKey);
        $resolved = $this->map()->resolve($key, max(1, (int) $this->config['search']['intent_max_terms']));
        $out = ['key' => $key, 'resolved' => $resolved, 'ids' => [], 'rows' => [], 'titles' => [], 'error' => false];
        if ($key === '') {
            return $out;
        }
        try {
            $found = SearchController::fromConfig($this->pdo, $this->config, null, null, false)
                ->search(['q' => $key, 'limit' => GoldenEval::STOREFRONT_DEPTH], true);
            $out['ids'] = array_slice($found['product_ids'], 0, $show);
            $out['rows'] = array_slice($found['debug']['results'] ?? [], 0, $show);
            $details = (new ProductDetails($this->pdo, (string) $this->config['db']['products_table']))
                ->fetch($out['ids']);
            $out['titles'] = array_column($details, 'title', 'id');
        } catch (Throwable $e) {
            error_log('admin intents test: ' . $e->getMessage());
            $out['error'] = true;
        }

        return $out;
    }

    /** @return list<string> tags as typed: one per line, or separated by commas */
    public static function splitTags(string $text): array
    {
        return array_values(array_filter(
            array_map('trim', preg_split('/[\r\n,،]+/u', $text) ?: []),
            static fn (string $tag): bool => $tag !== ''
        ));
    }

    /**
     * The flush / warm-up outcome of a save as text ('' when there was none): the category page's wording.
     *
     * @param array<string, mixed> $refresh
     */
    public static function refreshText(array $refresh): string
    {
        return AdminCategories::refreshText($refresh);
    }

    /**
     * The query string the page redirects to after a save.
     *
     * @param array<string, mixed> $result handle()'s answer with status saved, deleted or imported
     */
    public static function redirectQuery(array $result): string
    {
        $query = 'p=intents&saved=' . $result['status'];
        if (array_key_exists('cache_flushed', $result)) {
            $query .= '&flushed=' . ($result['cache_flushed'] ? '1' : '0');
        }

        return $query . (($result['warm_requested'] ?? false) === true ? '&warm=1' : '')
            . (isset($result['count']) ? '&n=' . (int) $result['count'] : '');
    }

    /** True when some live product carries this normalized tag phrase (whole words; Keyword::intentHits). */
    private function tagExists(string $name): bool
    {
        $this->keyword ??= SearchController::keywordFromConfig($this->pdo, $this->config, null);

        return $this->keyword->intentHits([], [$name], 1) !== [];
    }

    /**
     * The stored key under which $key lives (a hand-edited file may hold it in another spelling), else $key.
     *
     * @param array<string, mixed> $entries
     */
    private static function storedKey(array $entries, string $key): string
    {
        foreach (array_keys($entries) as $stored) {
            if (IntentMap::key((string) $stored) === $key) {
                return (string) $stored;
            }
        }

        return $key;
    }

    /**
     * @param array<string, array<string, list<int|string>>> $next
     * @param list<string> $keys the keys this save touches
     * @return array<string, mixed>
     */
    private function write(array $next, string $version, string $status, array $keys): array
    {
        $before = $this->store->read();
        try {
            $new = $this->store->save($next, $version);
        } catch (SettingsStoreException $e) {
            return ['status' => in_array($e->reason(), ['stale', 'busy'], true) ? $e->reason() : 'io'];
        }
        $changed = $new !== $before['version'];
        $refresh = $changed && $this->ops !== null ? $this->ops->refreshResults(self::WARM_REASON) : [];
        if ($changed) {
            // admin_audit.detail holds 512 characters and cuts there: as many keys as fit well within it.
            $listed = array_slice($keys, 0, self::AUDIT_KEYS);
            do {
                $detail = (string) json_encode([
                    'op' => $status,
                    'total' => count($keys),
                    'keys' => $listed,
                    'entries' => count($next),
                ] + $refresh, JSON_UNESCAPED_UNICODE);
            } while (mb_strlen($detail) > self::AUDIT_BUDGET && array_pop($listed) !== null);
            $this->audit->write($this->ip, Audit::INTENT_MAP_SAVE, $detail);
        }

        return ['status' => $status, 'version' => $new, 'count' => count($keys)] + $refresh;
    }
}
