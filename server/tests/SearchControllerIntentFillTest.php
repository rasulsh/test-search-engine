<?php

declare(strict_types=1);

namespace App\Tests;

use App\Cache;
use App\Categories;
use App\CategoryPriority;
use App\Config;
use App\GoldenEval;
use App\IntentMap;
use App\IntentStore;
use App\ProductLoader;
use App\SearchController;
use App\Synonyms;

/**
 * M51 through the production wiring (SearchController::fromConfig, keyword-only): the panel's intent map,
 * the intent fill (threshold, limit, order by category priority then stock then popularity, logged), the
 * category priority on keyword-only results, and the result-cache key following the panel's file.
 */
final class SearchControllerIntentFillTest extends DatabaseTestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = TempTree::make('m51_fill');
        mkdir($this->root . '/data');
        IntentMap::clearCache();
        Synonyms::clearCache();

        (new ProductLoader($this->pdo, 'products'))->load([
            ['product_id' => 1, 'title' => 'farming simulator 22', 'category' => 'شبیه ساز کشاورزی',
                'category_ids' => '11', 'stock' => 5, 'popularity' => 50],
            ['product_id' => 2, 'title' => 'euro truck simulator 2', 'category' => 'بازی کامپیوتر',
                'category_ids' => '8', 'tags' => 'truck simulator', 'stock' => 5, 'popularity' => 30],
            ['product_id' => 3, 'title' => 'american truck simulator', 'category' => 'بازی کامپیوتر',
                'category_ids' => '8', 'tags' => 'truck simulator', 'stock' => 5, 'popularity' => 20],
            // The most popular truck simulator product is a wheel: games must still come first.
            ['product_id' => 4, 'title' => 'logitech g29 wheel', 'category' => 'لوازم جانبی',
                'category_ids' => '10', 'tags' => 'truck simulator', 'stock' => 5, 'popularity' => 100],
            ['product_id' => 5, 'title' => 'out of stock truck game', 'category' => 'بازی کامپیوتر',
                'category_ids' => '8', 'tags' => 'truck simulator', 'stock' => 0, 'popularity' => 90],
        ]);
        file_put_contents($this->root . '/data/' . Categories::FILE, json_encode([
            ['id' => 8, 'name' => 'بازی کامپیوتر', 'products' => 3],
            ['id' => 10, 'name' => 'لوازم جانبی', 'products' => 1],
            ['id' => 11, 'name' => 'شبیه ساز کشاورزی', 'products' => 1],
        ], JSON_UNESCAPED_UNICODE));
    }

    protected function tearDown(): void
    {
        TempTree::removeIfAssigned($this->root);
        IntentMap::clearCache();
        Synonyms::clearCache();
    }

    /** @param array<string, mixed> $search */
    private function controller(array $search = [], ?Cache $cache = null): SearchController
    {
        $config = Config::defaults();
        $config['paths']['data'] = $this->root . '/data';
        $config['paths']['storage'] = $this->root . '/storage';
        $config['search'] = $search + $config['search'];

        return SearchController::fromConfig($this->pdo, $config, null, $cache);
    }

    /** @param array<string, array<string, list<int|string>>> $entries */
    private function intents(array $entries): void
    {
        $store = new IntentStore($this->root . '/storage/' . IntentStore::FILE);
        $store->save($entries, $store->read()['version']);
    }

    /** @param array<int, float> $factors */
    private function priority(array $factors): void
    {
        $store = new CategoryPriority($this->root . '/storage/' . CategoryPriority::FILE);
        $store->save($factors, $store->read()['version']);
    }

    public function testKamyoniReturnsTheTruckSimulatorGamesFirst(): void
    {
        self::assertSame([], $this->controller()->search(['q' => 'کامیونی'])['product_ids'], 'no entry: nothing');

        $this->intents(['کامیونی' => ['tags' => ['truck simulator']]]);
        // Without a priority: in stock first, then the most popular (the wheel).
        self::assertSame([4, 2, 3, 5], $this->controller()->search(['q' => 'کامیونی'])['product_ids']);

        $this->priority([8 => 1.5]);
        $found = $this->controller()->search(['q' => 'کامیونی'], true);
        self::assertSame([2, 3, 5, 4], $found['product_ids'], 'the games category leads, then stock, popularity');
        self::assertSame(['intent'], array_values(array_unique(array_column($found['debug']['results'], 'tier'))));
        self::assertSame(['کامیونی'], $found['debug']['intent']['keys']);
        self::assertSame(['truck simulator'], $found['debug']['intent']['tags']);
        self::assertSame(4, $found['debug']['intent']['filled']);
        self::assertSame(1.5, $found['debug']['results'][0]['category_factor']);
    }

    public function testTheGoldenEvalScoresKamyoniAsSolvedOnlyWithTheIntentEntry(): void
    {
        $cases = GoldenEval::parseCsv("query,relevant_ids,note\nکامیونی,2;3,truck simulator games first\n");
        $search = fn (string $q): array => $this->controller()->search(['q' => $q, 'limit' => 300])['product_ids'];

        self::assertSame(0.0, GoldenEval::run($cases, $search)['mrr']);
        $this->intents(['کامیونی' => ['tags' => ['truck simulator']]]);
        $this->priority([8 => 1.5]);
        $run = GoldenEval::run($cases, $search);
        self::assertSame(1.0, $run['mrr']);
        self::assertSame(1.0, $run['ndcg_at_k']);
    }

    public function testThePanelEntryCanNameACategoryById(): void
    {
        $this->intents(['کامیونی' => ['category_ids' => [8]]]);
        $found = $this->controller()->search(['q' => 'کامیونی'], true);

        self::assertSame([2, 3, 5], $found['product_ids'], 'in stock first, then popularity');
        self::assertSame(['بازی کامپیوتر'], $found['debug']['intent']['categories']);
        self::assertSame([8], $found['debug']['intent']['category_ids']);
    }

    public function testTheFillAppendsOnlyBelowTheThresholdAndAfterTheRankedRows(): void
    {
        $this->intents(['farming' => ['category_ids' => [10]]]);

        self::assertSame([1, 4], $this->controller()->search(['q' => 'farming'])['product_ids']);
        self::assertSame(
            [1],
            $this->controller(['intent_fill_min_results' => 1])->search(['q' => 'farming'])['product_ids'],
            'one result meets a threshold of one: nothing is appended'
        );
        self::assertSame(
            [1],
            $this->controller(['intent_fill_min_results' => 0])->search(['q' => 'farming'])['product_ids'],
            '0 switches the fill off'
        );
    }

    public function testTheFillNeverExceedsTheRequestedLimitAndIsLogged(): void
    {
        $this->intents(['کامیونی' => ['tags' => ['truck simulator']]]);
        $found = $this->controller()->search(['q' => 'کامیونی', 'limit' => 2]);

        self::assertSame([4, 2], $found['product_ids']);
        $row = $this->pdo->query('SELECT intent_filled, result_count FROM search_logs')->fetch();
        self::assertSame(2, (int) $row['intent_filled']);
        self::assertSame(2, (int) $row['result_count']);

        $this->controller()->search(['q' => 'farming']);
        $last = $this->pdo->query('SELECT intent_filled FROM search_logs ORDER BY id DESC LIMIT 1')->fetchColumn();
        self::assertSame(0, (int) $last, 'no intent: 0');
    }

    public function testTheCategoryPriorityReordersKeywordOnlyResultsWithinAMatchBand(): void
    {
        $baseline = $this->controller()->search(['q' => 'simulator'])['product_ids'];
        $tagOnly = [4, 5];
        self::assertSame($tagOnly, self::sorted(array_slice($baseline, -2)), 'title matches before tag matches');
        self::assertGreaterThan(array_search(2, $baseline, true), array_search(1, $baseline, true));

        $this->priority([11 => 2.0, 10 => 3.0]);
        $found = $this->controller()->search(['q' => 'simulator'], true);
        $ids = $found['product_ids'];
        self::assertSame(1, $ids[0], 'the higher priority category leads its band');
        self::assertSame($tagOnly, self::sorted(array_slice($ids, -2)), 'a tag match never rises above titles');
        $sorted = $baseline;
        sort($sorted);
        $after = $ids;
        sort($after);
        self::assertSame($sorted, $after, 'reordered, never a row added');
        $factors = array_column($found['debug']['results'], 'category_factor', 'product_id');
        self::assertSame(2.0, $factors[1]);
        self::assertSame(1.0, $factors[2]);

        self::assertSame(
            $baseline,
            $this->controller(['category_priority_enabled' => false])->search(['q' => 'simulator'])['product_ids']
        );
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private static function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    public function testAPanelSaveIsNeverServedFromAStaleCacheEntry(): void
    {
        $cache = new Cache(new FakeRedis(), 'search:cache:', 300);
        self::assertSame([], $this->controller([], $cache)->search(['q' => 'کامیونی'])['product_ids']);

        $this->intents(['کامیونی' => ['tags' => ['truck simulator']]]);
        self::assertSame([4, 2, 3, 5], $this->controller([], $cache)->search(['q' => 'کامیونی'])['product_ids']);
        $cached = $this->controller([], $cache)->search(['q' => 'کامیونی']);
        self::assertSame([4, 2, 3, 5], $cached['product_ids']);
    }
}
