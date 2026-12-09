<?php

declare(strict_types=1);

namespace App;

use PDO;
use PDOException;
use Throwable;

/**
 * POST /search flow.
 *
 * Tier 1 (always on): normalize, keyword search, and — only when the query has
 * fewer than `suggestMinResults` matches — try a keyboard-layout remap or spell
 * correction. A suggestion is offered only if it returns MORE keyword results
 * than the literal query; when the literal query matched nothing, its results
 * are served instead (`did_you_mean_applied`).
 *
 * Tier 2 (additive; M4, sourced from the VPS since M18): when a VPS vector
 * service is configured, the query text is sent to it server-to-server (the VPS
 * embeds it and runs the global cosine top-K) and neighbours below
 * `semanticMinScore` are dropped. Keyword hits and neighbours are then ranked
 * together by one blended relevance score and a combined floor (M20, see
 * Ranker); exact-SKU hits stay pinned on top and title (name) matches are
 * never dropped by the floor, only weak spec / description hits are. Tier 2 is purely additive — if
 * the VPS is not configured, unreachable, slow (timeout) or answers badly, the
 * request returns Tier 1 results, logs the degradation and never errors
 * (CLAUDE.md sec. 5). If neither tier yields anything the response is empty —
 * far neighbours never pad it.
 *
 * All terms (M16, require_all_terms): a multi-word query matches only products
 * holding every word (Keyword). When that finds nothing, even after the
 * keyboard-layout / spelling recovery, the best partial matches are served
 * instead, so the shopper still sees something. While the keyword hits do
 * hold every word, semantic-only neighbours are not appended: embeddings put
 * black keyboards and red mice close to "red keyboard", the one-word matches
 * the rule excludes. Semantic evidence still reorders those hits; single-word, SKU and partial-fallback
 * requests keep the additive neighbours.
 *
 * Soft AND and collapsed names (M23, Keyword): fewer than soft_and_min_results
 * full-coverage hits are topped up with partial-coverage ones, ranked below
 * them; they do not count as matches for the typo / layout recovery, so that
 * still runs, and an applied suggestion replaces them.
 *
 * M21: every request logs its suggestion and tier; `debug` (see search()) adds
 * a per-result score breakdown to the response, never to the log.
 *
 * Intent (M51): the owner's intent map (bundle file, panel file over it) maps a query word to categories and
 * tags. They feed the Ranker's match boosts, and when the final answer holds fewer than
 * `intentFillMinResults` products, their products are appended after the ranked rows (the intent fill),
 * ordered by category priority, stock and popularity. Without the semantic tier the category priority
 * reorders the keyword hits within their match band, as the hybrid ranker's factor would.
 *
 * Category intent (M52, off by default): the VPS also returns the category centroids nearest the query. When the
 * first scores at least `categoryIntentMinScore` and leads the second by at least `categoryIntentMargin`, that
 * category joins the query's intent exactly as an intent-map category would (match boost after the floor, intent
 * fill), unless the owner's category priority lowers it (factor < 1) or the bundle does not know the id.
 */
final class SearchController
{
    private Keyword $keyword;
    private ?Logger $logger;
    /** @var callable(): Speller */
    private $spellerFactory;
    /** @var callable(?string): string */
    private $normalize;
    private int $topIdsLimit;
    private ?VpsClient $vps;
    private ?VpsCallLog $callLog = null;
    /** The bundle's categories.json (M50): intent category names -> ids for intentHits. */
    private ?Categories $categories = null;
    private ?Ranker $ranker;
    /** @var null|callable(list<int>): array<int, array{stock: int, popularity: int}> */
    private $signalsProvider;
    private int $semanticTopK;
    private int $defaultLimit;
    private float $semanticMinScore;
    private int $suggestMinResults;
    private ?Cache $cache;
    private ?IntentMap $intentMap;
    private int $intentMaxTerms;
    private string $dataVersion;
    private int $queryMaxChars;
    private int $queryMaxTokens;
    private int $resultCap;
    private ?QueryEntities $entities;
    /** Set only by warm(): this search fills the cache and leaves the hit counters alone. */
    private bool $warming = false;
    private bool $forceMiss = false;
    private string $outcome = '';
    private bool $reachedVps = false;
    /** Intent fill (M51): fewer final products than this get the intent map's products appended; 0 = off. */
    private int $intentFillMinResults = 0;
    /** Category intent from the VPS centroids (M52); null = off. */
    private ?array $categoryIntent = null;

    /**
     * @param callable(): Speller $spellerFactory Built lazily (a catalog scan),
     *        so it only runs when the primary search returns nothing.
     * @param null|callable(list<int>): array<int, array{stock: int, popularity: int}> $signalsProvider
     *        Returns business signals keyed by product_id for the ids that EXIST
     *        in the products table; ids it omits are treated as absent, which is
     *        how a transient vector/table mismatch degrades (contract-tolerant
     *        reader). Required, with $vps and $ranker, to enable Tier 2.
     */
    public function __construct(
        Keyword $keyword,
        ?Logger $logger,
        callable $spellerFactory,
        ?callable $normalizer = null,
        int $topIdsLimit = 10,
        ?VpsClient $vps = null,
        ?Ranker $ranker = null,
        ?callable $signalsProvider = null,
        int $semanticTopK = 100,
        int $defaultLimit = 20,
        float $semanticMinScore = 0.4,
        int $suggestMinResults = 3,
        ?Cache $cache = null,
        ?IntentMap $intentMap = null,
        int $intentMaxTerms = 4,
        string $dataVersion = '',
        int $queryMaxChars = 100,
        int $queryMaxTokens = 8,
        int $resultCap = 300,
        ?QueryEntities $entities = null
    ) {
        $this->keyword = $keyword;
        $this->logger = $logger;
        $this->spellerFactory = $spellerFactory;
        $this->normalize = $normalizer ?? [Normalizer::class, 'normalize'];
        $this->topIdsLimit = max(1, $topIdsLimit);
        $this->vps = $vps;
        $this->ranker = $ranker;
        $this->signalsProvider = $signalsProvider;
        $this->semanticTopK = max(1, $semanticTopK);
        $this->defaultLimit = max(1, $defaultLimit);
        $this->semanticMinScore = $semanticMinScore;
        $this->suggestMinResults = max(1, $suggestMinResults);
        $this->cache = $cache;
        $this->intentMap = $intentMap;
        $this->intentMaxTerms = max(1, $intentMaxTerms);
        $this->dataVersion = $dataVersion;
        $this->queryMaxChars = $queryMaxChars;
        $this->queryMaxTokens = $queryMaxTokens;
        $this->resultCap = $resultCap;
        $this->entities = $entities;
    }

    /** The bundle's categories (M50): an intent category then matches every product in it by id. */
    public function withCategories(Categories $categories): self
    {
        $this->categories = $categories;

        return $this;
    }

    /** The intent fill threshold (M51, search.intent_fill_min_results); 0 turns it off. */
    public function withIntentFill(int $minResults): self
    {
        $this->intentFillMinResults = max(0, $minResults);

        return $this;
    }

