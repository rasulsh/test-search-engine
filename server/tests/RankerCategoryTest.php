<?php

declare(strict_types=1);

namespace App\Tests;

use App\Ranker;
use PHPUnit\Framework\TestCase;

/** M50: the category priority factor and the per-category match boost in the blend. */
final class RankerCategoryTest extends TestCase
{
    /** No business boosts, floor 0.5, so only the factor under test moves the order. */
    private static function ranker(array $priority, float $categoryBoost = 0.0): Ranker
    {
        return new Ranker(0.0, 0.0, 0.4, 0.6, 0.5, 0.0, $categoryBoost, 0.0, 2, 0, 0.0, 0.0, $priority);
    }

    /** @return array<int, array<string, mixed>> */
    private static function signals(array $ids): array
    {
        $signals = [];
        foreach ($ids as $id => $categories) {
            $signals[$id] = ['stock' => 1, 'popularity' => 1, 'category_ids' => $categories];
        }

        return $signals;
    }

    public function testAHigherPriorityCategoryMovesUp(): void
    {
        $cosines = [1 => 0.9, 2 => 0.85];
        $signals = self::signals([1 => [5], 2 => [7]]);

        $plain = self::ranker([])->blend([], $cosines, $signals, 10);
        $lifted = self::ranker([7 => 1.25])->blend([], $cosines, $signals, 10, [], 0.0, [], true);

        self::assertSame([1, 2], array_column($plain, 'product_id'));
        self::assertSame([2, 1], array_column($lifted, 'product_id'));
        self::assertSame(1.25, $lifted[0]['detail']['category_factor']);
        self::assertSame(1.0, $lifted[1]['detail']['category_factor']);
    }

    public function testTheLargestFactorCountsParentAndChildDoNotStack(): void
    {
        $cosines = [1 => 0.9];
        $signals = self::signals([1 => [5, 7, 9]]);
        $row = self::ranker([5 => 1.5, 7 => 2.0, 9 => 0.5])->blend([], $cosines, $signals, 10, [], 0.0, [], true)[0];
        self::assertSame(2.0, $row['detail']['category_factor']);

        // A lowered child with an unlisted parent: the parent's 1.0 is the largest.
        $row = self::ranker([7 => 0.5])->blend([], $cosines, self::signals([1 => [5, 7]]), 10, [], 0.0, [], true)[0];
        self::assertSame(1.0, $row['detail']['category_factor']);
    }

    public function testAFactorNeverRescuesARowBelowTheFloor(): void
    {
        // Cosine 0.4 / 0.9 * 0.6 = 0.27 relevance: below the 0.5 floor whatever the factor.
        $cosines = [1 => 0.9, 2 => 0.4];
        $ranked = self::ranker([7 => 3.0])->blend([], $cosines, self::signals([1 => [5], 2 => [7]]), 10);
        self::assertSame([1], array_column($ranked, 'product_id'));
    }

    public function testNoCategoryIdsOrNoFactorsIsNeutral(): void
    {
        $cosines = [1 => 0.9];
        $signals = [1 => ['stock' => 1, 'popularity' => 1]];
        $row = self::ranker([7 => 2.0])->blend([], $cosines, $signals, 10, [], 0.0, [], true)[0];
        self::assertSame(1.0, $row['detail']['category_factor']);
        self::assertSame(0, self::ranker([])->settings()['category_priority']);
        self::assertSame(1, self::ranker([7 => 2.0])->settings()['category_priority']);
    }

    /** Problem 2 (before M50): the boost needed every word of every category of the product in the query. */
    public function testTheCategoryBoostMatchesOneOfSeveralCategories(): void
    {
        $cosines = [1 => 0.9, 2 => 0.9];
        $variants = [['کنسول']];
        // Per-category names (bundle with categories.json).
        $named = [
            1 => ['stock' => 1, 'popularity' => 1, 'categories' => ['بازی', 'بازی کامپیوتر']],
            2 => ['stock' => 1, 'popularity' => 1, 'categories' => ['لوازم جانبی', 'کنسول']],
        ];
        $ranked = self::ranker([], 0.2)->blend([], $cosines, $named, 10, [], 0.0, $variants, true);
        self::assertSame([2, 1], array_column($ranked, 'product_id'));
        self::assertSame(0.2, $ranked[0]['detail']['boosts']['category']);
        self::assertSame(0.0, $ranked[1]['detail']['boosts']['category']);

        // A bundle from before M50: the joined text is split on " / ".
        $joined = [
            1 => ['stock' => 1, 'popularity' => 1, 'category' => 'بازی / بازی کامپیوتر'],
            2 => ['stock' => 1, 'popularity' => 1, 'category' => 'لوازم جانبی / کنسول'],
        ];
        $ranked = self::ranker([], 0.2)->blend([], $cosines, $joined, 10, [], 0.0, $variants, true);
        self::assertSame([2, 1], array_column($ranked, 'product_id'));
        self::assertSame(0.2, $ranked[0]['detail']['boosts']['category']);
    }

    public function testAnIntentCategoryMatchesOneOfSeveralCategories(): void
    {
        $cosines = [1 => 0.9, 2 => 0.9];
        $signals = [
            1 => ['stock' => 1, 'popularity' => 1, 'categories' => ['موس']],
            2 => ['stock' => 1, 'popularity' => 1, 'categories' => ['لوازم جانبی', 'لوازم جانبی گیمینگ']],
        ];
        $ranked = self::ranker([], 0.2)->blend(
            [],
            $cosines,
            $signals,
            10,
            [],
            0.0,
            [['فرمون']],
            false,
            ['categories' => ['لوازم جانبی گیمینگ']]
        );
        self::assertSame([2, 1], array_column($ranked, 'product_id'));
    }
}
