<?php

declare(strict_types=1);

namespace App\Tests;

use App\AdminIntents;
use App\AdminOps;
use App\AdminSettings;
use App\Audit;
use App\Cache;
use App\Categories;
use App\Config;
use App\IntentStore;
use App\SettingsStore;
use App\WarmQueue;

/**
 * M51: an intent map save that changes the file, and a settings save that changes the hint blocklist (or another
 * key of AdminSettings::REFRESH_KEYS), flush the result cache and flag a warm-up with their own reason.
 */
final class AdminIntentsRefreshTest extends DatabaseTestCase
{
    private const PREFIX = 'search:cache:';

    private string $storage = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo->exec('DELETE FROM admin_audit');
        $this->storage = TempTree::path('intents-refresh');
        mkdir($this->storage, 0777, true);
    }

    protected function tearDown(): void
    {
        if ($this->storage !== '') {
            TempTree::remove($this->storage);
        }
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        return Config::merge(['paths' => ['storage' => $this->storage, 'data' => $this->storage . '/data'],
            'redis' => ['enabled' => true]]);
    }

    private function ops(FakeRedis $redis): AdminOps
    {
        return new AdminOps(
            $this->config(),
            $this->pdo,
            new Audit($this->pdo, 'admin_audit', 180),
            '203.0.113.5',
            new Cache($redis, self::PREFIX, 60)
        );
    }

    private function intents(FakeRedis $redis): AdminIntents
    {
        return new AdminIntents(
            $this->config(),
            $this->pdo,
            new Audit($this->pdo, 'admin_audit', 180),
            '203.0.113.5',
            new IntentStore($this->storage . '/' . IntentStore::FILE),
            new Categories([['id' => 8, 'name' => 'بازی کامپیوتر', 'products' => 1]]),
            $this->ops($redis)
        );
    }

    /** @return array<string, mixed> */
    private function lastDetail(string $action): array
    {
        $rows = (new Audit($this->pdo, 'admin_audit', 180))->latest([$action], 1);
        self::assertNotSame([], $rows, 'no ' . $action . ' audit row');

        return json_decode($rows[0]['detail'], true);
    }

    public function testAnIntentSaveFlushesTheResultCacheAndFlagsAWarmUp(): void
    {
        $redis = new FakeRedis();
        $redis->data = [self::PREFIX . 'a' => '1', 'other-app:x' => 'keep'];
        $page = $this->intents($redis);

        $result = $page->handle(['action' => AdminIntents::SAVE, 'version' => '', 'key' => 'کامیونی',
            'cat' => ['8'], 'tags' => '']);

        self::assertSame('saved', $result['status']);
        self::assertTrue($result['cache_flushed']);
        self::assertTrue($result['warm_requested']);
        self::assertSame(['other-app:x' => 'keep'], $redis->data);
        self::assertSame(['intent_map'], (new WarmQueue($this->storage))->pending()['reasons']);
        self::assertSame(['ok' => true, 'for' => 'intent_map'], $this->lastDetail(Audit::WARM_REQUESTED));
        self::assertTrue($this->lastDetail(Audit::INTENT_MAP_SAVE)['cache_flushed']);
        self::assertSame('p=intents&saved=saved&flushed=1&warm=1&n=1', AdminIntents::redirectQuery($result));

        // The same entry saved again changes nothing: no flush, no audit row.
        @unlink($this->storage . '/' . WarmQueue::PENDING_FILE);
        $redis->data = [self::PREFIX . 'b' => '1'];
        $again = $page->handle(['action' => AdminIntents::SAVE, 'version' => $page->store()->read()['version'],
            'key' => 'کامیونی', 'cat' => ['8'], 'tags' => '']);
        self::assertSame('saved', $again['status']);
        self::assertArrayNotHasKey('cache_flushed', $again);
        self::assertSame([self::PREFIX . 'b' => '1'], $redis->data);
        self::assertFalse((new WarmQueue($this->storage))->hasFlag());
    }

    public function testAHintBlocklistSaveFlushesWithItsOwnReasonAndAnUnrelatedKeyDoesNot(): void
    {
        $redis = new FakeRedis();
        $redis->data = [self::PREFIX . 'a' => '1'];
        $store = new SettingsStore($this->storage . '/settings.json');
        $settings = new AdminSettings(
            $this->config(),
            [],
            new Audit($this->pdo, 'admin_audit', 180),
            '203.0.113.5',
            $store,
            $this->ops($redis)
        );

        $result = $settings->submit(['v' => ['search.hint_blocklist' => 'خرید,ارزان'], 'version' => ''], true);

        self::assertSame('saved', $result['status'], json_encode($result['errors'] ?? []));
        self::assertTrue($result['cache_flushed']);
        self::assertSame([], $redis->data);
        self::assertSame(['hint_blocklist'], (new WarmQueue($this->storage))->pending()['reasons']);
        self::assertTrue($this->lastDetail(Audit::SETTINGS_SAVE)['cache_flushed']);

        @unlink($this->storage . '/' . WarmQueue::PENDING_FILE);
        $redis->data = [self::PREFIX . 'b' => '1'];
        $other = $settings->submit(['v' => ['logs.refresh_seconds' => '45'],
            'version' => $store->read()['version']], true);
        self::assertSame('saved', $other['status'], json_encode($other['errors'] ?? []));
        self::assertArrayNotHasKey('cache_flushed', $other);
        self::assertSame([self::PREFIX . 'b' => '1'], $redis->data);
        self::assertFalse((new WarmQueue($this->storage))->hasFlag());
    }

    public function testACategoryIntentSettingSaveFlushesAndFlagsAWarmUp(): void
    {
        $redis = new FakeRedis();
        $store = new SettingsStore($this->storage . '/settings.json');
        $settings = new AdminSettings(
            $this->config(),
            [],
            new Audit($this->pdo, 'admin_audit', 180),
            '203.0.113.5',
            $store,
            $this->ops($redis)
        );
        foreach (
            [
                ['search.category_intent_enabled' => '1'],
                ['search.category_intent_min_score' => '0.55'],
                ['search.category_intent_margin' => '0.05'],
            ] as $change
        ) {
            @unlink($this->storage . '/' . WarmQueue::PENDING_FILE);
            $redis->data = [self::PREFIX . 'a' => '1'];
            $result = $settings->submit(['v' => $change, 'version' => $store->read()['version']], true);

            self::assertSame('saved', $result['status'], json_encode($result['errors'] ?? []));
            self::assertTrue($result['cache_flushed'], (string) key($change));
            self::assertSame([], $redis->data);
            self::assertSame(['settings'], (new WarmQueue($this->storage))->pending()['reasons']);
        }
    }
}