    /**
     * The category intent from the VPS's category centroids (M52, search.category_intent_*): off unless $enabled.
     */
    public function withCategoryIntent(bool $enabled, float $minScore, float $margin): self
    {
        $this->categoryIntent = $enabled ? ['min_score' => $minScore, 'margin' => max(0.0, $margin)] : null;

        return $this;
    }

    /** Every PHP -> VPS call, and every search that skipped the tier by design, lands in vps_calls. */
    public function withCallLog(VpsCallLog $log): self
    {
        $this->callLog = $log;
        $this->vps?->recordTo($log);

        return $this;
    }

    /**
     * The production wiring shared by POST /search and the eval harness, so the
     * harness measures exactly the knobs /search serves. $config is a loaded
     * App\Config array, so every key is present.
     *
     * @param array<string, mixed> $config the server config array
     * @param VpsClient|null $vps replaces the client built from $config['vps'] (tests)
     * @param Cache|null $cache replaces the result cache built from $config['redis'] (tests)
     * @param bool $record false builds the controller the admin panel's tester uses: no log row and
     *        no result cache (read or write), so trying a query leaves no trace
     * @param bool $logSearches false writes no search_logs row but keeps the result cache (the warm-up tool)
     */
    public static function fromConfig(
        PDO $pdo,
        array $config,
        ?VpsClient $vps = null,
        ?Cache $cache = null,
        bool $record = true,
        bool $logSearches = true
    ): self {
        $search = $config['search'];
        $productsTable = $config['db']['products_table'];
        $maxDistance = (int) $search['suggest_max_distance'];
        $minFrequency = (int) $search['suggest_min_frequency'];

        $synonyms = self::synonymsFromConfig($config);
        $keyword = self::keywordFromConfig($pdo, $config, $synonyms);
        $entitiesOn = (bool) $search['entities_enabled']
            && ((float) $search['entity_boost'] > 0.0 || (float) $search['entity_demote'] > 0.0);
        // The bundle dictionary is cached per worker (and in APCu); the table scan
        // is only a fallback for a data directory without spellcheck.txt.
        $dictionaryPath = $config['paths']['data'] . '/' . Speller::DICTIONARY_FILE;
        $blocked = array_values(array_filter(array_map(
            static fn (string $word): string => Normalizer::normalize($word),
            explode(',', (string) $search['suggest_blocklist'])
        ), static fn (string $word): bool => $word !== ''));
        $spellerFactory = static fn (): Speller => (
            Speller::fromDictionary($dictionaryPath, null, $maxDistance, $minFrequency)
            ?? Speller::fromProducts($pdo, $productsTable, $maxDistance, $minFrequency)
        )->withExtraWords($synonyms->aliasTokens(), Speller::ALIAS_TOKEN_COUNT, $synonyms->version())
            ->withBlocked($blocked);

        // The signals provider both fetches business signals and acts as the
        // existence filter (ids it omits are treated as absent from the catalog).
        // The M21 match texts (normalized brand, category, tags) and the M50 category ids ride along;
        // a live table that predates them (42S22) gets the columns it has (fewer boosts / no priority).
        $categories = Categories::fromDirectory($config['paths']['data']);
        $columnSets = [', normalized_brand, normalized_category, normalized_tags, category_ids',
            ', normalized_brand, normalized_category, normalized_tags', ''];
        $level = 0;
        $table = Identifier::quote($productsTable);
        $signalsProvider = static function (array $ids) use ($pdo, $table, &$level, $columnSets, $categories): array {
            if ($ids === []) {
                return [];
            }
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            while (true) {
                try {
                    $stmt = $pdo->prepare('SELECT product_id, stock, popularity, normalized_title'
                        . $columnSets[$level] . " FROM {$table} WHERE product_id IN ({$placeholders})");
                    $stmt->execute(array_values($ids));
                    break;
                } catch (PDOException $e) {
                    if ($level >= count($columnSets) - 1 || $e->getCode() !== '42S22') {
                        throw $e;
                    }
                    $level++;
                }
            }
            $signals = [];
            foreach ($stmt as $row) {
                $signal = [
                    'stock'      => (int) $row['stock'],
                    'popularity' => (int) $row['popularity'],
                    'title'      => (string) $row['normalized_title'],
                ];
                if (isset($row['normalized_category'])) {
                    $signal += [
                        'brand'    => (string) $row['normalized_brand'],
                        'category' => (string) $row['normalized_category'],
                        'tags'     => (string) $row['normalized_tags'],
                    ];
                }
                if (isset($row['category_ids'])) {
                    $signal['category_ids'] = Categories::parseIds((string) $row['category_ids']);
                    $signal['categories'] = $categories->names($signal['category_ids']);
                }
                $signals[(int) $row['product_id']] = $signal;
            }

            return $signals;
        };
        $priority = (bool) $search['category_priority_enabled']
            ? CategoryPriority::fromConfig($config)->runtime() : ['factors' => [], 'version' => ''];
        $intentStore = IntentStore::fromConfig($config);
        $intentVersion = $intentStore->cacheVersion();

        $controller = new self(
            $keyword,
            $record && $logSearches ? new Logger(
                $pdo,
                $config['db']['search_logs_table'],
                (int) $config['log']['duplicate_seconds']
            ) : null,
            $spellerFactory,
            null,
            10,
            $vps ?? VpsClient::fromConfig($config['vps']),
            new Ranker(
                (float) $search['stock_boost'],
                (float) $search['popularity_boost'],
                (float) $search['keyword_weight'],
                (float) $search['semantic_weight'],
                (float) $search['min_relevance'],
                (float) $search['brand_match_boost'],
                (float) $search['category_match_boost'],
                (float) $search['tag_match_boost'],
                (int) $search['tag_match_min_tokens'],
                (int) $search['tail_cap'],
                $entitiesOn ? (float) $search['entity_boost'] : 0.0,
                $entitiesOn ? (float) $search['entity_demote'] : 0.0,
                $priority['factors']
            ),
            $signalsProvider,
            (int) $search['semantic_top_k'],
            (int) $search['default_limit'],
            (float) $search['semantic_min_score'],
            (int) $search['suggest_min_results'],
            $record ? ($cache ?? Cache::fromConfig($config)) : null,
            IntentMap::fromDirectory($config['paths']['data'], $intentStore->path()),
            (int) $search['intent_max_terms'],
            // The result-cache key carries every file a panel save changes, so no entry from before a save is served
            // even when the flush that follows a category priority / intent map save fails.
            $synonyms->version() . ((string) $search['brand_blocklist'] === ''
                ? '' : ':b' . substr(md5((string) $search['brand_blocklist']), 0, 8))
                . ($priority['version'] === '' ? '' : ':p' . $priority['version'])
                . ($intentVersion === '' ? '' : ':i' . $intentVersion)
                . ((string) $search['hint_blocklist'] === ''
                    ? '' : ':h' . substr(md5((string) $search['hint_blocklist']), 0, 8))
                . (!(bool) $search['category_intent_enabled'] ? '' : ':c' . substr(md5(json_encode([
                    (float) $search['category_intent_min_score'], (float) $search['category_intent_margin'],
                ])), 0, 8)),
            (int) $search['query_max_chars'],
            (int) $search['query_max_tokens'],
            (int) $search['result_cap'],
            $entitiesOn ? QueryEntities::fromDirectory(
                $config['paths']['data'],
                $synonyms,
                (string) $search['brand_blocklist'],
                (string) $search['stopwords'],
                (bool) $search['condition_enabled']
            ) : null
        );

        $controller->withCategories($categories)->withIntentFill((int) $search['intent_fill_min_results'])
            ->withCategoryIntent(
                (bool) $search['category_intent_enabled'],
                (float) $search['category_intent_min_score'],
                (float) $search['category_intent_margin']
            );

        return $record
            ? $controller->withCallLog(new VpsCallLog($pdo, (int) $config['vps']['log_retention_days']))
            : $controller;
    }

