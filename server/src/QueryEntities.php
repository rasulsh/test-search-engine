<?php

declare(strict_types=1);

namespace App;

/**
 * Brand and platform recognition for a query (M44).
 *
 * The bundle's entities.json holds the catalog's brands (normalized product `brand` values) and a short
 * seed list of gaming platforms ("ps4": its spellings). At query time a query phrase is a brand when it is
 * one, or when the owner's alias group it belongs to holds one ("شیامی" = "شیائومی" = "xiaomi"); a platform
 * likewise through the aliases of the seed spellings. Matching is by whole token phrases, longest first, over
 * the query and its alias variants.
 *
 * {@see statuses()} then tells, per candidate product, whether it carries the recognized brand / platform
 * (+1), another one (-1), or none (0). A dimension is active only when at least one candidate carries the
 * recognized entity: with no product of the brand among the candidates there is nothing to prefer, and the
 * other brands stay as they are (the caller reports the brand as asked for but unmatched). The Ranker turns
 * the statuses into a boost, a demotion and the loss of the floor exemption; {@see reorder()} is the
 * keyword-only equivalent.
 *
 * A brand the catalog also uses as a colour or product-line word ("blue", "astro", flagged `ambiguous` in
 * entities.json, or listed in `search.brand_blocklist`) is recognized only when the whole query (stopwords
 * aside) is that brand alone; a blocklisted name is never recognized (v2 of the file; v1 has no flags).
 *
 * Condition (owner's rule): entities.json may carry `used`, the ids of the products whose name or meta_title
 * says "کارکرده". A query naming the used condition ("کارکرده", "کار کرده", "دست دوم", "used", "second hand",
 * "secondhand") lifts the used products and lowers the others; one naming the new condition ("آکبند",
 * "sealed" only: "new" / "نو" are ordinary title words) lowers the used ones; a query with no condition word
 * lowers the used ones too (the default product is new). Without `used` (or with search.condition_enabled
 * off) there is no condition data and this dimension does nothing.
 */
final class QueryEntities
{
    public const FILE = 'entities.json';
    public const VERSION = 2;
    /** File versions the reader accepts: 1 has no `ambiguous` flags. */
    public const ACCEPTED_VERSIONS = [1, 2];

    /** Condition words; normalized at use. "new" / "نو" are deliberately absent. */
    private const USED_TERMS = ['کارکرده', 'کار کرده', 'دست دوم', 'used', 'second hand', 'secondhand'];
    private const NEW_TERMS = ['آکبند', 'sealed'];

    /** @var array<string, array{
     *     brands: list<string>, ambiguous: list<string>, platforms: array<string, list<string>>, used?: list<int>
     * }> by file identity */
    private static array $cache = [];

    /** @var array<string, true> brand phrase => true */
    private array $brands = [];
    /** @var array<string, true> brand phrases recognized only when they are the whole query */
    private array $ambiguous = [];
    /** @var array<string, true> stopword tokens, ignored when deciding that a brand is the whole query */
    private array $stopwords = [];
    /** @var array<string, string> platform spelling (phrase) => platform key, aliases included */
    private array $platformTerms = [];
    /** @var array<string, list<string>> platform key => its spellings, aliases included */
    private array $platformPhrases = [];
    private int $longest = 1;
    private ?Synonyms $synonyms;
    /** @var array<int, true>|null used product ids; null = no condition data */
    private ?array $used;
    /** @var array<string, string> condition phrase => 'used' | 'new' */
    private array $conditionTerms = [];

