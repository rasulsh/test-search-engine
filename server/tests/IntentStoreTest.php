<?php

declare(strict_types=1);

namespace App\Tests;

use App\IntentMap;
use App\IntentStore;
use App\SettingsStoreException;
use PHPUnit\Framework\TestCase;

/** M51: the panel's intent map file: save, stale check, backups, a corrupt file, the cache version. */
final class IntentStoreTest extends TestCase
{
    private string $dir = '';
    private IntentStore $store;

    protected function setUp(): void
    {
        $this->dir = TempTree::make('intent_store');
        $this->store = new IntentStore($this->dir . '/storage/' . IntentStore::FILE, 2);
        IntentMap::clearCache();
    }

    protected function tearDown(): void
    {
        TempTree::removeIfAssigned($this->dir);
        IntentMap::clearCache();
    }

    public function testAMissingFileIsNoEntryAndNoCacheVersion(): void
    {
        $state = $this->store->read();

        self::assertSame([], $state['entries']);
        self::assertFalse($state['exists']);
        self::assertNull($state['problem']);
        self::assertSame('', $this->store->cacheVersion());
    }

    public function testASaveWritesSortedKeysInAFixedFieldOrderAndReadsBack(): void
    {
        $version = $this->store->save([
            'فرمون' => ['tags' => ['فرمان بازی'], 'category_ids' => [12]],
            'کامیونی' => ['category_ids' => [7], 'tags' => []],
        ], '');

        $raw = (string) file_get_contents($this->store->path());
        self::assertSame(sha1($raw), $version);
        self::assertStringContainsString('کامیونی', $raw, 'unicode is kept, not escaped');
        self::assertLessThan(strpos($raw, '"tags"'), strpos($raw, '"category_ids"'));
        self::assertStringNotContainsString('"tags": []', $raw, 'an empty field is left out');
        $state = $this->store->read();
        self::assertSame(['category_ids' => [7]], $state['entries']['کامیونی']);
        self::assertSame(substr($version, 0, 8), $this->store->cacheVersion());
        self::assertFileExists($this->dir . '/storage/.htaccess');
    }

    public function testAStaleVersionIsRefusedAndNothingChanges(): void
    {
        $first = $this->store->save(['x' => ['category_ids' => [1]]], '');

        try {
            $this->store->save(['y' => ['category_ids' => [2]]], '');
            self::fail('a stale save must be refused');
        } catch (SettingsStoreException $e) {
            self::assertSame('stale', $e->reason());
        }
        self::assertSame($first, $this->store->read()['version']);
    }

    public function testEachChangeKeepsABackupAndOnlyTheNewestAreKept(): void
    {
        $version = '';
        foreach ([1, 2, 3, 4] as $id) {
            $version = $this->store->save(['x' => ['category_ids' => [$id]]], $version);
            usleep(2000);
        }
        // An unchanged save writes no backup.
        self::assertSame($version, $this->store->save(['x' => ['category_ids' => [4]]], $version));

        $backups = $this->store->backups();
        self::assertCount(2, $backups);
        $newest = (string) file_get_contents($this->dir . '/storage/backups/' . $backups[0]);
        self::assertSame(['x' => ['category_ids' => [3]]], json_decode($newest, true));
    }

    public function testACorruptFileIsReportedAndIsNoPanelEntryForTheSearch(): void
    {
        mkdir($this->dir . '/storage');
        file_put_contents($this->store->path(), '{"x": "broken"}');
        mkdir($this->dir . '/data');
        file_put_contents($this->dir . '/data/' . IntentMap::FILE, '{"x": {"tags": ["a"]}}');

        $state = $this->store->read();
        self::assertSame('invalid', $state['problem']);
        self::assertSame([], $state['entries']);
        self::assertSame('', $this->store->cacheVersion());
        $resolved = IntentMap::fromDirectory($this->dir . '/data', $this->store->path())->resolve('x', 4);
        self::assertSame(['a'], $resolved['tags'], 'the bundle entry still answers');

        // The page can still save over it: the version of the corrupt file is the current one.
        $this->store->save(['x' => ['tags' => ['b']]], $state['version']);
        self::assertSame(['x' => ['tags' => ['b']]], $this->store->read()['entries']);
    }

    public function testARelativePathIsRefused(): void
    {
        $this->expectException(SettingsStoreException::class);
        new IntentStore('storage/intent_map.json');
    }
}