    /**
     * The bundle's synonyms plus the owner's aliases, read from the live alias file
     * (server/storage/aliases.json once seeded, else the bundle's own).
     *
     * @param array<string, mixed> $config the server config array
     */
    public static function synonymsFromConfig(array $config): Synonyms
    {
        return Synonyms::fromDirectory(
            $config['paths']['data'],
            (int) $config['search']['synonyms_max_group_size'],
            AliasStore::fromConfig($config)->runtimePath(),
            (string) $config['search']['synonym_blocklist']
        );
    }

    /**
     * The keyword tier as /search builds it. $synonyms null = no synonym / alias expansion (the
     * alias manager counts the products a term matches literally).
     *
     * @param array<string, mixed> $config the server config array
     */
    public static function keywordFromConfig(PDO $pdo, array $config, ?Synonyms $synonyms): Keyword
    {
        $search = $config['search'];
        $productsTable = $config['db']['products_table'];

        $keyword = new Keyword(
            $pdo,
            $productsTable,
            (int) $search['min_token_size'],
            (int) $search['default_limit'],
            null,
            (float) $search['title_weight'],
            (float) $search['desc_weight'],
            (float) $search['phrase_bonus'],
            (int) $search['sku_prefix_min_length'],
            (float) $search['spec_weight'],
            $synonyms,
            (int) $search['alias_max_variants'],
            (bool) $search['require_all_terms'],
            (float) $search['tag_weight'],
            (float) $search['brand_weight'],
            (float) $search['category_weight'],
            (float) $search['collapse_weight'],
            (int) $search['collapse_min_length'],
            (int) $search['soft_and_min_results'],
            (float) $search['soft_and_min_coverage'],
            (float) $search['soft_and_partial_penalty'],
            (int) $search['soft_and_candidate_cap'],
            (int) $search['facet_min_products'],
            TokenStats::fromDirectory(
                $config['paths']['data'],
                (float) $search['generic_df_ratio'],
                (string) $search['stopwords']
            ),
            (float) $search['hint_weight'],
            explode(',', (string) $search['hint_blocklist'])
        );

        return $keyword;
    }