    /**
     * @param list<string> $brands normalized brand names
     * @param array<string, list<string>> $platforms platform key => spellings
     * @param list<string> $ambiguous brand names flagged ambiguous by the build
     * @param string $brandBlocklist `search.brand_blocklist`: comma separated names never recognized as brands
     * @param string $stopwordsCsv `search.stopwords`
     * @param list<int>|null $used ids of the used products; null = no condition data (the condition is ignored)
     */
    public function __construct(
        array $brands,
        array $platforms,
        ?Synonyms $synonyms = null,
        array $ambiguous = [],
        string $brandBlocklist = '',
        string $stopwordsCsv = '',
        ?array $used = null
    ) {
        $this->used = $used === null ? null : array_fill_keys($used, true);
        foreach (['used' => self::USED_TERMS, 'new' => self::NEW_TERMS] as $condition => $terms) {
            foreach ($terms as $term) {
                $this->conditionTerms[implode(' ', Tokenizer::split(Normalizer::normalize($term)))] = $condition;
            }
        }
        $blocked = array_flip(self::phrases($brandBlocklist));
        foreach ($brands as $brand) {
            $phrase = implode(' ', Tokenizer::split(Normalizer::normalize($brand)));
            if (mb_strlen($phrase) >= 2 && !ctype_digit($phrase) && !isset($blocked[$phrase])) {
                $this->brands[$phrase] = true;
                $this->longest = max($this->longest, count(explode(' ', $phrase)));
            }
        }
        foreach ($ambiguous as $brand) {
            $this->ambiguous[implode(' ', Tokenizer::split(Normalizer::normalize($brand)))] = true;
        }
        foreach (explode(',', $stopwordsCsv) as $word) {
            foreach (Tokenizer::split(Normalizer::normalize($word)) as $token) {
                $this->stopwords[$token] = true;
            }
        }
        foreach ($platforms as $key => $spellings) {
            foreach ($spellings as $spelling) {
                $phrase = implode(' ', Tokenizer::split(Normalizer::normalize($spelling)));
                if ($phrase === '') {
                    continue;
                }
                foreach (array_merge([$phrase], $synonyms?->alternativesOf($phrase) ?? []) as $term) {
                    $this->platformTerms[$term] ??= (string) $key;
                    $this->platformPhrases[(string) $key][$term] = $term;
                    $this->longest = max($this->longest, count(explode(' ', $term)));
                }
            }
        }
        $this->platformPhrases = array_map('array_values', $this->platformPhrases);
        $this->synonyms = $synonyms;
    }

    /** @return list<string> the normalized phrases of a comma separated list */
    private static function phrases(string $csv): array
    {
        $out = [];
        foreach (explode(',', $csv) as $item) {
            $phrase = implode(' ', Tokenizer::split(Normalizer::normalize($item)));
            if ($phrase !== '') {
                $out[] = $phrase;
            }
        }

        return $out;
    }

    /**
     * The entities of the bundle in $dataDir; a missing or unreadable file means none (/reload validates a
     * present one). The parsed file is cached per worker by its identity; the alias group lookups use
     * $synonyms, which changes with the owner's alias file.
     */
    public static function fromDirectory(
        string $dataDir,
        ?Synonyms $synonyms = null,
        string $brandBlocklist = '',
        string $stopwordsCsv = '',
        bool $conditionEnabled = true
    ): self {
        $path = $dataDir . '/' . self::FILE;
        clearstatcache(true, $path);
        $stat = @stat($path);
        $key = $stat === false ? '-' : $path . ':' . $stat['ino'] . ':' . $stat['size'] . ':' . $stat['mtime'];
        if (!isset(self::$cache[$key])) {
            $json = is_file($path) ? @file_get_contents($path) : false;
            self::$cache = []; // only the live bundle's entry is worth keeping
            $empty = ['brands' => [], 'ambiguous' => [], 'platforms' => []];
            self::$cache[$key] = ($json === false ? null : self::parse($json)) ?? $empty;
        }

        $file = self::$cache[$key];

        return new self(
            $file['brands'],
            $file['platforms'],
            $synonyms,
            $file['ambiguous'],
            $brandBlocklist,
            $stopwordsCsv,
            $conditionEnabled ? ($file['used'] ?? null) : null
        );
    }

    /** Drop the cached file (POST /reload, after the swap). */
    public static function clearCache(): void
    {
        self::$cache = [];
    }

