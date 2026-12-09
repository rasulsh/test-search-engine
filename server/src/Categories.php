<?php

declare(strict_types=1);

namespace App;

/**
 * The bundle's categories.json (M50): every category id of the catalog export with its name and
 * product count, `[{"id": 12, "name": "...", "products": 3120}, ...]`. It lists the categories on the
 * panel's category priority page, turns a product's `category_ids` into its category names (so the
 * Ranker's category match is per category, not per joined text) and turns intent category names into
 * ids (Keyword::intentHits). A missing or unreadable file is an empty list: the features that need it
 * fall back to the joined names (a bundle from before M50). /reload rejects a present file that does
 * not parse. Since M53 an entry may carry `parent` (the parent category's name, from db_export.py's
 * `category_pairs`): the panel shows it beside a name two categories share ({@see labels()}).
 */
final class Categories
{
    public const FILE = 'categories.json';

    /** @var array<string, self> keyed by the file's identity */
    private static array $cache = [];

    /** @var array<int, array{id: int, name: string, products: int, parent?: string}> */
    private array $byId = [];
    /** @var array<int, string> id => normalized name (named categories only) */
    private array $normalized = [];
    /** @var array<string, list<int>> normalized name => ids */
    private array $idsByName = [];

    /** @param list<array{id: int, name: string, products: int, parent?: string}> $categories */
    public function __construct(array $categories)
    {
        foreach ($categories as $category) {
            $this->byId[$category['id']] = $category;
            $name = implode(' ', Tokenizer::split(Normalizer::normalize($category['name'])));
            if ($name !== '') {
                $this->normalized[$category['id']] = $name;
                $this->idsByName[$name][] = $category['id'];
            }
        }
        ksort($this->byId);
    }

    /** The bundle's file in $dataDir, cached per worker by the file's identity (a reload swap is seen). */
    public static function fromDirectory(string $dataDir): self
    {
        $path = $dataDir . '/' . self::FILE;
        clearstatcache(true, $path);
        $stat = @stat($path);
        $key = $stat === false ? '-' : $path . ':' . $stat['ino'] . ':' . $stat['size'] . ':' . $stat['mtime'];
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }
        $json = $stat === false ? false : @file_get_contents($path);
        self::$cache = [];

        return self::$cache[$key] = new self(($json === false ? null : self::parse($json)) ?? []);
    }

    /**
     * A JSON list of {id: positive int, name: string, products: int >= 0, parent?: string}, ids unique;
     * null otherwise.
     *
     * @return list<array{id: int, name: string, products: int, parent?: string}>|null
     */
    public static function parse(string $json): ?array
    {
        $data = json_decode($json, true);
        if (!is_array($data) || !array_is_list($data)) {
            return null;
        }
        $seen = [];
        $list = [];
        foreach ($data as $entry) {
            if (
                !is_array($entry) || !is_int($entry['id'] ?? null) || $entry['id'] < 1
                || !is_string($entry['name'] ?? null) || !is_int($entry['products'] ?? null)
                || $entry['products'] < 0 || isset($seen[$entry['id']])
                || (isset($entry['parent']) && !is_string($entry['parent']))
            ) {
                return null;
            }
            $seen[$entry['id']] = true;
            $item = ['id' => $entry['id'], 'name' => $entry['name'], 'products' => $entry['products']];
            if (($entry['parent'] ?? '') !== '') {
                $item['parent'] = $entry['parent'];
            }
            $list[] = $item;
        }

        return $list;
    }

    public function isEmpty(): bool
    {
        return $this->byId === [];
    }

    /** @return list<array{id: int, name: string, products: int, parent?: string}> sorted by id */
    public function all(): array
    {
        return array_values($this->byId);
    }

    /**
     * What the panel shows for each category (M53): its name, and when another category carries the
     * same name, the parent's name in parentheses ("لوازم جانبی (PS5)") or, without a parent, its id
     * ("لوازم جانبی (#104)"); '' for an unnamed category.
     *
     * @param list<array{id: int, name: string, products?: int, parent?: string}> $categories
     * @return array<int, string> id => label
     */
    public static function labels(array $categories): array
    {
        $named = array_filter(array_column($categories, 'name'), static fn (string $n): bool => $n !== '');
        $uses = array_count_values($named);
        $labels = [];
        foreach ($categories as $category) {
            $name = $category['name'];
            $parent = (string) ($category['parent'] ?? '');
            $labels[$category['id']] = $name === '' || ($uses[$name] ?? 0) < 2 ? $name
                : $name . ' (' . ($parent !== '' ? $parent : '#' . $category['id']) . ')';
        }

        return $labels;
    }

    public function has(int $id): bool
    {
        return isset($this->byId[$id]);
    }

    /**
     * The normalized names of the given category ids (unknown or unnamed ids are skipped).
     *
     * @param list<int> $ids
     * @return list<string>
     */
    public function names(array $ids): array
    {
        $names = [];
        foreach ($ids as $id) {
            if (isset($this->normalized[$id])) {
                $names[] = $this->normalized[$id];
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * The ids of the categories with these normalized names; a name no category carries is `unknown`.
     *
     * @param list<string> $names normalized names
     * @return array{ids: list<int>, unknown: list<string>}
     */
    public function idsFor(array $names): array
    {
        $ids = [];
        $unknown = [];
        foreach ($names as $name) {
            $key = implode(' ', Tokenizer::split($name));
            if (isset($this->idsByName[$key])) {
                array_push($ids, ...$this->idsByName[$key]);
            } else {
                $unknown[] = $name;
            }
        }

        return ['ids' => array_values(array_unique($ids)), 'unknown' => $unknown];
    }

    /**
     * Category ids of a products row's `category_ids` column ("12,40").
     *
     * @return list<int>
     */
    public static function parseIds(string $column): array
    {
        $ids = [];
        foreach (explode(',', $column) as $part) {
            $part = trim($part);
            if ($part !== '' && ctype_digit($part)) {
                $ids[] = (int) $part;
            }
        }

        return $ids;
    }
}