    /**
     * @param array<string, mixed> $request `q`, and optionally `limit`, `customer_id`, `session_id`
     *        (an opaque, already hashed storefront session id), `source`
     *        (page|autocomplete|filter|paging) and `page`
     * @return array{
     *     search_uuid: string,
     *     query: array{raw: string, normalized: string},
     *     did_you_mean: ?string,
     *     did_you_mean_applied: bool,
     *     count: int,
     *     product_ids: list<int>,
     *     cosine_scores?: list<?float>,
     *     debug?: array<string, mixed>
     * }
     * @param bool $debug the caller verified the debug token: add the per-result score breakdown
     */
    public function search(array $request, bool $debug = false): array
    {
        $raw = is_string($request['q'] ?? null) ? $request['q'] : '';
        $limit = isset($request['limit']) ? (int) $request['limit'] : null;
        $customerId = isset($request['customer_id']) && is_string($request['customer_id'])
            ? $request['customer_id']
            : null;
        $context = [
            'search_uuid' => self::uuid(),
            'session_id'  => self::sessionId($request['session_id'] ?? null),
            'source'      => in_array($request['source'] ?? null, self::SOURCES, true) ? $request['source'] : 'page',
            'page'        => max(1, min(255, (int) ($request['page'] ?? 1))),
            'customer_id' => $customerId,
        ];

        $start = microtime(true);
        // The decoded, capped text is what every stage below sees; $raw only goes
        // to the log and back to the caller.
        $cleaned = QueryPrep::clean($raw);
        [$query, $queryCapped] = QueryPrep::cap($cleaned, $this->queryMaxChars, $this->queryMaxTokens);
        $normalized = ($this->normalize)($query);

        if (QueryPrep::isSuspicious($cleaned)) {
            return $this->suspicious($raw, $context, $start);
        }

        // Result cache (M26): the debug breakdown is never cached or served from it.
        $semanticOn = $this->semanticEnabled();
        $cacheKey = $this->cache !== null && !$debug && $normalized !== ''
            ? $this->cache->key($normalized, $limit, $semanticOn, $this->dataVersion)
            : null;
        if ($cacheKey !== null) {
            // Count before the GET so hits (which return early) and misses both register.
            // A warm-up is not a shopper: it neither counts nor reads when forced.
            if (!$this->warming) {
                $this->cache->registerLookup($cacheKey);
            }
            $hit = $this->forceMiss ? null : $this->cache->get($cacheKey);
            if ($hit !== null && $this->isCachedResponse($hit)) {
                $this->outcome = self::WARM_CACHED;

                return $this->serveCached($hit, $raw, $context, $start);
            }
        }

        $multiTerm = count(Tokenizer::split($normalized)) > 1;
        $timing = ['keyword' => 0, 'vector' => null, 'spell' => null];
        $stage = microtime(true);
        $results = $this->keyword->search($query, $limit);
        $timing['keyword'] = self::elapsedMs($stage);
        $didYouMean = null;
        $applied = false;

        $skuIds = array_values(array_map(
            static fn (array $row): int => $row['product_id'],
            array_filter($results, static fn (array $row): bool => $row['match_type'] === Keyword::MATCH_SKU)
        ));

        // A SKU hit is the product the shopper asked for by code: no suggestion.
        // Soft-AND partial matches (M23) are not matches for this purpose: a typo
        // whose other word matches plenty still deserves its correction.
        $literal = $this->fullCoverageCount($results);
        if ($skuIds === [] && $literal < $this->suggestMinResults && $normalized !== '') {
            $stage = microtime(true);
            [$alternative, $didYouMean] = $this->recover($query, $normalized, $limit, $literal);
            $timing['spell'] = self::elapsedMs($stage);
            // A literal match, however thin, is what the shopper typed: keep it
            // and only offer the suggestion. With no literal match (partial
            // ones aside), serve it.
            if ($didYouMean !== null && $literal === 0) {
                $results = $alternative;
                $applied = true;
            }
        }

        if ($results === [] && $multiTerm && $this->keyword->requiresAllTerms()) {
            $stage = microtime(true);
            $results = $this->keyword->search($query, $limit, false);
            $timing['keyword'] += self::elapsedMs($stage);
        }
        // Boost words, the intent map and the VPS query come from the text that produced the results: the applied
        // suggestion when the literal query matched nothing.
        $boostQuery = $applied && $didYouMean !== null ? $didYouMean : $normalized;
        $intent = $this->intentFor($boostQuery);
        // A query of generic words only ("بازی خرید") has no keyword answer: the category / tag the owner's
        // intent map names for it, if it names any. Other queries keep intent words as a boost (M34) and the
        // intent fill below (M51).
        if ($results === [] && $intent['keys'] !== [] && $this->keyword->isGenericOnly($query)) {
            $results = $this->intentHits($intent, $limit);
        }
        $allTermsHits = $multiTerm && $skuIds === [] && $results !== [] && $this->keyword->requiresAllTerms()
            && !array_intersect([Keyword::MATCH_PARTIAL, Keyword::MATCH_INTENT], array_column($results, 'match_type'));

        $keywordIds = array_map(static fn (array $row): int => $row['product_id'], $results);
        $productIds = $keywordIds;
        $cosineScores = null;
        $explanation = null;
        $keywordFactors = [];

        // Tier 2 is additive: only reshuffle when the VPS answered. Otherwise the
        // keyword ordering above stands.
        $stage = microtime(true);
        $semantic = $this->semantic($boostQuery, $normalized);
        $this->reachedVps = $semanticOn && $normalized !== '';
        $timing['vector'] = $semanticOn && $normalized !== '' ? self::elapsedMs($stage) : null;
        // M52: the category nearest the query by meaning joins the intent (boost + fill), when confident enough.
        $categoryIntent = $semantic === null ? null : $this->categoryIntent();
        if ($categoryIntent !== null && $categoryIntent['accepted']) {
            $intent = self::withCentroidCategory($intent, (int) $categoryIntent['id'], $categoryIntent['name']);
        }
        $recognized = $this->recognizeEntities($boostQuery);
        $entityInfo = null;
        if ($semantic !== null) {
            [$productIds, $cosineScores, $explanation, $entityInfo] = $this->hybrid(
                $results,
                $skuIds,
                $semantic,
                $limit,
                !$allTermsHits,
                $this->keyword->variants($boostQuery),
                $debug,
                $intent,
                $recognized
            );
        } elseif (
            $keywordIds !== [] && $this->signalsProvider !== null
            && ($recognized !== null || $this->ranker?->hasCategoryPriority())
        ) {
            [$productIds, $entityInfo, $keywordFactors] = $this->keywordOnly($recognized, $results, $skuIds);
        }

        // Intent fill (M51): too few products, and the query names an intent: its products after the ranked rows.
        $filled = $this->intentFill($intent, $productIds, $limit);
        if ($filled !== []) {
            $productIds = array_merge($productIds, array_column($filled, 'product_id'));
            if ($cosineScores !== null) {
                $cosineScores = array_merge($cosineScores, array_fill(0, count($filled), null));
            }
        }

        $latencyMs = (int) round((microtime(true) - $start) * 1000);
        $meta = $this->meta(
            $boostQuery,
            $didYouMean,
            count($productIds),
            $entityInfo['brand_unmatched'] ?? [],
            count($filled)
        );

        // Logging is best-effort: a rejected log row (e.g. an over-long query
        // under strict SQL mode) must never fail the search itself.
        $this->writeLog($context + $meta + [
            'raw_q'          => $raw,
            'normalized_q'   => $normalized,
            'had_vector'     => $semantic !== null,
            'result_count'   => count($productIds),
            'top_ids'        => array_slice($productIds, 0, $this->topIdsLimit),
            'latency_ms'     => $latencyMs,
            'did_you_mean'   => $didYouMean,
            'tier'           => $semantic !== null ? Logger::TIER_HYBRID : Logger::TIER_KEYWORD_ONLY,
            'cache_hit'      => false,
            'lat_keyword_ms' => $timing['keyword'],
            'lat_vector_ms'  => $timing['vector'],
            'lat_spell_ms'   => $timing['spell'],
        ]);

        $response = [
            'search_uuid'          => $context['search_uuid'],
            'query'                => ['raw' => $raw, 'normalized' => $normalized],
            'did_you_mean'         => $didYouMean,
            'did_you_mean_applied' => $applied,
            'count'                => count($productIds),
            'product_ids'          => $productIds,
        ];
        if ($cosineScores !== null) {
            $response['cosine_scores'] = $cosineScores;
        }
        if ($debug) {
            $response['debug'] = $this->explain(
                $results,
                $productIds,
                $semantic !== null,
                $explanation,
                $entityInfo,
                [
                    'intent' => $intent, 'filled' => $filled, 'factors' => $keywordFactors, 'query' => $boostQuery,
                    'category_intent' => $categoryIntent,
                ]
            );
        }

        // A result served without the semantic tier that is configured (VPS down,
        // slow) is a degradation: caching it would pin it for the whole TTL. The
        // search_uuid belongs to this request, not to the cached answer. An empty
        // answer is cached briefly: an alias or a reload may be about to fill it.
        $this->outcome = self::WARM_UNCACHED;
        if ($cacheKey !== null && $semanticOn && $semantic === null) {
            $this->outcome = self::WARM_DEGRADED;
        }
        if ($cacheKey !== null && (!$semanticOn || $semantic !== null)) {
            $this->outcome = self::WARM_STORED;
            unset($response['search_uuid']);
            $this->cache->set($cacheKey, [
                'response'   => $response,
                'had_vector' => $semantic !== null,
                'meta'       => $meta,
            ], $productIds === []);
            $response = ['search_uuid' => $context['search_uuid']] + $response;
        }

        return $response;
    }

    public const WARM_CACHED = 'cached';
    public const WARM_STORED = 'stored';
    public const WARM_DEGRADED = 'degraded';
    public const WARM_UNCACHED = 'uncached';

    /**
     * Runs one query through the normal path so the result cache holds what a shopper asking `limit`
     * would be served (same key), without counting a lookup for the adaptive TTL. The caller builds
     * this controller with logSearches = false. A degraded answer (the VPS failed) is never cached.
     *
     * @param bool $force recompute even when the answer is already cached
     * @return array{outcome: string, vps: bool} outcome is a WARM_* constant; vps: the VPS was called
     */
    public function warm(string $query, int $limit, bool $force = false): array
    {
        $this->warming = true;
        $this->forceMiss = $force;
        $this->outcome = self::WARM_UNCACHED;
        $this->reachedVps = false;
        try {
            $this->search(['q' => $query, 'limit' => $limit]);

            return ['outcome' => $this->outcome, 'vps' => $this->reachedVps];
        } finally {
            $this->warming = false;
            $this->forceMiss = false;
        }
    }

    /** True when the answer for this query at this limit is already cached (read-only, for --dry-run). */
    public function isCached(string $query, int $limit): bool
    {
        if ($this->cache === null) {
            return false;
        }
        [$capped] = QueryPrep::cap(QueryPrep::clean($query), $this->queryMaxChars, $this->queryMaxTokens);
        $normalized = ($this->normalize)($capped);
        if ($normalized === '') {
            return false;
        }
        $hit = $this->cache->get($this->cache->key($normalized, $limit, $this->semanticEnabled(), $this->dataVersion));

        return $hit !== null && $this->isCachedResponse($hit);
    }