    /**
     * Parse the file: {"version": 2, "brands": [{"name": "xiaomi", "count": 14, "ambiguous"?: true}, ...],
     * "platforms": {"ps4": ["ps4", "playstation 4"], ...}, "used"?: [12, 40, ...]}. `used` is optional (a file
     * without it has no condition data; the result then has no `used` key). Null when the JSON or its shape is
     * invalid.
     *
     * @return array{
     *     brands: list<string>, ambiguous: list<string>, platforms: array<string, list<string>>, used?: list<int>
     * }|null
     */
    public static function parse(string $json): ?array
    {
        $data = json_decode($json, true);
        if (
            !is_array($data) || !in_array($data['version'] ?? null, self::ACCEPTED_VERSIONS, true)
            || !is_array($data['brands'] ?? null) || !array_is_list($data['brands'])
            || !is_array($data['platforms'] ?? null)
        ) {
            return null;
        }
        $brands = [];
        $ambiguous = [];
        foreach ($data['brands'] as $brand) {
            if (
                !is_array($brand) || !is_string($brand['name'] ?? null) || !is_int($brand['count'] ?? null)
                || (isset($brand['ambiguous']) && !is_bool($brand['ambiguous']))
            ) {
                return null;
            }
            $brands[] = $brand['name'];
            if (($brand['ambiguous'] ?? false) === true) {
                $ambiguous[] = $brand['name'];
            }
        }
        $platforms = [];
        foreach ($data['platforms'] as $key => $spellings) {
            if (!is_string($key) || !is_array($spellings) || !array_is_list($spellings)) {
                return null;
            }
            foreach ($spellings as $spelling) {
                if (!is_string($spelling)) {
                    return null;
                }
            }
            $platforms[$key] = $spellings;
        }

        $parsed = ['brands' => $brands, 'ambiguous' => $ambiguous, 'platforms' => $platforms];
        if (array_key_exists('used', $data)) {
            if (!is_array($data['used']) || !array_is_list($data['used'])) {
                return null;
            }
            foreach ($data['used'] as $id) {
                if (!is_int($id)) {
                    return null;
                }
            }
            $parsed['used'] = $data['used'];
        }

        return $parsed;
    }

    public function isEmpty(): bool
    {
        return $this->brands === [] && $this->platformTerms === [] && $this->used === null;
    }

    /** True when the bundle carries `used` and the condition is enabled. */
    public function hasCondition(): bool
    {
        return $this->used !== null;
    }

    /**
     * The condition a query names: 'used', 'new' or null. A phrase of the literal token list; a used term wins
     * over a new one.
     *
     * @param list<string> $tokens
     * @return array{0: ?string, 1: list<string>} the condition and the tokens of the phrases that named it
     */
    private function condition(array $tokens): array
    {
        $found = [];
        $count = count($tokens);
        for ($start = 0; $start < $count; $start++) {
            for ($length = min(2, $count - $start); $length > 0; $length--) {
                $slice = array_slice($tokens, $start, $length);
                $condition = $this->conditionTerms[implode(' ', $slice)] ?? null;
                if ($condition !== null) {
                    $found[$condition] = array_merge($found[$condition] ?? [], $slice);
                    $start += $length - 1;
                    break;
                }
            }
        }
        $named = isset($found['used']) ? 'used' : (isset($found['new']) ? 'new' : null);

        return [$named, array_values(array_unique(array_merge($found['used'] ?? [], $found['new'] ?? [])))];
    }

