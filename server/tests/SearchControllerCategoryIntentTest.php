<?php

declare(strict_types=1);

// phpcs:disable Generic.Files.LineLength.TooLong -- assertion messages

namespace App\Tests;

use App\Cache;
use App\Categories;
use App\CategoryPriority;
use App\Config;
use App\IntentMap;
use App\IntentStore;
use App\ProductLoader;
use App\SearchController;
use App\Synonyms;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * M52 through the production wiring (SearchController::fromConfig + a fake VPS): the nearest category centroid the
 * VPS returns joins the query's intent when search.category_intent_* allow it, and then takes the intent map's two
 * paths: the category match boost after the floor, and the intent fill. Off by default; every rejection has a reason
 * in the debug breakdown.
 */
final class SearchControllerCategoryIntentTest extends DatabaseTestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = TempTree::make('m52_centroid');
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
            ['product_id' => 4, 'title' => 'logitech g29 truck wheel', 'category' => 'لوازم جانبی',
                'category_ids' => '10', 'stock' => 5, 'popularity' => 100],
            ['product_id' => 5, 'title' => 'out of stock truck game', 'category' => 'بازی کامپیوتر',
                'category_ids' => '8', 'stock' => 0, 'popularity' => 90],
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

    /**
     * The VPS: every product far from every query (no semantic neighbour passes the 0.4 floor), so only the
     * categories it reports differ between the tests.
     *
     * @param array<string, list<array{0: int, 1: float}>> $categories query text => [[id, score], ...]
     * @return array<string, mixed>
     */
    private static function scenario(array $categories): array
    {
        return [
            'products' => [1 => [0.0, 1.0], 2 => [0.0, 1.0], 3 => [0.0, 1.0], 4 => [0.0, 1.0], 5 => [0.0, 1.0]],
            'queries' => ['*' => [1.0, 0.0]],
            'category_scores' => $categories,
        ];
    }

    /**
     * @param array<string, mixed> $search
     * @param array<string, list<array{0: int, 1: float}>> $categories
     */
    private function controller(array $search = [], array $categories = [], ?Cache $cache = null, bool $vps = true): SearchController
    {
        $config = Config::defaults();
        $config['paths']['data'] = $this->root . '/data';
        $config['paths']['storage'] = $this->root . '/storage';
        $config['search'] = $search + $config['search'];

        return SearchController::fromConfig($this->pdo, $config, $vps ? FakeVps::client(self::scenario($categories)) : null, $cache);
    }

    /** @return array<string, mixed> */
    private static function on(float $minScore = 0.5, float $margin = 0.03): array
    {
        return [
            'category_intent_enabled' => true,
            'category_intent_min_score' => $minScore,
            'category_intent_margin' => $margin,
        ];
    }

    private const TRUCK_GAMES = ['کامیونی' => [[8, 0.62], [10, 0.5], [11, 0.31]]];

    public function testOffByDefault(): void
    {
        $found = $this->controller([], self::TRUCK_GAMES)->search(['q' => 'کامیونی'], true);

        self::assertSame([], $found['product_ids']);
        self::assertNull($found['debug']['category_intent']);
        self::assertNull($found['debug']['intent']);
    }

    public function testAConfidentCentroidFillsAShortAnswerWithItsCategory(): void
    {
        $found = $this->controller(self::on(), self::TRUCK_GAMES)->search(['q' => 'کامیونی'], true);

        self::assertSame([2, 3, 5], $found['product_ids'], 'category 8 by the intent fill: in stock first, then popularity');
        self::assertSame(['intent'], array_values(array_unique(array_column($found['debug']['results'], 'tier'))));
        $intent = $found['debug']['intent'];
        self::assertSame([], $intent['keys'], 'no intent-map key: the centroid alone');
        self::assertSame(8, $intent['centroid']);
        self::assertSame([8], $intent['category_ids']);
        self::assertSame(['بازی کامپیوتر'], $intent['categories']);
        self::assertSame(3, $intent['filled']);
        $verdict = $found['debug']['category_intent'];
        self::assertTrue($verdict['accepted']);
        self::assertSame('ok', $verdict['reason']);
        self::assertSame(8, $verdict['id']);
        self::assertSame(0.62, $verdict['score']);
        self::assertSame(0.12, $verdict['margin']);
        self::assertSame([8, 10, 11], array_column($verdict['candidates'], 'id'));
        self::assertSame('بازی کامپیوتر', $verdict['candidates'][0]['name']);
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: string}> */
    public static function rejections(): iterable
    {
        yield 'score below the minimum' => [self::on(0.7), self::TRUCK_GAMES, 'below_min_score'];
        yield 'the second is too close' => [self::on(0.5, 0.2), self::TRUCK_GAMES, 'small_margin'];
        yield 'a category the bundle does not know' => [self::on(), ['کامیونی' => [[99, 0.9], [8, 0.2]]], 'unknown_category'];
        yield 'a VPS without centroids' => [self::on(), [], 'no_categories'];
    }

    /**
     * @param array<string, mixed> $search
     * @param array<string, list<array{0: int, 1: float}>> $categories
     */
    #[DataProvider('rejections')]
    public function testARejectedCentroidChangesNothingAndSaysWhy(array $search, array $categories, string $reason): void
    {
        $found = $this->controller($search, $categories)->search(['q' => 'کامیونی'], true);

        self::assertSame([], $found['product_ids']);
        self::assertNull($found['debug']['intent']);
        self::assertFalse($found['debug']['category_intent']['accepted']);
        self::assertSame($reason, $found['debug']['category_intent']['reason']);
    }

    public function testASingleCategoryNeedsNoMargin(): void
    {
        $found = $this->controller(self::on(0.5, 0.5), ['کامیونی' => [[8, 0.6]]])->search(['q' => 'کامیونی'], true);

        self::assertSame('ok', $found['debug']['category_intent']['reason']);
        self::assertNull($found['debug']['category_intent']['margin']);
        self::assertSame([2, 3, 5], $found['product_ids']);
    }

    public function testACategoryTheOwnerLoweredIsNotPromoted(): void
    {
        $store = new CategoryPriority($this->root . '/storage/' . CategoryPriority::FILE);
        $store->save([8 => 0.5], $store->read()['version']);
        $found = $this->controller(self::on(), self::TRUCK_GAMES)->search(['q' => 'کامیونی'], true);

        self::assertSame('demoted', $found['debug']['category_intent']['reason']);
        self::assertSame([], $found['product_ids']);
    }

    public function testTheCentroidCategoryGetsTheCategoryMatchBoostAfterTheFloor(): void
    {
        // "truck" matches 2, 3, 4, 5 by keyword; the centroid names the accessories category (10): only the wheel
        // carries the category match boost, exactly as an intent-map category would give it.
        $found = $this->controller(self::on(), ['truck' => [[10, 0.7], [8, 0.4]]])->search(['q' => 'truck'], true);
        $boosts = [];
        foreach ($found['debug']['results'] as $row) {
            $boosts[$row['product_id']] = $row['blend']['boosts']['category'] ?? null;
        }

        self::assertSame(10, $found['debug']['intent']['centroid']);
        self::assertSame(0.1, $boosts[4], 'search.category_match_boost');
        self::assertSame(0.0, $boosts[2]);
        self::assertSame(0, $found['debug']['intent']['filled'], 'under the fill threshold, but category 10 has nothing left to add');

        $plain = $this->controller([], ['truck' => [[10, 0.7], [8, 0.4]]])->search(['q' => 'truck'], true);
        $off = [];
        foreach ($plain['debug']['results'] as $row) {
            $off[$row['product_id']] = $row['blend'];
        }
        self::assertSame(0.0, $off[4]['boosts']['category'], 'feature off: no boost for the same answer');
        $on = array_column($found['debug']['results'], 'blend', 'product_id');
        self::assertGreaterThan($off[4]['score'], $on[4]['score']);
        self::assertSame($off[2]['score'], $on[2]['score'], 'other categories unchanged');
    }

    public function testTheIntentMapAndTheCentroidCombine(): void
    {
        $store = new IntentStore($this->root . '/storage/' . IntentStore::FILE);
        $store->save(['کامیونی' => ['category_ids' => [11]]], $store->read()['version']);
        $found = $this->controller(self::on(), self::TRUCK_GAMES)->search(['q' => 'کامیونی'], true);

        self::assertSame(['کامیونی'], $found['debug']['intent']['keys']);
        self::assertSame([11, 8], $found['debug']['intent']['category_ids']);
        self::assertEqualsCanonicalizing([1, 2, 3, 5], $found['product_ids']);
    }

    public function testKeywordOnlyAndAFailedVpsHaveNoCentroid(): void
    {
        $keywordOnly = $this->controller(self::on(), self::TRUCK_GAMES, null, false)->search(['q' => 'کامیونی'], true);
        self::assertNull($keywordOnly['debug']['category_intent']);
        self::assertSame([], $keywordOnly['product_ids']);
    }

    public function testTheThresholdsArePartOfTheResultCacheKey(): void
    {
        $cache = new Cache(new FakeRedis(), 'search:cache:', 300);
        self::assertSame([], $this->controller([], self::TRUCK_GAMES, $cache)->search(['q' => 'کامیونی'])['product_ids']);
        self::assertSame([2, 3, 5], $this->controller(self::on(), self::TRUCK_GAMES, $cache)->search(['q' => 'کامیونی'])['product_ids'], 'turning it on is not served from the off entry');
        self::assertSame([], $this->controller(self::on(0.7), self::TRUCK_GAMES, $cache)->search(['q' => 'کامیونی'])['product_ids'], 'a new threshold is a new entry');
    }
}
