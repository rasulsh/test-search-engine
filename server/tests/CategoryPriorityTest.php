<?php

declare(strict_types=1);

namespace App\Tests;

use App\Categories;
use App\CategoryPriority;
use App\SettingsStoreException;
use PHPUnit\Framework\TestCase;

/** M50: the category priority file and the bundle's categories.json. */
final class CategoryPriorityTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = TempTree::make('category_priority');
    }

    protected function tearDown(): void
    {
        TempTree::removeIfAssigned($this->dir);
    }

    private function store(int $keep = 20): CategoryPriority
    {
        return new CategoryPriority($this->dir . '/storage/' . CategoryPriority::FILE, $keep);
    }

    public function testFactorsAreValidatedOnTheGrid(): void
    {
        foreach ([0.5, 1.0, 1.25, 1.1, 2.95, 3.0] as $ok) {
            self::assertTrue(CategoryPriority::validFactor($ok), (string) $ok);
        }
        foreach ([0.45, 3.05, 1.23, 0.0, -1.0, 10.0] as $bad) {
            self::assertFalse(CategoryPriority::validFactor($bad), (string) $bad);
        }
    }

    public function testParseAcceptsOnlyIdToFactorObjects(): void
    {
        self::assertSame([12 => 1.25, 40 => 0.8], CategoryPriority::parse('{"40": 0.8, "12": 1.25}'));
        self::assertSame([], CategoryPriority::parse('{}'));
        foreach (['[1.2]', '{"x": 1.2}', '{"0": 1.2}', '{"5": "1.2"}', '{"5": 9}', '{"5": 1.23}', 'nope'] as $bad) {
            self::assertNull(CategoryPriority::parse($bad), $bad);
        }
    }

    public function testAMissingFileIsNoFactorAndNoVersion(): void
    {
        self::assertSame(['factors' => [], 'version' => ''], $this->store()->runtime());
        self::assertFalse($this->store()->read()['exists']);
    }

    public function testACorruptFileIsReportedAndIgnored(): void
    {
        mkdir($this->dir . '/storage');
        file_put_contents($this->store()->path(), '{"12": 99}');
        $state = $this->store()->read();
        self::assertSame('invalid', $state['problem']);
        self::assertSame([], $state['factors']);
        self::assertSame(['factors' => [], 'version' => ''], $this->store()->runtime());
    }

    public function testSaveDropsNeutralFactorsKeepsBackupsAndRefusesStaleVersions(): void
    {
        $store = $this->store(2);
        $v1 = $store->save([12 => 1.25, 7 => 1.0], '');
        self::assertSame("{\n    \"12\": 1.25\n}\n", (string) file_get_contents($store->path()));
        self::assertSame([12 => 1.25], $store->read()['factors']);
        self::assertSame(substr($v1, 0, 8), $store->runtime()['version']);

        try {
            $store->save([12 => 2.0], 'not-the-version');
            self::fail('a stale save must be refused');
        } catch (SettingsStoreException $e) {
            self::assertSame('stale', $e->reason());
        }

        $v2 = $store->save([12 => 2.0], $v1);
        $v3 = $store->save([], $v2);
        $store->save([40 => 0.5], $v3);
        self::assertSame([40 => 0.5], $store->read()['factors']);
        self::assertCount(2, $store->backups()); // keeps the newest two
        self::assertFileExists($this->dir . '/storage/.htaccess');
    }

    public function testCategoriesParseNamesAndIds(): void
    {
        $list = [
            ['id' => 12, 'name' => 'بازی', 'products' => 3],
            ['id' => 40, 'name' => 'بازی کامپیوتر', 'products' => 2],
            ['id' => 41, 'name' => '', 'products' => 1],
        ];
        self::assertSame($list, Categories::parse((string) json_encode($list)));
        foreach (
            ['{"a": 1}', '[{"id": 0, "name": "x", "products": 1}]', '[{"id": 1, "name": "x"}]',
            '[{"id": 1, "name": "x", "products": 1}, {"id": 1, "name": "y", "products": 1}]'] as $bad
        ) {
            self::assertNull(Categories::parse($bad), $bad);
        }

        $categories = new Categories($list);
        self::assertSame(['بازی کامپیوتر', 'بازی'], $categories->names([40, 12, 41, 99]));
        self::assertSame(['ids' => [40], 'unknown' => ['کنسول']], $categories->idsFor(['بازی کامپیوتر', 'کنسول']));
        self::assertSame([12, 40], Categories::parseIds('12, 40,,x'));
        self::assertTrue(Categories::fromDirectory($this->dir . '/missing')->isEmpty());
    }

    public function testAParentIsKeptAndLabelsTellApartCategoriesSharingAName(): void
    {
        $list = [
            ['id' => 12, 'name' => 'بازی', 'products' => 3, 'parent' => 'PS5'],
            ['id' => 71, 'name' => 'لوازم جانبی', 'products' => 2, 'parent' => 'PS5'],
            ['id' => 104, 'name' => 'لوازم جانبی', 'products' => 1, 'parent' => 'PS4'],
            ['id' => 105, 'name' => 'لوازم جانبی', 'products' => 1],
            ['id' => 300, 'name' => '', 'products' => 1, 'parent' => 'PS5'],
        ];
        self::assertSame($list, Categories::parse((string) json_encode($list)));
        self::assertNull(Categories::parse('[{"id": 1, "name": "x", "products": 1, "parent": 5}]'));
        self::assertSame(
            [['id' => 1, 'name' => 'x', 'products' => 1]],
            Categories::parse('[{"id": 1, "name": "x", "products": 1, "parent": ""}]'),
            'an empty parent is no parent'
        );
        self::assertSame([
            12 => 'بازی',
            71 => 'لوازم جانبی (PS5)',
            104 => 'لوازم جانبی (PS4)',
            105 => 'لوازم جانبی (#105)',
            300 => '',
        ], Categories::labels($list));
    }
}