    private const SOURCES = ['page', 'autocomplete', 'filter', 'paging'];

    /**
     * The per-search log facts that do not depend on how the answer was produced:
     * which alias / synonym variants the query was expanded into, whether a
     * suggestion was shown, whether the list hit the result cap.
     *
     * @param list<string> $brandUnmatched recognized brands none of the candidates carries
     * @param int $intentFilled products the intent fill appended (M51)
     * @return array{
     *     expanded_q: ?string, alias_hit: bool, dym_shown: bool, is_capped: bool, brand_unmatched: ?string,
     *     intent_filled: int
     * }
     */
    private function meta(
        string $effectiveQuery,
        ?string $didYouMean,
        int $resultCount,
        array $brandUnmatched = [],
        int $intentFilled = 0
    ): array {
        $variants = array_map(
            static fn (array $tokens): string => implode(' ', $tokens),
            array_slice($this->keyword->variants($effectiveQuery), 1)
        );

        return [
            'expanded_q' => $variants === [] ? null : implode(' | ', $variants),
            'alias_hit'  => $variants !== [],
            'dym_shown'  => $didYouMean !== null,
            'is_capped'  => $this->resultCap > 0 && $resultCount >= $this->resultCap,
            'brand_unmatched' => $brandUnmatched === [] ? null : implode(',', $brandUnmatched),
            'intent_filled' => $intentFilled,
        ];
    }

    /**
     * A probe (SQL fragments in the query) gets an empty answer with no database,
     * spell or VPS work at all, and a flagged log row.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function suspicious(string $raw, array $context, float $start): array
    {
        $this->writeLog($context + [
            'raw_q'         => $raw,
            'normalized_q'  => ($this->normalize)(QueryPrep::clean($raw)),
            'latency_ms'    => (int) round((microtime(true) - $start) * 1000),
            'is_suspicious' => true,
        ]);

        return [
            'search_uuid'          => $context['search_uuid'],
            'query'                => ['raw' => $raw, 'normalized' => ''],
            'did_you_mean'         => null,
            'did_you_mean_applied' => false,
            'count'                => 0,
            'product_ids'          => [],
        ];
    }

    /** @param array<string, mixed> $entry */
    private function writeLog(array $entry): void
    {
        if ($this->logger === null) {
            return;
        }
        try {
            $this->logger->log($entry);
        } catch (Throwable $e) {
            error_log('search: log write failed: ' . $e->getMessage());
        }
    }

    private static function elapsedMs(float $since): int
    {
        return (int) round((microtime(true) - $since) * 1000);
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /** A storefront session hash: letters, digits, "-", "_", ".", at most 64 characters. */
    private static function sessionId(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $value) === 1 ? $value : null;
    }

    private function semanticEnabled(): bool
    {
        return $this->vps !== null && $this->ranker !== null && $this->signalsProvider !== null;
    }

    /** @param array<string, mixed> $hit */
    private function isCachedResponse(array $hit): bool
    {
        $response = $hit['response'] ?? null;

        return is_array($response)
            && is_array($response['query'] ?? null)
            && is_array($response['product_ids'] ?? null)
            && array_key_exists('did_you_mean', $response);
    }

    /**
     * The stored response for this request, logged like any other search (flagged
     * as a cache hit). The raw text is the caller's own; the rest is as computed.
     *
     * @param array<string, mixed> $hit
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function serveCached(array $hit, string $raw, array $context, float $start): array
    {
        $response = ['search_uuid' => $context['search_uuid']] + $hit['response'];
        $response['query']['raw'] = $raw;
        $hadVector = (bool) ($hit['had_vector'] ?? false);
        $meta = is_array($hit['meta'] ?? null) ? $hit['meta'] : [];

        $this->writeLog($context + [
            'raw_q'        => $raw,
            'normalized_q' => (string) ($response['query']['normalized'] ?? ''),
            'had_vector'   => $hadVector,
            'result_count' => count($response['product_ids']),
            'top_ids'      => array_slice(array_map('intval', $response['product_ids']), 0, $this->topIdsLimit),
            'latency_ms'   => (int) round((microtime(true) - $start) * 1000),
            'did_you_mean' => is_string($response['did_you_mean']) ? $response['did_you_mean'] : null,
            'tier'         => $hadVector ? Logger::TIER_HYBRID : Logger::TIER_KEYWORD_ONLY,
            'cache_hit'    => true,
            'expanded_q'   => is_string($meta['expanded_q'] ?? null) ? $meta['expanded_q'] : null,
            'alias_hit'    => (bool) ($meta['alias_hit'] ?? false),
            'dym_shown'    => is_string($response['did_you_mean']),
            'is_capped'    => (bool) ($meta['is_capped'] ?? false),
            'brand_unmatched' => is_string($meta['brand_unmatched'] ?? null) ? $meta['brand_unmatched'] : null,
            'intent_filled' => (int) ($meta['intent_filled'] ?? 0),
        ]);

        return $response;
    }

    /**
     * The VPS's global cosine top-K (above the relevance floor), or null when the
     * semantic tier is off or failed. A failure is logged and never raised.
     *
     * @return list<array{product_id: int, score: float}>|null
     */
    private function semantic(string $sent, string $normalized): ?array
    {
        // The normalized text, not the raw one: spellings that normalize alike must embed (and cache) alike.
        // $sent is the applied "did you mean" text when the literal query matched nothing.
        if (!$this->semanticEnabled() || $normalized === '') {
            // Skipped by design, not failed: one vps_calls row says why (best effort, never raised).
            $this->callLog?->skipped(
                $this->vps === null ? 'not_configured' : ($this->semanticEnabled() ? 'empty_query' : 'disabled'),
                $normalized
            );

            return null;
        }
        $semantic = $this->vps->search($sent, $this->semanticTopK, $this->semanticMinScore, $normalized);
        if ($semantic === null) {
            error_log('search: semantic tier unavailable (' . $this->vps->failure() . '); served keyword-only results');
        }

        return $semantic;
    }

