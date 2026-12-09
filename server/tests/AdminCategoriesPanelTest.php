<?php

declare(strict_types=1);

namespace App\Tests;

use App\AdminStrings;
use App\Categories;
use App\CategoryPriority;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

/** M50 over HTTP: the category priority page, its validation, saves, reset and audit rows. */
final class AdminCategoriesPanelTest extends TestCase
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

        self::$root = TempTree::make('categories_panel');
        mkdir(self::$root . '/data');
        file_put_contents(self::$root . '/data/' . Categories::FILE, json_encode([
            ['id' => 7, 'name' => 'بازی', 'products' => 3120],
            ['id' => 12, 'name' => 'گیفت کارت', 'products' => 410],
            // M53: two categories share a name; the panel tells them apart by the parent (or the id).
            ['id' => 71, 'name' => 'لوازم جانبی', 'products' => 20, 'parent' => 'PS5'],
            ['id' => 104, 'name' => 'لوازم جانبی', 'products' => 9],
        ], JSON_UNESCAPED_UNICODE));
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

    private function page(): string
    {
        $response = $this->client->request('GET', '/admin.php?p=categories');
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

        return $this->client->request('POST', '/admin.php?p=categories', $token + $form);
    }

    private function stored(): array
    {
        return (new CategoryPriority(self::$root . '/storage/' . CategoryPriority::FILE))->read()['factors'];
    }

    /** @return list<array<string, mixed>> */
    private function audit(): array
    {
        return self::$pdo->query("SELECT detail FROM admin_audit WHERE action = 'category_priority_save' ORDER BY id")
            ->fetchAll();
    }

    public function testTheRedirectCarriesTheFlushAndWarmUpOutcomeIntoTheMessage(): void
    {
        $response = $this->post(['action' => 'categories_save', 'version' => self::version($this->page()),
            'f' => ['7' => '1.5']]);
        self::assertSame(303, $response['status']);
        // No result cache on the test server: no flush report, no warm-up flag.
        self::assertStringEndsWith('?p=categories&saved=saved', $response['headers']['location'] ?? '');

        $html = $this->client->request('GET', '/admin.php?p=categories&saved=saved&flushed=1&warm=1')['body'];
        $t = AdminStrings::fa();
        self::assertStringContainsString(
            htmlspecialchars($t['categories']['saved'] . $t['ops']['results']['cache_also']
                . $t['ops']['results']['warm_scheduled'], ENT_QUOTES),
            $html
        );
        $failed = $this->client->request('GET', '/admin.php?p=categories&saved=saved&flushed=0')['body'];
        self::assertStringContainsString(htmlspecialchars($t['ops']['results']['cache_not'], ENT_QUOTES), $failed);
    }

    public function testThePageListsTheBundleCategoriesInTheNavigation(): void
    {
        $html = $this->page();
        self::assertStringContainsString('href="?p=categories"', $html);
        self::assertStringContainsString('اولویت دسته‌ها', $html);
        self::assertStringContainsString('گیفت کارت', $html);
        self::assertStringContainsString('name="f[7]" value="1.00"', $html);
        self::assertStringContainsString('data-filter="cat-table"', $html);
        self::assertStringContainsString('لوازم جانبی (PS5)', $html);
        self::assertStringContainsString('لوازم جانبی (#104)', $html);
    }

    public function testASaveStoresOnlyNonNeutralFactorsAndWritesOneAuditRow(): void
    {
        $response = $this->post(['action' => 'categories_save', 'version' => self::version($this->page()),
            'f' => ['7' => '1.25', '12' => '1']]);
        self::assertSame(303, $response['status']);
        self::assertSame([7 => 1.25], $this->stored());
        $rows = $this->audit();
        self::assertCount(1, $rows);
        self::assertSame(
            // The test server has no result cache: nothing flushed, no warm-up flag (admin.php wires AdminOps).
            ['reset' => false, 'total' => 1, 'ids' => [7], 'listed' => 1, 'warm_requested' => false],
            json_decode($rows[0]['detail'], true)
        );
        self::assertStringContainsString('name="f[7]" value="1.25"', $this->page());

        // Persian digits and the Persian decimal separator are accepted.
        $this->post(['action' => 'categories_save', 'version' => self::version($this->page()),
            'f' => ['7' => '۱٫۵', '12' => '1.10']]);
        self::assertSame([7 => 1.5, 12 => 1.1], $this->stored());

        $audit = $this->client->request('GET', '/admin.php?p=audit')['body'];
        self::assertStringContainsString('ذخیرهٔ اولویت دسته‌ها', $audit);
    }

    public function testAnInvalidFactorSavesNothingAndShowsTheForm(): void
    {
        $response = $this->post(['action' => 'categories_save', 'version' => self::version($this->page()),
            'f' => ['7' => '5', '12' => '1.23']]);
        self::assertSame(200, $response['status']);
        self::assertStringContainsString('aria-invalid="true"', $response['body']);
        self::assertStringContainsString('name="f[7]" value="5"', $response['body']);
        self::assertSame([], $this->stored());
        self::assertSame([], $this->audit());
    }

    public function testAnUnknownCategoryOrAMissingCsrfIsRefused(): void
    {
        $version = self::version($this->page());
        self::assertSame(400, $this->post(['action' => 'categories_save', 'version' => $version,
            'f' => ['999' => '2']])['status']);
        self::assertSame(403, $this->post(['action' => 'categories_save', 'version' => $version,
            'f' => ['7' => '2']], false)['status']);
        self::assertSame([], $this->stored());
    }

    public function testAStaleFormIsRefusedAndResetClearsEveryFactor(): void
    {
        $stale = self::version($this->page());
        $this->post(['action' => 'categories_save', 'version' => $stale, 'f' => ['7' => '2']]);
        $response = $this->post(['action' => 'categories_save', 'version' => $stale, 'f' => ['7' => '3']]);
        self::assertSame(200, $response['status']);
        self::assertSame([7 => 2.0], $this->stored());

        self::assertSame(303, $this->post(['action' => 'categories_reset',
            'version' => self::version($this->page())])['status']);
        self::assertSame([], $this->stored());
        self::assertTrue(json_decode($this->audit()[1]['detail'], true)['reset']);
    }
}
