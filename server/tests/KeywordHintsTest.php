<?php

declare(strict_types=1);

namespace App\Tests;

use App\Config;
use App\IntentMap;
use App\ProductLoader;
use App\SearchController;
use App\Synonyms;

/**
 * M51: the enrichment hints (`normalized_hints`, pipeline/enrich.py) are a searched field weighted below the
 * tags, the hint blocklist and a zero weight switch a word's hint match off, the debug breakdown names the
 * hint that matched, and a table from before M51 (no column) still searches.
 */
final class KeywordHintsTest extends DatabaseTestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = TempTree::make('m51_hints');
        mkdir($this->root . '/data');
        IntentMap::clearCache();
        Synonyms::clearCache();
        (new ProductLoader($this->pdo, 'products'))->load([
            ['product_id' => 1, 'title' => 'euro truck simulator 2', 'hints' => ['کامیون', 'رانندگی جاده'],
                'popularity' => 90],
            ['product_id' => 2, 'title' => 'کامیون اسباب بازی', 'popularity' => 1],
            ['product_id' => 3, 'title' => 'farming simulator', 'description' => 'رانندگی تراکتور',
                'popularity' => 1],
            ['product_id' => 4, 'title' => 'g29 wheel', 'tags' => 'رانندگی', 'popularity' => 1],
        ]);
    }

    protected function tearDown(): void
    {
        TempTree::removeIfAssigned($this->root);
        IntentMap::clearCache();
        Synonyms::clearCache();
    }

    /** @param array<string, mixed> $search */
    private function search(string $q, array $search = []): array
    {
        $config = Config::defaults();
        $config['paths']['data'] = $this->root . '/data';
        $config['paths']['storage'] = $this->root . '/storage';
        $config['search'] = $search + $config['search'];

        return SearchController::fromConfig($this->pdo, $config, null, null, false)->search(['q' => $q], true);
    }

    public function testAHintMatchIsFoundAndRanksBelowATitleMatch(): void
    {
        $found = $this->search('کامیون');

        self::assertSame([2, 1], $found['product_ids'], 'the title match leads the more popular hint match');
        self::assertSame(['کامیون'], $found['debug']['results'][1]['hints']);
        self::assertArrayNotHasKey('hints', $found['debug']['results'][0]);
    }

    public function testATagMatchOutranksAHintMatchOfTheSameWord(): void
    {
        $found = $this->search('رانندگی');

        self::assertSame(4, $found['product_ids'][0]);
        self::assertContains(1, $found['product_ids']);
        $hints = array_column($found['debug']['results'], 'hints', 'product_id');
        self::assertSame(['رانندگی جاده'], $hints[1]);
    }

    public function testTheBlocklistAndAZeroWeightDropTheHintMatchOnly(): void
    {
        $blocked = $this->search('رانندگی', ['hint_blocklist' => 'خرید, رانندگی']);
        self::assertNotContains(1, $blocked['product_ids'], 'a blocked word never matches a hint');
        self::assertContains(3, $blocked['product_ids'], 'the same word in the description still matches');
        self::assertContains(4, $blocked['product_ids']);
        self::assertArrayNotHasKey('hints', $blocked['debug']['results'][0]);

        $off = $this->search('کامیون', ['hint_weight' => 0.0]);
        self::assertSame([2], $off['product_ids']);
        self::assertSame([2, 1], $this->search('کامیون', ['hint_blocklist' => 'رانندگی'])['product_ids']);
    }

    public function testATableWithoutTheHintsColumnStillSearches(): void
    {
        $this->pdo->exec('ALTER TABLE products DROP COLUMN normalized_hints');

        self::assertSame([2], $this->search('کامیون')['product_ids']);
        self::assertSame([3], $this->search('farming')['product_ids']);
    }
}