    /**
     * Keyword hits and semantic neighbours ranked by the blended relevance
     * floor (Ranker), exact-SKU hits first, plus each returned id's cosine
     * (null when the VPS did not return it). Ids not present in the products
     * table are dropped (the signals provider omits them), so a partial reload
     * degrades instead of surfacing dead ids.
     *
     * @param list<array{product_id: int, score: float, name_all: bool}> $results keyword hits
     * @param list<int> $skuIds keyword ids that matched by SKU, kept first in order
     * @param list<array{product_id: int, score: float}> $semantic best first, all >= the floor
     * @param bool $neighbours false: semantic evidence only reorders the keyword hits
     * @param list<list<string>> $variants query token variants for the Ranker's match boosts
     * @param bool $explain also return each ranked id's score breakdown (third element)
     * @param array{categories?: list<string>, tags?: list<string>} $intent names the query's intent
     *        words map to (M34)
     * @param array{brands: list<string>, platforms: list<string>}|null $recognized the brands / platforms
     *        the query names (M44)
     * @return array{0: list<int>, 1: list<?float>, 2: array<int, array<string, mixed>>, 3: ?array<string, mixed>}
     */
    private function hybrid(
        array $results,
        array $skuIds,
        array $semantic,
        ?int $limit,
        bool $neighbours,
        array $variants,
        bool $explain,
        array $intent = [],
        ?array $recognized = null
    ): array {
        $skuSet = array_flip($skuIds);
        $keywordScores = [];
        $solid = [];
        foreach ($results as $row) {
            // SKU scores are on their own huge scale and pinned anyway.
            if (!isset($skuSet[$row['product_id']])) {
                $keywordScores[$row['product_id']] = $row['score'];
                // Every query term in the title or tags (the product's names), in
                // a COMMON spec value (a facet / genre, M28) or in the product's
                // enrichment hints (M53) is solid: kept whatever the VPS says.
                // Terms found only in rare specs / description / brand / category
                // are weak.
                if ($row['name_all'] || ($row['facet_all'] ?? false)) {
                    $solid[] = $row['product_id'];
                }
            }
        }
        $known = array_column($semantic, 'score', 'product_id');
        $cosines = $neighbours ? $known : array_intersect_key($known, $keywordScores);

        $candidates = array_values(array_unique(
            array_merge($skuIds, array_keys($keywordScores), array_keys($cosines))
        ));
        $signals = ($this->signalsProvider)($candidates);
        // Existence filter: keep only ids the products table actually has.
        $keywordScores = array_intersect_key($keywordScores, $signals);
        $cosines = array_intersect_key($cosines, $signals);

        $entity = $recognized === null ? [] : $this->entities->statuses($recognized, $signals);
        $effectiveLimit = $limit !== null ? max(1, $limit) : $this->defaultLimit;
        $ranked = $this->ranker->blend(
            $keywordScores,
            $cosines,
            $signals,
            $effectiveLimit,
            $solid,
            $this->semanticMinScore,
            $variants,
            $explain,
            $intent,
            $entity
        );
        $pinned = array_values(array_intersect($skuIds, array_keys($signals)));
        $productIds = array_slice(
            array_values(array_unique(array_merge(
                $pinned,
                array_map(static fn (array $row): int => $row['product_id'], $ranked)
            ))),
            0,
            $effectiveLimit
        );

        $cosine = array_map(
            static fn (int $id): ?float => isset($known[$id]) ? round($known[$id], 4) : null,
            $productIds
        );

        $details = [];
        foreach ($ranked as $row) {
            if (isset($row['detail'])) {
                $details[$row['product_id']] = $row['detail'];
            }
        }

        $info = $recognized === null ? null : self::entityInfo($recognized, $entity, $signals);

        return [$productIds, $cosine, $details, $info];
    }

    /**
     * The brands / platforms the query names, or null when the feature is off or it names none.
     *
     * @return array{brands: list<string>, platforms: list<string>}|null
     */
    private function recognizeEntities(string $query): ?array
    {
        if (
            $this->entities === null || $this->signalsProvider === null || $query === ''
            || $this->entities->isEmpty()
        ) {
            return null;
        }
        $recognized = $this->entities->recognize(
            $this->keyword->variants($query),
            fn (string $phrase): bool => $this->keyword->isGenericOnly($phrase)
        );

        // With condition data every query has a condition status (new unless it asks for used).
        return $recognized['brands'] === [] && $recognized['platforms'] === [] && !$this->entities->hasCondition()
            ? null
            : $recognized;
    }

    /**
     * Without the semantic tier: the keyword hits, those of another brand / platform than the query's after the
     * rest (exact-SKU hits stay first), and the brand the query names when none of them carries it. With the
     * owner's category priority (M51) the factor then reorders the hits within each run of one match band
     * (and entity group): score x factor, as the hybrid ranker multiplies its relevance, so a priority never
     * lifts a description mention above a product the query names.
     *
     * @param array{brands: list<string>, typed?: list<string>, platforms: list<string>}|null $recognized
     * @param list<array{product_id: int, score: float, match_type: string, title_match: bool,
     *     spec_match: bool}> $results the keyword hits, in their order
     * @param list<int> $skuIds
     * @return array{0: list<int>, 1: ?array<string, mixed>, 2: array<int, float>} the ids, the entity info and
     *         each reordered id's category factor
     */
    private function keywordOnly(?array $recognized, array $results, array $skuIds): array
    {
        $keywordIds = array_column($results, 'product_id');
        $signals = ($this->signalsProvider)($keywordIds);
        $entity = $recognized === null ? [] : $this->entities->statuses($recognized, $signals);
        $rest = array_values(array_diff($keywordIds, $skuIds));
        if ($recognized !== null) {
            $rest = QueryEntities::reorder($rest, $entity);
        }
        $factors = [];
        if ($this->ranker?->hasCategoryPriority()) {
            foreach ($rest as $id) {
                $factors[$id] = $this->ranker->categoryFactor($signals[$id]['category_ids'] ?? []);
            }
            $rest = self::priorityOrder($rest, array_column($results, null, 'product_id'), $factors, $entity);
        }

        return [
            array_merge($skuIds, $rest),
            $recognized === null ? null : self::entityInfo($recognized, $entity, $signals),
            $factors,
        ];
    }

    /**
     * Each run of consecutive ids in one entity group and match band (partial, intent, title, other field,
     * description) sorted by keyword score x category factor, stably; a run whose factors are all equal keeps
     * its order.
     *
     * @param list<int> $ids
     * @param array<int, array{score: float, match_type: string, title_match: bool, spec_match: bool}> $hits
     * @param array<int, float> $factors
     * @param array<string, mixed> $entity
     * @return list<int>
     */
    private static function priorityOrder(array $ids, array $hits, array $factors, array $entity): array
    {
        $band = static function (int $id) use ($hits, $entity): string {
            $hit = $hits[$id] ?? null;
            $kind = match (true) {
                $hit === null => 'x',
                $hit['match_type'] === Keyword::MATCH_PARTIAL => 'p',
                $hit['match_type'] === Keyword::MATCH_INTENT => 'i',
                $hit['title_match'] => 't',
                $hit['spec_match'] => 's',
                default => 'd',
            };

            return QueryEntities::rank($id, $entity) . $kind;
        };
        $runs = [];
        $last = null;
        foreach ($ids as $id) {
            $key = $band($id);
            if ($key !== $last) {
                $runs[] = [];
                $last = $key;
            }
            $runs[count($runs) - 1][] = $id;
        }
        $ordered = [];
        foreach ($runs as $run) {
            if (count(array_unique(array_map(static fn (int $id): string => (string) $factors[$id], $run))) > 1) {
                $position = array_flip($run);
                $value = static fn (int $id): float => ($hits[$id]['score'] ?? 0.0) * $factors[$id];
                usort($run, static fn (int $a, int $b): int =>
                    [$value($b), $position[$a]] <=> [$value($a), $position[$b]]);
            }
            array_push($ordered, ...$run);
        }

        return $ordered;
    }

