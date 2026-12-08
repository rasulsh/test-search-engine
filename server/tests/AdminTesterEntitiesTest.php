<?php

declare(strict_types=1);

namespace App\Tests;

use App\AdminAliasViews;
use PHPUnit\Framework\TestCase;

/** M44: the tester page shows the brands / platforms the query named and the brand asked for and not found. */
final class AdminTesterEntitiesTest extends TestCase
{
    /**
     * @param array<string, mixed>|null $entities
     * @param array<string, mixed>|null $categoryIntent the M52 debug block
     */
    private function page(?array $entities, ?array $categoryIntent = null): string
    {
        return AdminAliasViews::tester([
            'q' => 'مانیتور شیامی',
            'titles' => [1 => 'مانیتور ایسوس'],
            'result' => [
                'query' => ['raw' => 'مانیتور شیامی', 'normalized' => 'مانیتور شیامی'],
                'did_you_mean' => null, 'did_you_mean_applied' => false, 'count' => 1, 'product_ids' => [1],
                'debug' => [
                    'tier' => 'keyword_only',
                    'entities' => $entities,
                    'category_intent' => $categoryIntent,
                    'results' => [[
                        'product_id' => 1, 'rank' => 1, 'pinned' => false, 'blend' => null,
                        'keyword_hit' => ['match_type' => 'title', 'score' => 1.0, 'title_match' => true,
                            'field_match' => false, 'name_all' => true, 'coverage' => 0.5],
                    ]],
                ],
            ],
        ]);
    }

    public function testTheBrandAskedForAndNotFoundIsListed(): void
    {
        $html = $this->page([
            'brands' => ['xiaomi'], 'platforms' => ['ps4'], 'active' => ['brand' => false, 'platform' => false],
            'brand_unmatched' => ['xiaomi'],
        ]);

        self::assertStringContainsString('برند و پلتفرم شناخته‌شده', $html);
        self::assertStringContainsString('xiaomi، ps4', $html);
        self::assertStringContainsString('برندِ خواسته‌شده که در نتایج نیست', $html);
        self::assertStringContainsString('کلمهٔ کامل در عنوان', $html, 'the new match type has a Persian label');
    }

    public function testTheRecognizedConditionIsShownInPersian(): void
    {
        $base = ['brands' => [], 'platforms' => ['ps4'], 'brand_unmatched' => []];
        $active = ['brand' => false, 'platform' => true, 'condition' => true];

        $used = $this->page($base + ['condition' => 'used', 'active' => $active]);
        self::assertStringContainsString('وضعیت کالا در عبارت', $used);
        self::assertStringContainsString('کارکرده: محصولات کارکرده بالاتر', $used);

        $new = $this->page($base + ['condition' => 'new', 'active' => $active]);
        self::assertStringContainsString('آکبند: محصولات کارکرده پایین‌تر', $new);

        $none = $this->page($base + ['condition' => null, 'active' => $active]);
        self::assertStringContainsString('بدون واژهٔ وضعیت (پیش‌فرض نو)', $none);

        $off = $this->page($base + ['condition' => null, 'active' => ['brand' => false, 'platform' => true]]);
        self::assertStringNotContainsString('وضعیت کالا در عبارت', $off, 'no condition data: no row');
    }

    public function testNothingIsShownWhenTheQueryNamedNoEntity(): void
    {
        $html = $this->page(null);

        self::assertStringNotContainsString('برند و پلتفرم شناخته‌شده', $html);
        self::assertStringNotContainsString('برندِ خواسته‌شده که در نتایج نیست', $html);
    }

    public function testAMatchedBrandListsNoUnmatchedRow(): void
    {
        $html = $this->page([
            'brands' => ['asus'], 'platforms' => [], 'active' => ['brand' => true, 'platform' => false],
            'brand_unmatched' => [],
        ]);

        self::assertStringContainsString('برند و پلتفرم شناخته‌شده', $html);
        self::assertStringNotContainsString('برندِ خواسته‌شده که در نتایج نیست', $html);
    }

    public function testTheCategoryIntentShowsTheNearestCategoriesAndTheVerdict(): void
    {
        $block = [
            'accepted' => true, 'reason' => 'ok', 'id' => 8, 'name' => 'بازی کامپیوتر', 'score' => 0.62,
            'margin' => 0.12, 'min_score' => 0.5, 'min_margin' => 0.03,
            'candidates' => [
                ['id' => 8, 'score' => 0.62, 'name' => 'بازی کامپیوتر'], ['id' => 10, 'score' => 0.5, 'name' => ''],
            ],
        ];
        $html = $this->page(null, $block);
        self::assertStringContainsString('دستهٔ نزدیک به معنای پرسش', $html);
        self::assertStringContainsString('#8 بازی کامپیوتر (0.620)، #10 (0.500)', $html);
        self::assertStringContainsString(
            'دستهٔ اول نیت پرسش حساب شد (شباهت دست‌کم 0.500، فاصله از دستهٔ دوم 0.120).',
            $html
        );

        $html = $this->page(null, ['accepted' => false, 'reason' => 'small_margin', 'margin' => 0.01] + $block);
        self::assertStringContainsString('نیت حساب نشد: فاصلهٔ دستهٔ اول از دوم (0.010) کمتر از 0.030 است.', $html);

        self::assertStringNotContainsString('دستهٔ نزدیک به معنای پرسش', $this->page(null), 'feature off: no row');
    }
}
