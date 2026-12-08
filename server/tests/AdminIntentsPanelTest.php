<?php

declare(strict_types=1);

namespace App\Tests;

use App\Categories;
use App\IntentMap;
use App\IntentStore;
use App\ProductLoader;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

/** M51 over HTTP: the intent map page: add, edit, delete, validation, import preview / accept, test, audit. */
final class AdminIntentsPanelTest extends TestCase
{
    private static AdminServer $server;
    private static PDO $pdo;
    private static string $root = '';
    private AdminClient $client;
    private string $csrf = '';

    public static function setUpBeforeClass(): void
    {
        $dsn = getenv('SEARCH_TEST_DB_DSN');
        if ($dsn === false || $dsn === '') {
            if (getenv('CI')) {
                self::fail('A test database is required under CI: SEARCH_TEST_DB_DSN is not set');
            }
            self::markTestSkipped('SEARCH_TEST_DB_DSN is not set');
        }
        $user = getenv('SEARCH_TEST_DB_USER') ?: '';
        $password = getenv('SEARCH_TEST_DB_PASSWORD') ?: '';
        $repo = dirname(__DIR__, 2);
        try {
            self::$pdo = new PDO($dsn, $user, $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            self::$pdo->exec('DROP TABLE IF EXISTS products, search_logs, search_events, admin_audit');
            self::$pdo->exec((string) file_get_contents($repo . '/db/schema.sql'));
        } catch (Throwable $e) {
            if (getenv('CI')) {
                self::fail('Cannot seed test database under CI: ' . $e->getMessage());
            }
            self::markTestSkipped('Cannot reach test database: ' . $e->getMessage());
        }
        (new ProductLoader(self::$pdo, 'products'))->load([
            ['product_id' => 1, 'title' => 'euro truck simulator 2', 'category' => 'بازی کامپیوتر',
                'category_ids' => '8', 'tags' => 'truck simulator', 'stock' => 5, 'popularity' => 30],
            ['product_id' => 2, 'title' => 'logitech g29 wheel', 'category' => 'لوازم جانبی',
                'category_ids' => '10', 'stock' => 5, 'popularity' => 90],
        ]);

        self::$root = TempTree::make('intents_panel');
        mkdir(self::$root . '/data');
        file_put_contents(self::$root . '/data/' . Categories::FILE, json_encode([
            ['id' => 8, 'name' => 'بازی کامپیوتر', 'products' => 1],
            ['id' => 10, 'name' => 'لوازم جانبی', 'products' => 1],
        ], JSON_UNESCAPED_UNICODE));
        file_put_contents(self::$root . '/data/' . IntentMap::FILE, json_encode(
            ['فرمون' => ['category' => ['لوازم جانبی']]],
            JSON_UNESCAPED_UNICODE
        ));
        self::$server = new AdminServer([
            'db' => ['dsn' => $dsn, 'user' => $user, 'password' => $password],
            'paths' => [
                'data' => self::$root . '/data',
                'data_incoming' => self::$root . '/data_incoming',
                'storage' => self::$root . '/storage',
            ],
            'admin' => ['trusted_proxies' => '127.0.0.1'],
        ]);
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$server)) {
            self::$server->stop();
        }
        TempTree::removeIfAssigned(self::$root);
    }

    protected function setUp(): void
    {
        self::$pdo->exec('DELETE FROM admin_audit');
        TempTree::remove(self::$root . '/storage');
        $this->client = self::$server->client();
        self::assertSame(303, $this->client->login()['status']);
        $this->csrf = $this->client->csrf();
    }

    private function page(string $query = ''): string
    {
        $response = $this->client->request('GET', '/admin.php?p=intents' . $query);
        self::assertSame(200, $response['status']);

        return $response['body'];
    }

    private static function version(string $html): string
    {
        return preg_match('/name="version" value="([0-9a-f]*)"/', $html, $m) === 1 ? $m[1] : 'NOT-FOUND';
    }

    /** @param array<string, mixed> $form */
    private function post(array $form, bool $csrf = true): array
    {
        $token = $csrf ? ['csrf' => $this->csrf] : [];

        return $this->client->request('POST', '/admin.php?p=intents', $token + $form);
    }

    /** @return array<string, mixed> */
    private function stored(): array
    {
        return (new IntentStore(self::$root . '/storage/' . IntentStore::FILE))->read()['entries'];
    }

    /** @return list<array<string, mixed>> */
    private function audit(): array
    {
        return array_map(
            static fn (string $detail): array => json_decode($detail, true),
            self::$pdo->query("SELECT detail FROM admin_audit WHERE action = 'intent_map_save' ORDER BY id")
                ->fetchAll(PDO::FETCH_COLUMN)
        );
    }

    public function testThePageListsTheBundleEntryAndTheCategoriesInTheNavigation(): void
    {
        $html = $this->page();
        self::assertStringContainsString('href="?p=intents"', $html);
        self::assertStringContainsString('نیت جستجو', $html);
        self::assertStringContainsString('فرمون', $html, 'the bundle entry is listed');
        self::assertStringContainsString('name="cat[]" value="8"', $html);
        self::assertStringContainsString('data-filter="intent-list"', $html);
    }

    public function testAnAddStoresIdsAndNormalizedTagsAndWritesOneAuditRow(): void
    {
        $response = $this->post(['action' => 'intents_save', 'version' => self::version($this->page()),
            'key' => 'كاميوني', 'cat' => ['8'], 'tags' => "Truck Simulator\n"]);
        self::assertSame(303, $response['status']);
        self::assertStringContainsString('p=intents&saved=saved', $response['headers']['location'] ?? '');
        // Arabic kaf / yeh are folded: the key is stored normalized.
        self::assertSame(['کامیونی' => ['category_ids' => [8], 'tags' => ['truck simulator']]], $this->stored());
        $audit = $this->audit();
        self::assertCount(1, $audit);
        self::assertSame(['op' => 'saved', 'total' => 1, 'keys' => ['کامیونی'], 'entries' => 1], array_intersect_key(
            $audit[0],
            array_flip(['op', 'total', 'keys', 'entries'])
        ));
        self::assertStringContainsString('ذخیره', $this->client->request('GET', '/admin.php?p=audit')['body']);
    }

    public function testAnEditMovesTheKeyAndAPanelEntryOverridesTheBundle(): void
    {
        $this->post(['action' => 'intents_save', 'version' => self::version($this->page()),
            'key' => 'کامیونی', 'cat' => ['8'], 'tags' => '']);
        $this->post(['action' => 'intents_save', 'version' => self::version($this->page()),
            'key' => 'کامیون', 'original' => 'کامیونی', 'cat' => ['8'], 'tags' => '']);
        self::assertSame(['کامیون' => ['category_ids' => [8]]], $this->stored());

        // The bundle's key, saved in the panel: the panel's entry wins.
        $this->post(['action' => 'intents_save', 'version' => self::version($this->page()),
            'key' => 'فرمون', 'cat' => ['8'], 'tags' => '']);
        $map = IntentMap::fromDirectory(self::$root . '/data', self::$root . '/storage/' . IntentStore::FILE);
        self::assertSame([8], $map->resolve('فرمون', 4)['category_ids']);
        self::assertSame([], $map->resolve('فرمون', 4)['categories']);
    }

    public function testInvalidEntriesSaveNothing(): void
    {
        $version = self::version($this->page());
        $cases = [
            ['key' => 'x', 'cat' => ['99'], 'tags' => ''],
            ['key' => 'x', 'cat' => [], 'tags' => 'no such tag'],
            ['key' => 'one two three four five', 'cat' => ['8'], 'tags' => ''],
            ['key' => 'x', 'cat' => [], 'tags' => ''],
            ['key' => '  ', 'cat' => ['8'], 'tags' => ''],
        ];
        foreach ($cases as $case) {
            $response = $this->post(['action' => 'intents_save', 'version' => $version] + $case);
            self::assertSame(200, $response['status'], json_encode($case));
            self::assertStringContainsString('class="msg bad" role="alert"', $response['body'], (string) $case['key']);
        }
        self::assertSame([], $this->stored());
        self::assertSame([], $this->audit());
        self::assertSame(403, $this->post(['action' => 'intents_save', 'version' => $version,
            'key' => 'x', 'cat' => ['8']], false)['status']);
        self::assertSame(400, $this->post(['action' => 'nope'])['status']);
    }

    public function testAStaleFormIsRefusedAndDeleteRemovesThePanelEntry(): void
    {
        $stale = self::version($this->page());
        $this->post(['action' => 'intents_save', 'version' => $stale, 'key' => 'a1', 'cat' => ['8'], 'tags' => '']);
        $response = $this->post(['action' => 'intents_save', 'version' => $stale, 'key' => 'b2', 'cat' => ['8'],
            'tags' => '']);
        self::assertSame(200, $response['status']);
        self::assertSame(['a1'], array_keys($this->stored()));

        self::assertSame(303, $this->post(['action' => 'intents_delete', 'version' => self::version($this->page()),
            'key' => 'a1'])['status']);
        self::assertSame([], $this->stored());
        self::assertSame('deleted', $this->audit()[1]['op']);
    }

    public function testTheImportPreviewsCandidatesAndSavesOnlyTheAcceptedValidOnes(): void
    {
        $json = json_encode([
            'کامیونی' => ['category' => ['بازی کامپیوتر'], 'tags' => ['truck simulator']],
            'فرمون' => ['category_ids' => [10]],
            'bad' => ['category_ids' => [99]],
        ], JSON_UNESCAPED_UNICODE);
        $version = self::version($this->page());
        $preview = $this->post(['action' => 'intents_preview', 'version' => $version, 'json' => $json]);
        self::assertSame(200, $preview['status']);
        self::assertStringContainsString('name="accept[]" value="کامیونی"', $preview['body']);
        self::assertSame([], $this->stored(), 'a preview saves nothing');

        $response = $this->post(['action' => 'intents_import', 'version' => $version, 'json' => $json,
            'accept' => ['کامیونی', 'bad']]);
        self::assertSame(303, $response['status']);
        self::assertStringContainsString('saved=imported', $response['headers']['location'] ?? '');
        self::assertSame(
            ['کامیونی' => ['category_ids' => [8], 'tags' => ['truck simulator']]],
            $this->stored(),
            'names map to ids; the invalid and the unaccepted entries are not saved'
        );
        self::assertSame('imported', $this->audit()[0]['op']);

        $bad = $this->post(['action' => 'intents_preview', 'version' => $version, 'json' => '[1, 2]']);
        self::assertSame(200, $bad['status']);
        self::assertStringContainsString('class="msg bad" role="alert"', $bad['body']);
    }

    public function testTheTestShowsTheResolvedIntentAndTheFirstProducts(): void
    {
        $this->post(['action' => 'intents_save', 'version' => self::version($this->page()),
            'key' => 'کامیونی', 'cat' => ['8'], 'tags' => '']);
        $html = $this->page('&test=' . rawurlencode('کامیونی'));

        self::assertStringContainsString('euro truck simulator 2', $html);
        self::assertStringNotContainsString('logitech g29 wheel', $html);
    }
}