    /**
     * The intent map's answer for the query (M51): its categories as names (for the Ranker's match boost) and as
     * ids (for intentHits, through categories.json), its tags, the keys found, and the category names no id
     * stands for (matched by name, a bundle from before M50).
     *
     * @return array{categories: list<string>, tags: list<string>, category_ids: list<int>, keys: list<string>,
     *     unknown: list<string>}
     */
    private function intentFor(string $query): array
    {
        $none = [
            'categories' => [], 'tags' => [], 'category_ids' => [], 'keys' => [], 'unknown' => [], 'centroid' => null,
        ];
        if ($this->intentMap === null || $query === '') {
            return $none;
        }
        $resolved = $this->intentMap->resolve($query, $this->intentMaxTerms);
        if ($resolved['keys'] === []) {
            return $none;
        }
        $known = $this->categories?->idsFor($resolved['categories'])
            ?? ['ids' => [], 'unknown' => $resolved['categories']];

        return [
            'categories' => array_values(array_unique(array_merge(
                $resolved['categories'],
                $this->categories?->names($resolved['category_ids']) ?? []
            ))),
            'tags' => $resolved['tags'],
            'category_ids' => array_values(array_unique(array_merge($resolved['category_ids'], $known['ids']))),
            'keys' => $resolved['keys'],
            'unknown' => $known['unknown'],
            'centroid' => null,
        ];
    }

    /**
     * The VPS's nearest category centroids judged against the thresholds (M52); null when the feature is off.
     * `accepted` is true when the first category passes all of: score >= min_score, lead over the second >= margin
     * (a single category has no rival), known to the bundle's categories.json, category priority factor >= 1.
     *
     * @return array{accepted: bool, reason: string, id: ?int, name: ?string, score: ?float, margin: ?float,
     *     min_score: float, min_margin: float, candidates: list<array{id: int, score: float, name: string}>}|null
     *     reason: ok, no_categories, below_min_score, small_margin, unknown_category, demoted
     */
    private function categoryIntent(): ?array
    {
        if ($this->categoryIntent === null || $this->vps === null) {
            return null;
        }
        $candidates = [];
        foreach ($this->vps->categories() as $category) {
            $candidates[] = $category + ['name' => $this->categories?->names([$category['id']])[0] ?? ''];
        }
        $first = $candidates[0] ?? null;
        $margin = $first === null ? null : (isset($candidates[1]) ? $first['score'] - $candidates[1]['score'] : null);
        $reason = match (true) {
            $first === null => 'no_categories',
            $first['score'] < $this->categoryIntent['min_score'] => 'below_min_score',
            $margin !== null && $margin < $this->categoryIntent['margin'] => 'small_margin',
            $this->categories === null || !$this->categories->has($first['id']) => 'unknown_category',
            $this->ranker !== null && $this->ranker->categoryFactor([$first['id']]) < 1.0 => 'demoted',
            default => 'ok',
        };

        return [
            'accepted' => $reason === 'ok',
            'reason' => $reason,
            'id' => $first['id'] ?? null,
            'name' => $first === null ? null : $first['name'],
            'score' => $first === null ? null : round($first['score'], 4),
            'margin' => $margin === null ? null : round($margin, 4),
            'min_score' => $this->categoryIntent['min_score'],
            'min_margin' => $this->categoryIntent['margin'],
            'candidates' => array_map(static fn (array $c): array => [
                'id' => $c['id'], 'score' => round($c['score'], 4), 'name' => $c['name'],
            ], $candidates),
        ];
    }

    /**
     * The intent with the centroid's category added (M52): by id for the intent fill, by name for the Ranker's
     * category match boost: the same two paths an intent-map category takes.
     *
     * @param array<string, mixed> $intent intentFor()
     * @return array<string, mixed>
     */
    private static function withCentroidCategory(array $intent, int $id, ?string $name): array
    {
        $intent['category_ids'] = array_values(array_unique([...$intent['category_ids'], $id]));
        if ($name !== null && $name !== '') {
            $intent['categories'] = array_values(array_unique([...$intent['categories'], $name]));
        }
        $intent['centroid'] = $id;

        return $intent;
    }

    /**
     * The products of an intent (Keyword::intentHits), ordered by category priority when the owner set one.
     *
     * @param array{tags: list<string>, category_ids: list<int>, unknown: list<string>} $intent intentFor()
     * @return list<array<string, mixed>>
     */
    private function intentHits(array $intent, ?int $limit): array
    {
        return $this->keyword->intentHits(
            $intent['unknown'],
            $intent['tags'],
            $limit,
            $intent['category_ids'],
            $this->ranker?->hasCategoryPriority() ? [$this->ranker, 'categoryFactor'] : null
        );
    }

    /**
     * The intent fill (M51): when the answer holds fewer than intentFillMinResults products and the query names
     * an intent, that intent's products not already in it, up to the request's limit.
     *
     * @param array{keys: list<string>, tags: list<string>, category_ids: list<int>, unknown: list<string>} $intent
     * @param list<int> $productIds the answer so far
     * @return list<array<string, mixed>> the intent hits to append, in order
     */
    private function intentFill(array $intent, array $productIds, ?int $limit): array
    {
        $effectiveLimit = $limit !== null ? max(1, $limit) : $this->defaultLimit;
        $need = $effectiveLimit - count($productIds);
        if (
            $this->intentFillMinResults === 0 || count($productIds) >= $this->intentFillMinResults
            || ($intent['keys'] === [] && ($intent['centroid'] ?? null) === null) || $need <= 0
        ) {
            return [];
        }
        $present = array_flip($productIds);

        return array_slice(array_values(array_filter(
            $this->intentHits($intent, $need + count($productIds)),
            static fn (array $hit): bool => !isset($present[$hit['product_id']])
        )), 0, $need);
    }

    /**
     * @param array{brands: list<string>, typed?: list<string>, platforms: list<string>} $recognized
     * @param array<string, mixed> $entity QueryEntities::statuses()
     * @param array<int, mixed> $signals the candidates
     * @return array<string, mixed>
     */
    private static function entityInfo(array $recognized, array $entity, array $signals): array
    {
        $active = $entity['active'] ?? ['brand' => false, 'platform' => false, 'condition' => false];
        $typed = array_flip($recognized['typed'] ?? $recognized['brands']);
        $ambiguous = array_flip($recognized['ambiguous'] ?? []);
        $brands = [];
        $unmatched = [];
        foreach ($recognized['brands'] as $name) {
            $seen = $entity['brands'][$name] ?? ['carried' => false, 'mentioned' => false];
            // Asked for and no candidate carries (brand field) or mentions (title / tags / category) it: not
            // stocked. Judged per brand, whatever the other query words are.
            $missing = isset($typed[$name]) && $signals !== [] && !$seen['carried'] && !$seen['mentioned'];
            $brands[$name] = [
                'carried'   => $seen['carried'],
                'mentioned' => $seen['mentioned'],
                'ambiguous' => isset($ambiguous[$name]),
                'unmatched' => $missing,
            ];
            if ($missing) {
                $unmatched[] = $name;
            }
        }

        return [
            'brands'          => $recognized['brands'],
            'platforms'       => $recognized['platforms'],
            'active'          => $active,
            'condition'       => $recognized['condition'] ?? null,
            'brand_status'    => $brands,
            'brand_unmatched' => $unmatched,
        ];
    }

