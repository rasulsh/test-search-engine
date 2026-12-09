<?php

declare(strict_types=1);

namespace App\Tests;

use App\AdminAliasViews;
use App\Config;
use App\IntentMap;
use App\ProductLoader;
use App\SearchController;
use App\Synonyms;

/**
 * M53: a product whose query word sits only in its enrichment hints (English title, Persian hint
 * "کامیونی") is a keyword hit that survives the hybrid relevance floor, as a solid structured-field
 * hit, below a title match. Production: "کامیونی" matched 5 rows in FULLTEXT and the tester ranked
 * none, because a hint-only hit was weak and the VPS cosine of an English title for a Persian word is
 * low. The fake VPS knows none of the hint products, so only the keyword evidence is in play.
 */
final class SearchControllerHintTest extends DatabaseTestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = TempTree::make('m53_hints');
        mkdir($this->root . '/data');
        IntentMap::clearCache();
        Synonyms::clearCache();
        (new ProductLoader($this->pdo, 'products'))->load([
            ['product_id' => 13067, 'title' => 'Euro Truck Simulator 2', 'hints' => ['کامیونی', 'رانندگی'],
                'stock' => 1, 'popularity' => 90],
            ['product_id' => 15372, 'title' => 'American Truck Simulator', 'hints' => ['بازی کامیونی'],
                'stock' => 1, 'popularity' => 50],
            ['product_id' => 3, 'title' => 'ماشین کامیونی اسباب بازی', 'stock' => 1, 'popularity' => 1],
            // Rare description mention: still weak, still floored.
            ['product_id' => 4, 'title' => 'Steering Wheel', 'description' => 'مناسب بازی کامیونی',
                'stock' => 1, 'popularity' => 99],
            ['product_id' => 5, 'title' => 'Snow Runner', 'hints' => ['کامیونی'], 'stock' => 1, 'popularity' => 10],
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
        $vps = FakeVps::client([
            'queries'  => ['*' => [1.0, 0.0, 0.0, 0.0]],
            // Only an unrelated product is near the query: every hint product is outside the VPS answer.
            'products' => [999 => [0.9, 0.1, 0.0, 0.0]],
        ]);

        return SearchController::fromConfig($this->pdo, $config, $vps, null, false)->search(['q' => $q], true);
    }

    public function testAHintOnlyHitSurvivesTheHybridFloorBelowTheTitleMatch(): void
    {
        $found = $this->search('کامیونی');

        self::assertSame('hybrid', $found['debug']['tier'] ?? 'hybrid');
        self::assertSame(3, $found['product_ids'][0], 'the title match leads');
        foreach ([13067, 15372, 5] as $id) {
            self::assertContains($id, $found['product_ids'], "hint-only hit {$id} is kept");
        }
        self::assertNotContains(4, $found['product_ids'], 'a description mention stays weak');
        $rows = array_column($found['debug']['results'], null, 'product_id');
        self::assertSame(['کامیونی'], $rows[13067]['hints']);
        self::assertSame(['بازی کامیونی'], $rows[15372]['hints']);
        self::assertTrue($rows[13067]['keyword_hit']['solid']);
        self::assertFalse($rows[13067]['keyword_hit']['name_all']);
        self::assertArrayNotHasKey('tier', $rows[13067], 'a ranked row, not an intent fill');
        // Ranked like a structured-field hit: the more popular hint product first among them.
        $rank = array_flip($found['product_ids']);
        self::assertLessThan($rank[5], $rank[13067]);
    }

    public function testTheTesterListsTheHintRowsWithTheirMatchedHint(): void
    {
        $found = $this->search('کامیونی');
        $html = AdminAliasViews::tester([
            'q' => 'کامیونی', 'show' => AdminAliasViews::TESTER_SHOW, 'result' => $found,
            'titles' => [13067 => 'Euro Truck Simulator 2', 15372 => 'American Truck Simulator'],
        ]);

        self::assertStringContainsString('Euro Truck Simulator 2', $html);
        self::assertStringContainsString('<bdi>بازی کامیونی</bdi>', $html);
        self::assertStringNotContainsString('<td colspan="7">', $html, 'ranked rows, not "no results"');
    }

    public function testTheBlocklistAndAZeroWeightStillSwitchTheHintOff(): void
    {
        self::assertSame([3], $this->search('کامیونی', ['hint_blocklist' => 'کامیونی'])['product_ids']);
        self::assertSame([3], $this->search('کامیونی', ['hint_weight' => 0.0])['product_ids']);
    }

    public function testEveryRequiredWordMustBeHeldInANameOrAHint(): void
    {
        // "رانندگی" is a hint of 13067 only, "کامیونی" of 13067 / 15372 / 5: only 13067 holds both.
        $found = $this->search('کامیونی رانندگی');
        self::assertContains(13067, $found['product_ids']);
        self::assertNotContains(15372, $found['product_ids']);
        self::assertNotContains(5, $found['product_ids']);
    }
}