    /**
     * The brands and platforms a query names, from its tokens and the alias variants of them, and `rest`:
     * the words of the query that are not that brand / platform ("مانیتور" in "مانیتور شیامی").
     *
     * `typed` is the subset of `brands` the shopper wrote: the brand phrase, or an alias of it, in the literal
     * query. A brand reached only through a platform term or a generic word ("گیفت کارت") is not typed.
     * A publisher-suffix brand ("... studios") is dropped when the query names a platform.
     * `condition` is 'used' / 'new' when the literal query names it (only with condition data), else null; its
     * words are not part of `rest`.
     *
     * @param list<list<string>> $variants the query's token lists, the literal one first
     * @param (callable(string): bool)|null $isGeneric true for a phrase made only of generic words
     * @return array{
     *     brands: list<string>, typed: list<string>, ambiguous: list<string>,
     *     platforms: list<string>, rest: list<string>, condition: ?string
     * }
     */
    public function recognize(array $variants, ?callable $isGeneric = null): array
    {
        $brands = [];
        $typed = [];
        $ambiguousHit = [];
        $platforms = [];
        $rest = null;
        [$condition, $conditionTokens] = $this->hasCondition() ? $this->condition($variants[0] ?? []) : [null, []];
        foreach ($variants as $index => $tokens) {
            $count = count($tokens);
            $whole = implode(' ', array_filter($tokens, fn (string $t): bool => !isset($this->stopwords[$t])));
            $outside = [];
            $any = false;
            for ($start = 0; $start < $count;) {
                $matched = 0;
                for ($length = min($this->longest, $count - $start); $length > 0 && $matched === 0; $length--) {
                    $phrase = implode(' ', array_slice($tokens, $start, $length));
                    $found = false;
                    $viaAlias = isset($this->platformTerms[$phrase]) || ($isGeneric !== null && $isGeneric($phrase));
                    foreach (array_merge([$phrase], $this->synonyms?->alternativesOf($phrase) ?? []) as $term) {
                        if (isset($this->brands[$term]) && (!isset($this->ambiguous[$term]) || $phrase === $whole)) {
                            $brands[$term] = true;
                            if (isset($this->ambiguous[$term])) {
                                $ambiguousHit[$term] = true;
                            }
                            $found = true;
                            if ($index === 0 && ($term === $phrase || !$viaAlias)) {
                                $typed[$term] = true;
                            }
                        }
                    }
                    if (isset($this->platformTerms[$phrase])) {
                        $platforms[$this->platformTerms[$phrase]] = true;
                        $found = true;
                    }
                    $matched = $found ? $length : 0;
                }
                if ($matched === 0) {
                    $outside[] = $tokens[$start];
                }
                $any = $any || $matched > 0;
                $start += max(1, $matched);
            }
            if ($any && $rest === null) {
                $rest = $outside;
            }
        }

        if ($platforms !== []) {
            $brands = array_filter(
                $brands,
                static fn ($_, $name): bool => !str_ends_with((string) $name, ' studios'),
                ARRAY_FILTER_USE_BOTH
            );
        }
        $typed = array_intersect_key($typed, $brands);

        return [
            'brands'    => array_map('strval', array_keys($brands)),
            'typed'     => array_map('strval', array_keys($typed)),
            'ambiguous' => array_map('strval', array_keys(array_intersect_key($ambiguousHit, $brands))),
            'platforms' => array_map('strval', array_keys($platforms)),
            'rest'      => array_values(array_diff($rest ?? [], $conditionTokens)),
            'condition' => $condition,
        ];
    }

    /**
     * Per candidate: +1 when it carries a recognized brand / platform, -1 when it carries another one
     * and none of the recognized, 0 when it names none. A dimension is `active` when some candidate is +1
     * and also holds the rest of the query (a Xiaomi phone does not answer "مانیتور شیامی": nothing of the
     * brand matches the rest, so the other brands' monitors keep their places).
     *
     * The `condition` dimension (+1 / -1 / 0, see the class comment) exists only when the bundle has condition data
     * and is then always active: it needs no candidate to carry anything.
     *
     * A candidate whose brand field is another brand but whose title, tags or category name the recognized brand
     * as a whole-word phrase (a Deadskull product filed under the manufacturer "سایر") is neutral (0), not -1.
     *
     * @param array{brands: list<string>, platforms: list<string>, rest?: list<string>, condition?: ?string} $recognized
     * @param array<int, array<string, mixed>> $signals product_id => normalized `brand`, `title`, `tags`, `category`
     * `brands` is the per recognized brand evidence over all candidates, independent of the rest of the query:
     * `carried` (a candidate's brand field is it) and `mentioned` (it is a whole-word phrase in a candidate's
     * title, tags or category). It never feeds the boost / demotion, only the "asked for, not stocked" report.
     *
     * @return array{
     *     active: array{brand: bool, platform: bool, condition?: bool},
     *     status: array<int, array{brand: int, platform: int, condition?: int}>,
     *     brands: array<string, array{carried: bool, mentioned: bool}>
     * }
     */
    public function statuses(array $recognized, array $signals): array
    {
        $brands = array_flip($recognized['brands']);
        $platforms = array_flip($recognized['platforms']);
        $active = ['brand' => false, 'platform' => false];
        if ($this->used !== null) {
            $active['condition'] = true;
        }
        $asked = $recognized['condition'] ?? null;
        $status = [];
        $evidence = [];
        foreach ($recognized['brands'] as $name) {
            $evidence[$name] = ['carried' => false, 'mentioned' => false];
        }
        foreach ($signals as $id => $signal) {
            $brand = 0;
            if ($brands !== []) {
                $name = implode(' ', Tokenizer::split((string) ($signal['brand'] ?? '')));
                $named = ' ' . implode(' ', Tokenizer::split(
                    ($signal['title'] ?? '') . ' ' . ($signal['tags'] ?? '') . ' ' . ($signal['category'] ?? '')
                )) . ' ';
                $mentionsRecognized = false;
                foreach ($evidence as $candidate => $_) {
                    $mentions = str_contains($named, ' ' . $candidate . ' ');
                    $mentionsRecognized = $mentionsRecognized || $mentions;
                    $evidence[$candidate]['carried'] = $evidence[$candidate]['carried'] || $name === $candidate;
                    $evidence[$candidate]['mentioned'] = $evidence[$candidate]['mentioned'] || $mentions;
                }
                $brand = $name === '' ? 0 : (isset($brands[$name]) ? 1 : ($mentionsRecognized ? 0 : -1));
            }
            $platform = 0;
            if ($platforms !== []) {
                $own = $this->platformsOf($signal);
                $platform = $own === [] ? 0 : (array_intersect_key($own, $platforms) !== [] ? 1 : -1);
            }
            if (($brand === 1 || $platform === 1) && $this->holdsRest($signal, $recognized['rest'] ?? [])) {
                $active['brand'] = $active['brand'] || $brand === 1;
                $active['platform'] = $active['platform'] || $platform === 1;
            }
            $status[(int) $id] = ['brand' => $brand, 'platform' => $platform];
            if ($this->used !== null) {
                $isUsed = isset($this->used[(int) $id]);
                $status[(int) $id]['condition'] = $asked === 'used' ? ($isUsed ? 1 : -1) : ($isUsed ? -1 : 0);
            }
        }

        return ['active' => $active, 'status' => $status, 'brands' => $evidence];
    }

