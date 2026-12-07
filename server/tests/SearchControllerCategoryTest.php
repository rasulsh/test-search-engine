<?php

declare(strict_types=1);

namespace App\Tests;

use App\Cache;
use App\Categories;
use App\CategoryPriority;
use App\Config;
use App\IntentMap;
use App\Keyword;
use App\ProductLoader;
use App\SearchController;
use App\Synonyms;

/**
 * M50 through the production wiring (SearchController::fromConfig): the owner's category priority
 * reorders the hybrid results, never adds or rescues a row, is switched off by its setting, and a save
 * changes the result-cache key; an intent category matches a product in several categories.
 */
final class SearchControllerCategoryTest extends DatabaseTestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = TempTree::make('m50');
        mkdir($this->root . '/data');
        IntentMap::clearCache();
        Synonyms::clearCache();

        // Equal stock / popularity and cosine: ties go to the lowest id.
        $row = ['stock' => 5, 'popularity' => 10];
        (new ProductLoader($this->pdo, 'products'))->load([
            ['product_id' => 1, 'title' => 'alpha racer', 'category' => 'موس', 'category_ids' => '5'] + $row,
            ['product_id' => 2, 'title' => 'beta racer', 'category' => 'بازی / بازی کامپیوتر',
                'category_ids' => '7,8'] + $row,
            ['product_id' => 3, 'title' => 'gamma racer', 'category' => 'گیفت کارت', 'category_ids' => '9'] + $row,
        ]);
        file_put_contents($this->root . '/data/' . Categories::FILE, json_encode([
            ['id' => 5, 'name' => 'موس', 'products' => 1],
            ['id' => 7, 'name' => 'بازی', 'products' => 1],
            ['id' => 8, 'name' => 'بازی کامپیوتر', 'products' => 1],
            ['id' => 9, 'name' => 'گیفت کارت', 'products' => 1],
        ], JSON_UNESCAPED_UNICODE));
    }

    protected function tearDown(): void
    {
        TempTree::removeIfAssigned($this->root);
        IntentMap::clearCache();
        Synonyms::clearCache();
    }

    /** @param array<string, mixed> $search */
    private function controller(array $search = [], ?Cache $cache = null, bool $vps = true): SearchController
    {
        $config = Config::defaults();
        $config['paths']['data'] = $this->root . '/data';
        $config['paths']['storage'] = $this->root . '/storage';
        $config['search'] = $search + $config['search'];
        $unit = [1.0, 0.0, 0.0];
        $client = $vps ? FakeVps::client(['products' => [1 => $unit, 2 => $unit, 3 => $unit, 4 => [0.0, 1.0, 0.0]],
            'queries' => ['*' => $unit]]) : null;

        return SearchController::fromConfig($this->pdo, $config, $client, $cache);
    }

    private function priority(array $factors): void
    {
        $store = new CategoryPriority($this->root . '/storage/' . CategoryPriority::FILE);
        $store->save($factors, $store->read()['version']);
    }

    public function testTheHigherPriorityCategoryLeadsAndTheChildFactorCounts(): void
    {
        self::assertSame([1, 2, 3], $this->controller()->search(['q' => 'racer'])['product_ids']);

        $this->priority([8 => 1.5, 9 => 1.25]);
        $found = $this->controller()->search(['q' => 'racer'], true);
        self::assertSame([2, 3, 1], $found['product_ids']);
        $factors = array_column(array_column($found['debug']['results'], 'blend'), 'category_factor');
        self::assertSame([1.5, 1.25, 1.0], $factors);
        self::assertSame(2, $found['debug']['settings']['category_priority']);
    }

    public function testTheSettingSwitchesThePriorityOff(): void
    {
        $this->priority([8 => 1.5]);
        self::assertSame(
            [1, 2, 3],
            $this->controller(['category_priority_enabled' => false])->search(['q' => 'racer'])['product_ids']
        );
    }

    public function testThePriorityOnlyReordersItNeverAddsARow(): void
    {
        $baseline = $this->controller()->search(['q' => 'gamma'])['product_ids'];
        $this->priority([5 => 3.0, 8 => 3.0]);
        $lifted = $this->controller()->search(['q' => 'gamma'])['product_ids'];
        self::assertSame(3, $baseline[0]);
        self::assertNotSame($baseline, $lifted);
        sort($baseline);
        sort($lifted);
        self::assertSame($baseline, $lifted);
    }

    public function testAPrioritySaveIsNeverServedFromAStaleCacheEntry(): void
    {
        $cache = new Cache(new FakeRedis(), 'search:cache:', 300);
        self::assertSame([1, 2, 3], $this->controller([], $cache)->search(['q' => 'racer'])['product_ids']);
        self::assertSame([1, 2, 3], $this->controller([], $cache)->search(['q' => 'racer'])['product_ids']);

        $this->priority([7 => 2.0]);
        self::assertSame([2, 1, 3], $this->controller([], $cache)->search(['q' => 'racer'])['product_ids']);

        $this->priority([]); // back to no factor: the original key, and its entry, again
        self::assertSame([1, 2, 3], $this->controller([], $cache)->search(['q' => 'racer'])['product_ids']);
    }

    /** Problem 3 (before M50): an intent category matched only products whose joined categories equal it. */
    public function testAnIntentCategoryFindsAProductInSeveralCategories(): void
    {
        file_put_contents(
            $this->root . '/data/' . IntentMap::FILE,
            json_encode(['خرید' => ['category' => ['بازی کامپیوتر']]], JSON_UNESCAPED_UNICODE)
        );
        $found = $this->controller([], null, false)->search(['q' => 'خرید'], true);
        self::assertSame([2], $found['product_ids']);
        self::assertSame(Keyword::MATCH_INTENT, $found['debug']['results'][0]['keyword_hit']['match_type']);

        // A bundle without categories.json: the name is matched as one of the " / "-joined names.
        unlink($this->root . '/data/' . Categories::FILE);
        IntentMap::clearCache();
        self::assertSame([2], $this->controller([], null, false)->search(['q' => 'خرید'])['product_ids']);
    }

    public function testATableWithoutTheCategoryIdsColumnStillSearches(): void
    {
        $this->pdo->exec('ALTER TABLE products DROP COLUMN category_ids');
        $this->priority([8 => 2.0]);
        self::assertSame([1, 2, 3], $this->controller()->search(['q' => 'racer'])['product_ids']);
    }
}
