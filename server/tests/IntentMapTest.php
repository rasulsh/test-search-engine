<?php

declare(strict_types=1);

namespace App\Tests;

use App\IntentMap;
use PHPUnit\Framework\TestCase;

final class IntentMapTest extends TestCase
{
    private const NONE = ['categories' => [], 'tags' => [], 'category_ids' => [], 'keys' => []];

    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = TempTree::path('intent');
        mkdir($this->dir, 0777, true);
        IntentMap::clearCache();
    }

    protected function tearDown(): void
    {
        TempTree::removeIfAssigned($this->dir);
        IntentMap::clearCache();
    }

    private function write(string $json): void
    {
        file_put_contents($this->dir . '/' . IntentMap::FILE, $json);
    }

    public function testLoadsTheBundleFileAndResolvesAKeyFoundWhole(): void
    {
        $this->write(json_encode([
            'فرمون' => ['category' => ['لوازم جانبی گیمینگ'], 'tags' => ['فرمان بازی']],
            'شوتر' => ['tags' => ['شوتر']],
        ], JSON_UNESCAPED_UNICODE));

        $map = IntentMap::fromDirectory($this->dir);

        self::assertSame(
            ['categories' => ['لوازم جانبی گیمینگ'], 'tags' => ['فرمان بازی'], 'category_ids' => [],
                'keys' => ['فرمون']],
            $map->resolve('فرمون', 4)
        );
        self::assertSame(
            ['categories' => ['لوازم جانبی گیمینگ'], 'tags' => ['فرمان بازی', 'شوتر'], 'category_ids' => [],
                'keys' => ['فرمون', 'شوتر']],
            $map->resolve('بهترین فرمون شوتر', 4)
        );
        self::assertSame(self::NONE, $map->resolve('موس', 4));
    }

    public function testKeysAndNamesAreNormalizedOnLoadAndMatchOnWholeTokensOnly(): void
    {
        // A hand-edited server file with a Latin-case key, Arabic ye / kaf and a phrase key.
        $this->write(json_encode([
            'Racing Wheel' => ['category' => ['كنسول  بازي']],
        ], JSON_UNESCAPED_UNICODE));
        $map = IntentMap::fromDirectory($this->dir);

        self::assertSame(['کنسول بازی'], $map->resolve('racing wheel', 4)['categories']);
        self::assertSame(['racing wheel'], $map->resolve('best racing wheel xl', 4)['keys']);
        self::assertSame(self::NONE, $map->resolve('racing', 4)); // part of the phrase
        self::assertSame(self::NONE, $map->resolve('racing wheels', 4)); // not a substring
    }

    public function testTheLongestPhraseWinsAndTermsAreBounded(): void
    {
        $this->write(json_encode([
            'a' => ['tags' => ['ta']],
            'a b' => ['tags' => ['tab']],
            'c' => ['tags' => ['tc']],
            'd' => ['tags' => ['td']],
        ]));
        $map = IntentMap::fromDirectory($this->dir);

        self::assertSame(['tab'], $map->resolve('a b', 4)['tags']);
        self::assertSame(['ta', 'tc', 'td'], $map->resolve('a c d', 4)['tags']);
        self::assertSame(['ta', 'tc'], $map->resolve('a c d', 2)['tags']);
        self::assertSame(self::NONE, $map->resolve('a', 0));
    }

    public function testMissingFileIsAnEmptyMapWithoutError(): void
    {
        $map = IntentMap::fromDirectory($this->dir);

        self::assertSame(self::NONE, $map->resolve('فرمون', 4));
    }

    public function testUnreadableOrInvalidFileIsAnEmptyMapAtSearchTime(): void
    {
        $this->write('{"a": ["not an object"]}');

        self::assertSame(self::NONE, IntentMap::fromDirectory($this->dir)->resolve('a', 4));
    }

    public function testParseValidatesTheShape(): void
    {
        self::assertSame([], IntentMap::parse('{}'));
        self::assertNotNull(IntentMap::parse('{"a": {"category": ["x"]}}'));
        self::assertNotNull(IntentMap::parse('{"a": {"tags": ["x"], "category": []}}'));
        self::assertNotNull(IntentMap::parse('{"a": {"category_ids": [12, 40]}}'));
        foreach (
            ['', '[]x', '["a"]', '{"a": "x"}', '{"a": {}}', '{"a": {"colour": ["x"]}}',
            '{"a": {"tags": "x"}}', '{"a": {"tags": [1]}}', '{"a": {"tags": {"k": "x"}}}',
            '{"a": {"category_ids": ["12"]}}', '{"a": {"category_ids": [0]}}', '{"a": {"category_ids": 12}}'] as $bad
        ) {
            self::assertNull(IntentMap::parse($bad), $bad);
        }
    }

    public function testACachedMapFollowsTheFileWhenItChanges(): void
    {
        $this->write('{"a": {"tags": ["one"]}}');
        self::assertSame(['one'], IntentMap::fromDirectory($this->dir)->resolve('a', 4)['tags']);

        $this->write('{"a": {"tags": ["two", "extra"]}}');

        self::assertSame(['two', 'extra'], IntentMap::fromDirectory($this->dir)->resolve('a', 4)['tags']);
    }

    public function testCategoryIdsResolveAlongsideNames(): void
    {
        $this->write('{"کامیونی": {"category_ids": [12, 40], "tags": ["truck"]}, "شوتر": {"category_ids": [40]}}');
        $resolved = IntentMap::fromDirectory($this->dir)->resolve('کامیونی شوتر', 4);

        self::assertSame([12, 40], $resolved['category_ids']);
        self::assertSame(['truck'], $resolved['tags']);
        self::assertSame(['کامیونی', 'شوتر'], $resolved['keys']);
    }

    /** M51: the panel's file is merged over the bundle's, the panel's entry winning whole per normalized key. */
    public function testThePanelFileWinsPerKeyOverTheBundleFile(): void
    {
        $this->write(json_encode([
            'فرمون' => ['category' => ['لوازم جانبی گیمینگ']],
            'شوتر' => ['tags' => ['شوتر']],
        ], JSON_UNESCAPED_UNICODE));
        $panel = $this->dir . '/panel.json';
        file_put_contents($panel, json_encode(
            ['کامیونی' => ['category_ids' => [12]], 'فرمون' => ['tags' => ['فرمان']]],
            JSON_UNESCAPED_UNICODE
        ));

        $map = IntentMap::fromDirectory($this->dir, $panel);

        self::assertSame([], $map->resolve('فرمون', 4)['categories'], 'the panel entry replaces the bundle entry');
        self::assertSame(['فرمان'], $map->resolve('فرمون', 4)['tags']);
        self::assertSame(['شوتر'], $map->resolve('شوتر', 4)['tags'], 'a bundle-only key stays');
        self::assertSame([12], $map->resolve('کامیونی', 4)['category_ids'], 'a panel-only key is added');
        self::assertSame('panel', $map->entries()['فرمون']['source']);
        self::assertSame('bundle', $map->entries()['شوتر']['source']);

        // A corrupt panel file is no panel entry at all; a missing one likewise.
        $bundleOnly = ['لوازم جانبی گیمینگ'];
        file_put_contents($panel, '{"x": "broken"}');
        self::assertSame($bundleOnly, IntentMap::fromDirectory($this->dir, $panel)->resolve('فرمون', 4)['categories']);
        unlink($panel);
        self::assertSame($bundleOnly, IntentMap::fromDirectory($this->dir, $panel)->resolve('فرمون', 4)['categories']);
    }
}