    /**
     * The debug breakdown: per returned id its keyword hit (match type and
     * fields), and, for ids the hybrid ranker scored, the blend and every
     * boost; the ranker's knobs once. Never logged.
     *
     * @param list<array<string, mixed>> $results keyword hits
     * @param list<int> $productIds the returned ids, in order
     * @param array<int, array<string, mixed>>|null $scored hybrid detail per id
     * @param array<string, mixed>|null $entityInfo the brands / platforms recognized (M44)
     * @param array{intent?: array<string, mixed>, filled?: list<array<string, mixed>>, factors?: array<int, float>,
     *     query?: string, category_intent?: ?array<string, mixed>} $m51 the intent map's answer, the intent-fill
     *     rows, the keyword-only category factors, the query the hints are matched against and the M52 category
     *     intent verdict
     * @return array<string, mixed>
     */
    private function explain(
        array $results,
        array $productIds,
        bool $hybrid,
        ?array $scored,
        ?array $entityInfo = null,
        array $m51 = []
    ): array {
        $hits = array_column($results, null, 'product_id');
        $filled = [];
        foreach ($m51['filled'] ?? [] as $hit) {
            $hits[$hit['product_id']] = $hit;
            $filled[$hit['product_id']] = true;
        }
        $factors = $m51['factors'] ?? [];
        foreach ($hits as $id => $hit) {
            if (isset($hit['category_factor']) && !isset($factors[$id])) {
                $factors[$id] = $hit['category_factor']; // intent hits ordered by the priority (M51)
            }
        }
        $hints = $this->keyword->hintMatches($productIds, $this->keyword->variants((string) ($m51['query'] ?? '')));
        $rows = [];
        foreach ($productIds as $rank => $id) {
            $hit = $hits[$id] ?? null;
            $extra = [];
            if (isset($filled[$id])) {
                $extra['tier'] = 'intent'; // appended by the intent fill, after the ranked rows (M51)
            }
            if (isset($factors[$id])) {
                $extra['category_factor'] = round($factors[$id], 4); // keyword-only priority (M51)
            }
            if (isset($hints[$id])) {
                $extra['hints'] = $hints[$id];
            }
            $rows[] = $extra + [
                'product_id' => $id,
                'rank'       => $rank + 1,
                'keyword_hit' => $hit === null ? null : [
                    'match_type'  => $hit['match_type'],
                    'score'       => round($hit['score'], 4),
                    'title_match' => $hit['title_match'],
                    'field_match' => $hit['spec_match'],
                    'name_all'    => $hit['name_all'],
                    // Kept by the hybrid floor whatever the cosine (a name, facet or hint hit, M53).
                    'solid'       => $hit['name_all'] || ($hit['facet_all'] ?? false),
                    'coverage'    => round($hit['coverage'], 4),
                ],
                // Exact-SKU hits are pinned above the blend and carry no blend detail.
                'pinned'     => $hit !== null && $hit['match_type'] === Keyword::MATCH_SKU,
                'blend'      => $scored[$id] ?? null,
            ];
        }

        $intent = $m51['intent'] ?? [];

        return [
            'tier'     => $hybrid ? Logger::TIER_HYBRID : Logger::TIER_KEYWORD_ONLY,
            'settings' => $this->ranker?->settings(),
            'entities' => $entityInfo,
            'intent'   => ($intent['keys'] ?? []) === [] && ($intent['centroid'] ?? null) === null ? null : [
                'keys'         => $intent['keys'],
                'centroid'     => $intent['centroid'] ?? null,
                'category_ids' => $intent['category_ids'],
                'categories'   => $intent['categories'],
                'tags'         => $intent['tags'],
                'fill_min'     => $this->intentFillMinResults,
                'filled'       => count($filled),
            ],
            // M52: the VPS's nearest categories and the verdict (null when the feature is off or the VPS was not used).
            'category_intent' => $m51['category_intent'] ?? null,
            'results'  => $rows,
        ];
    }

    /** @param list<array{match_type: string}> $rows keyword hits */
    private function fullCoverageCount(array $rows): int
    {
        return count(array_filter(
            $rows,
            static fn (array $row): bool => $row['match_type'] !== Keyword::MATCH_PARTIAL
        ));
    }

    /** @param list<array{match_type: string, name_all?: bool}> $rows */
    private function acceptsLayoutCandidate(array $rows, int $baseline): bool
    {
        return $this->fullCoverageCount($rows) > $baseline && in_array(true, array_column($rows, 'name_all'), true);
    }

    /**
     * Try the owner's alias spelling first, then keyboard-layout remaps, then spell
     * correction. Returns the alternative's results and the suggestion, or empty
     * + null when no alternative returns more than $baseline results.
     *
     * A keyboard-layout remap only touches words of letters (and the layout's punctuation keys,
     * with trailing digits kept; a hyphenated code such as "HF-1502" is not mistyped Persian)
     * and is only accepted when a result names the remapped words in its title or tags:
     * matches found in descriptions alone are coincidences of a few letters. A remap that fails
     * that test gets one spelling pass on the remapped text, under the same test.
     *
     * @return array{
     *     0: list<array{product_id: int, score: float, match_type: string}>,
     *     1: ?string
     * }
     */
    private function recover(string $raw, string $normalized, ?int $limit, int $baseline): array
    {
        $alias = $this->keyword->spacingAlias($normalized);
        if ($alias !== null) {
            $alternative = $this->keyword->search($alias, $limit);
            if ($this->fullCoverageCount($alternative) > $baseline) {
                return [$alternative, $alias];
            }
        }

        // Digits stay as typed ("لفش ۶" -> "gta 6"); the acceptance test below is the safety net.
        $speller = null;
        foreach ([Keymap::enToFa($raw), Keymap::faToEn($raw)] as $candidate) {
            $candidateNormalized = ($this->normalize)($candidate);
            if ($candidateNormalized === '' || $candidateNormalized === $normalized) {
                continue;
            }
            $alternative = $this->keyword->search($candidate, $limit);
            if ($this->acceptsLayoutCandidate($alternative, $baseline)) {
                return [$alternative, $candidateNormalized];
            }
            // The layout is right but the shopper also mistyped: correct the remapped text, not the gibberish.
            $speller ??= ($this->spellerFactory)();
            $corrected = $speller->suggest($candidateNormalized);
            if ($corrected !== null && $corrected !== $candidateNormalized) {
                $alternative = $this->keyword->search($corrected, $limit);
                if ($this->acceptsLayoutCandidate($alternative, $baseline)) {
                    return [$alternative, $corrected];
                }
            }
        }

        $suggestion = ($speller ?? ($this->spellerFactory)())->suggest($normalized);
        if ($suggestion !== null && $suggestion !== $normalized) {
            $alternative = $this->keyword->search($suggestion, $limit);
            if ($this->fullCoverageCount($alternative) > $baseline) {
                return [$alternative, $suggestion];
            }
        }

        return [[], null];
    }
}
