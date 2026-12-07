<?php

declare(strict_types=1);

namespace App\Tests;

use App\AdminCategories;
use App\AdminOps;
use App\Audit;
use App\Cache;
use App\Categories;
use App\CategoryPriority;
use App\Config;
use App\WarmQueue;

/** M50: a category priority save that changes a factor flushes the result cache and flags a warm-up. */
final class AdminCategoriesRefreshTest extends DatabaseTestCase
{
    private const PREFIX = 'search:cache:';

    private string $storage = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo->exec('DELETE FROM admin_audit');
        $this->storage = TempTree::path('categories-refresh');
        mkdir($this->storage, 0777, true);
    }

    protected function tearDown(): void
    {
        if ($this->storage !== '') {
            TempTree::remove($this->storage);
        }
    }

    /** @param array<string, mixed> $overrides */
    private function page(?FakeRedis $redis, array $overrides = []): AdminCategories
    {
        $config = Config::merge(array_replace_recursive([
            'paths' => ['storage' => $this->storage],
            'redis' => ['enabled' => true],
        ], $overrides));
        $audit = new Audit($this->pdo, 'admin_audit', 180);
        $cache = $redis === null ? null : new Cache($redis, self::PREFIX, 60);

        return new AdminCategories(
            $config,
            $audit,
            '203.0.113.5',
            new CategoryPriority($this->storage . '/' . CategoryPriority::FILE),
            new Categories([
                ['id' => 7, 'name' => 'بازی', 'products' => 3],
                ['id' => 12, 'name' => 'گیفت کارت', 'products' => 1],
            ]),
            new AdminOps($config, $this->pdo, $audit, '203.0.113.5', $cache)
        );
    }

    /** @return array<string, mixed> */
    private function post(AdminCategories $page, array $factors, string $action = AdminCategories::SAVE): array
    {
        return $page->save([
            'action' => $action,
            'version' => $page->store()->read()['version'],
            'f' => $factors,
        ]);
    }

    /** @return array<string, mixed> the newest audit row's detail for the action */
    private function lastDetail(string $action): array
    {
        $rows = (new Audit($this->pdo, 'admin_audit', 180))->latest([$action], 1);
        self::assertNotSame([], $rows, 'no ' . $action . ' audit row');

        return json_decode($rows[0]['detail'], true);
    }

    public function testASaveFlushesOnlyTheResultCacheAndFlagsAWarmUp(): void
    {
        $redis = new FakeRedis();
        $redis->data = [self::PREFIX . 'a' => '1', self::PREFIX . 'b' => '2', 'other-app:x' => 'keep'];

        $result = $this->post($this->page($redis), ['7' => '1.5', '12' => '']);

        self::assertSame('saved', $result['status']);
        self::assertTrue($result['cache_flushed']);
        self::assertTrue($result['warm_requested']);
        self::assertSame(['other-app:x' => 'keep'], $redis->data, 'only the result cache keys went');
        self::assertSame([AdminCategories::WARM_REASON], (new WarmQueue($this->storage))->pending()['reasons']);
        self::assertSame('category_priority', AdminCategories::WARM_REASON);
        self::assertSame(['ok' => true, 'for' => 'category_priority'], $this->lastDetail(Audit::WARM_REQUESTED));
        $save = $this->lastDetail(Audit::CATEGORY_PRIORITY_SAVE);
        self::assertTrue($save['cache_flushed']);
        self::assertTrue($save['warm_requested']);
        self::assertSame(
            'p=categories&saved=saved&flushed=1&warm=1',
            AdminCategories::redirectQuery($result)
        );
    }

    public function testAResetFlushesAndFlagsToo(): void
    {
        $this->post($this->page(new FakeRedis()), ['7' => '2']);
        @unlink($this->storage . '/' . WarmQueue::PENDING_FILE);
        $redis = new FakeRedis();
        $redis->data = [self::PREFIX . 'a' => '1'];

        $result = $this->post($this->page($redis), [], AdminCategories::RESET);

        self::assertSame('reset', $result['status']);
        self::assertTrue($result['cache_flushed']);
        self::assertSame([], $redis->data);
        self::assertSame(['category_priority'], (new WarmQueue($this->storage))->pending()['reasons']);
    }

    public function testASaveThatChangesNothingLeavesTheCacheAlone(): void
    {
        $redis = new FakeRedis();
        $redis->data = [self::PREFIX . 'a' => '1'];

        $result = $this->post($this->page($redis), ['7' => '1', '12' => '1.00']);

        self::assertSame('saved', $result['status']);
        self::assertArrayNotHasKey('cache_flushed', $result);
        self::assertArrayNotHasKey('warm_requested', $result);
        self::assertSame([self::PREFIX . 'a' => '1'], $redis->data);
        self::assertFalse((new WarmQueue($this->storage))->hasFlag());
        self::assertSame('p=categories&saved=saved', AdminCategories::redirectQuery($result));
    }

    public function testAnInvalidSaveFlushesNothing(): void
    {
        $redis = new FakeRedis();
        $redis->data = [self::PREFIX . 'a' => '1'];

        $result = $this->post($this->page($redis), ['7' => '9']);

        self::assertSame('invalid', $result['status']);
        self::assertSame([self::PREFIX . 'a' => '1'], $redis->data);
        self::assertFalse((new WarmQueue($this->storage))->hasFlag());
    }

    public function testRedisDownStillSavesAndReportsTheFailedFlush(): void
    {
        $redis = new FakeRedis();
        $redis->down = true;

        $result = $this->post($this->page($redis), ['7' => '1.25']);

        self::assertSame('saved', $result['status']);
        self::assertFalse($result['cache_flushed']);
        self::assertSame([7 => 1.25], $this->page(null)->store()->read()['factors']);
        self::assertSame('p=categories&saved=saved&flushed=0&warm=1', AdminCategories::redirectQuery($result));
        self::assertStringContainsString('ناموفق', AdminCategories::refreshText($result));
    }

    public function testCacheOffOrWarmAutoOffSaveWithoutFlagOrFlushReport(): void
    {
        $off = $this->post($this->page(null, ['redis' => ['enabled' => false]]), ['7' => '1.5']);
        self::assertSame('saved', $off['status']);
        self::assertArrayNotHasKey('cache_flushed', $off, 'no "flush failed" message when there is no cache');
        self::assertFalse($off['warm_requested']);
        self::assertFalse((new WarmQueue($this->storage))->hasFlag());
        self::assertSame('', AdminCategories::refreshText($off));

        $redis = new FakeRedis();
        $redis->data = [self::PREFIX . 'a' => '1'];
        $manual = $this->post($this->page($redis, ['warm' => ['auto' => false]]), ['7' => '2']);
        self::assertTrue($manual['cache_flushed']);
        self::assertFalse($manual['warm_requested']);
        self::assertSame([], $redis->data);
        self::assertFalse((new WarmQueue($this->storage))->hasFlag());
    }

    public function testWithoutOpsTheSaveOnlyWritesTheFile(): void
    {
        $page = new AdminCategories(
            Config::merge(['paths' => ['storage' => $this->storage]]),
            new Audit($this->pdo, 'admin_audit', 180),
            '203.0.113.5',
            new CategoryPriority($this->storage . '/' . CategoryPriority::FILE),
            new Categories([['id' => 7, 'name' => 'بازی', 'products' => 3]])
        );

        $result = $this->post($page, ['7' => '1.5']);

        self::assertSame('saved', $result['status']);
        self::assertArrayNotHasKey('warm_requested', $result);
        self::assertFalse((new WarmQueue($this->storage))->hasFlag());
    }
}