    /**
     * Keyword-only order: candidates carrying the recognized entities first, the neutral ones next, the ones
     * carrying another brand / platform last; each group keeps its order. Nothing is dropped.
     *
     * @param list<int> $ids
     * @param array{
     *     active: array{brand: bool, platform: bool, condition?: bool},
     *     status: array<int, array{brand: int, platform: int, condition?: int}>
     * } $entity
     * @return list<int>
     */
    public static function reorder(array $ids, array $entity): array
    {
        $order = array_flip($ids);
        usort($ids, static fn (int $a, int $b): int =>
            [self::rank($a, $entity), $order[$a]] <=> [self::rank($b, $entity), $order[$b]]);

        return $ids;
    }

    /**
     * A product's group in {@see reorder()}: -1 carries what the query names (and nothing against it), 1 carries
     * something against it, 0 neither.
     *
     * @param array<string, mixed> $entity statuses()
     */
    public static function rank(int $id, array $entity): int
    {
        $positive = 0;
        $negative = 0;
        foreach (['brand', 'platform', 'condition'] as $dimension) {
            $value = ($entity['active'][$dimension] ?? false) ? ($entity['status'][$id][$dimension] ?? 0) : 0;
            $positive += $value > 0 ? 1 : 0;
            $negative += $value < 0 ? 1 : 0;
        }

        return $negative > 0 ? 1 : ($positive > 0 ? -1 : 0);
    }

    /**
     * True when every word of $rest starts a word of the product's title, tags, category or brand.
     *
     * @param array<string, mixed> $signal
     * @param list<string> $rest
     */
    private function holdsRest(array $signal, array $rest): bool
    {
        if ($rest === []) {
            return true;
        }
        $words = Tokenizer::split(
            ($signal['title'] ?? '') . ' ' . ($signal['tags'] ?? '') . ' ' . ($signal['category'] ?? '')
            . ' ' . ($signal['brand'] ?? '')
        );
        foreach ($rest as $token) {
            $found = false;
            foreach ($words as $word) {
                if (str_starts_with($word, $token)) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $signal
     * @return array<string, true> the platform keys the product's title, tags or category name
     */
    private function platformsOf(array $signal): array
    {
        $haystack = ' ' . implode(' ', Tokenizer::split(
            ($signal['title'] ?? '') . ' ' . ($signal['tags'] ?? '') . ' ' . ($signal['category'] ?? '')
        )) . ' ';
        $own = [];
        foreach ($this->platformPhrases as $key => $phrases) {
            foreach ($phrases as $phrase) {
                if (str_contains($haystack, ' ' . $phrase . ' ')) {
                    $own[$key] = true;
                    break;
                }
            }
        }

        return $own;
    }
}
