<?php

/**
 * The admin panel (M39): one entry file, routed with `?p=`. Persian RTL, username + password
 * login, its own session, CSRF on every POST, HTTPS only. Pages: status, ops, settings (M46), aliases (M41),
 * categories (M50), intents (M51), synonyms, tester, analytics, vps (M47), logs, audit, help.
 * `?p=analytics&format=json` is the dashboard's JSON for a logged-in session.
 * Setup and settings: docs/ADMIN.md.
 */

declare(strict_types=1);

use App\AdminAuth;
use App\AdminAliases;
use App\AdminCategories;
use App\AdminIntents;
use App\AdminIntentsViews;
use App\AdminAliasViews;
use App\AdminOps;
use App\AdminOpsViews;
use App\AdminPage;
use App\AdminSettings;
use App\AdminSettingsViews;
use App\AdminStatus;
use App\AdminStrings;
use App\AdminViews;
use App\AdminVps;
use App\AdminVpsViews;
use App\Analytics;
use App\AnalyticsPage;
use App\Audit;
use App\Config;
use App\ConfigDoctor;
use App\Db;
use App\GoldenEval;
use App\LogsPage;
use App\Paging;
use App\ProductDetails;
use App\Reload;
use App\SearchController;
use App\Synonyms;
use App\VpsCallReport;
use App\WarmQueue;

/** @var array<string, mixed> $config */
if (!isset($config)) {
    $appBase = require __DIR__ . '/app_base.php';
    $config = require $appBase . '/bootstrap.php';
}

$fa = AdminStrings::fa();
$nonce = base64_encode(random_bytes(16));
$mount = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
$ctx = ['nonce' => $nonce, 'fonts' => $mount . '/fonts/vazirmatn/', 'csrf' => ''];

header('Cache-Control: no-store');
header('Pragma: no-cache');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header(
    "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; font-src 'self'; img-src data:; "
    . "script-src 'nonce-{$nonce}'; connect-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'"
);

$respond = static function (int $status, string $html): void {
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    echo $html;
};
$refuse = static fn (int $status, string $message) => $respond(
    $status,
    AdminPage::bare($fa['title'], AdminViews::notice($message), $ctx)
);
$redirect = static function (string $query): void {
    http_response_code(303);
    header('Location: ?' . $query);
};

$admin = $config['admin'];
if (!AdminAuth::configured($admin)) {
    $refuse(503, $fa['errors']['not_configured']);
    return;
}
$auth = new AdminAuth($admin);
if (!$auth->isHttps($_SERVER)) {
    $refuse(403, $fa['errors']['https_required']);
    return;
}
$ip = $auth->clientIp($_SERVER);
if (!$auth->ipAllowed($ip)) {
    $refuse(403, $fa['errors']['forbidden_ip']);
    return;
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'POST') {
    $refuse(405, $fa['errors']['method']);
    return;
}

try {
    $pdo = (new Db($config['db']))->pdo();
    $audit = new Audit($pdo, (string) $config['db']['admin_audit_table'], (int) $admin['audit_retention_days']);
    $auth = new AdminAuth($admin, $audit);
    $auth->start($mount);

    $pages = [
        'status', 'ops', 'settings', 'aliases', 'categories', 'intents', 'synonyms', 'tester', 'analytics', 'vps',
        'logs', 'audit', 'help',
    ];
    $page = (string) ($_GET['p'] ?? 'status');
    $json = $page === 'analytics' && ($_GET['format'] ?? '') === 'json';
    $state = $auth->check(time(), $json);
    $csrf = $auth->csrfToken();
    $ctx['csrf'] = $csrf;

    if ($state !== 'ok') {
        if ($page === 'login' && $method === 'POST') {
            if (!$auth->csrfValid((string) ($_POST['csrf'] ?? ''))) {
                $form = AdminViews::login($csrf, $fa['errors']['csrf']);
                $respond(403, AdminPage::bare($fa['login']['title'], $form, $ctx));
                return;
            }
            $result = $auth->attemptLogin(
                (string) ($_POST['username'] ?? ''),
                (string) ($_POST['password'] ?? ''),
                $ip,
                time()
            );
            if ($result === 'ok') {
                $next = (string) ($_GET['next'] ?? '');
                $redirect('p=' . (in_array($next, $pages, true) ? $next : 'status'));
                return;
            }
            $throttled = $result === 'throttled';
            $form = AdminViews::login($csrf, $fa['errors'][$throttled ? 'throttled' : 'invalid']);
            $respond($throttled ? 429 : 401, AdminPage::bare($fa['login']['title'], $form, $ctx));
            return;
        }
        if ($page !== 'login') {
            if ($json) {
                http_response_code(401);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['error' => 'unauthorized'], JSON_UNESCAPED_UNICODE);
                return;
            }
            $reason = ['idle' => 'idle', 'expired' => 'expired'][$state] ?? '';
            $next = in_array($page, $pages, true) ? $page : '';
            $redirect(http_build_query(array_filter(['p' => 'login', 'r' => $reason, 'next' => $next])));
            return;
        }
        $notice = match ((string) ($_GET['r'] ?? '')) {
            'idle' => [$fa['login']['idle'], 'bad'],
            'expired' => [$fa['login']['expired'], 'bad'],
            'out' => [$fa['login']['logged_out'], 'ok'],
            default => ['', 'bad'],
        };
        $respond(200, AdminPage::bare($fa['login']['title'], AdminViews::login($csrf, $notice[0], $notice[1]), $ctx));
        return;
    }

    // Logged in from here on.
    if ($method === 'POST' && !$auth->csrfValid((string) ($_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        $refuse(403, $fa['errors']['csrf']);
        return;
    }
    if ($page === 'logout') {
        if ($method !== 'POST') {
            $refuse(405, $fa['errors']['method']);
            return;
        }
        $auth->logout($ip);
        $redirect('p=login&r=out');
        return;
    }
    if ($page === 'login') {
        $redirect('p=status');
        return;
    }
    $writable = ['ops', 'aliases', 'settings', 'vps', 'categories', 'intents'];
    if (!in_array($page, $pages, true) || ($method !== 'GET' && !in_array($page, $writable, true))) {
        $unknown = !in_array($page, $pages, true);
        $refuse($unknown ? 404 : 405, $fa['errors'][$unknown ? 'not_found' : 'method']);
        return;
    }
    $aliasPost = null;
    $settingsPost = null;
    $categoriesPost = null;
    $intentsPost = null;
    if ($method === 'POST' && $page === 'intents') {
        // A save that changes the panel's intent map flushes the result cache and flags a warm-up (reason intent_map).
        $intentOps = new AdminIntents($config, $pdo, $audit, $ip, null, null, new AdminOps($config, $pdo, $audit, $ip));
        $intentsPost = $intentOps->handle($_POST);
        if ($intentsPost['status'] === 'rejected') {
            $refuse(400, $fa['intents']['status']['rejected']);
            return;
        }
        if (in_array($intentsPost['status'], ['saved', 'deleted', 'imported'], true)) {
            $redirect(AdminIntents::redirectQuery($intentsPost));
            return;
        }
        // A preview, or not saved: the page again, with what was typed.
    } elseif ($method === 'POST' && $page === 'categories') {
        // A save that changes a factor flushes the result cache and flags a warm-up (reason category_priority).
        $categoryOps = new AdminCategories($config, $audit, $ip, null, null, new AdminOps($config, $pdo, $audit, $ip));
        $categoriesPost = $categoryOps->save($_POST);
        if ($categoriesPost['status'] === 'rejected') {
            $refuse(400, $fa['categories']['status']['rejected']);
            return;
        }
        if (in_array($categoriesPost['status'], ['saved', 'reset'], true)) {
            $redirect(AdminCategories::redirectQuery($categoriesPost));
            return;
        }
        // Not saved: the page again, with what was typed.
    } elseif ($method === 'POST' && $page === 'aliases') {
        $aliasOps = new AdminAliases($config, $pdo, $audit, $ip);
        $action = (string) ($_POST['action'] ?? '');
        $mode = ['alias_save' => 'group', 'alias_delete' => 'delete', 'alias_raw' => 'raw'][$action] ?? null;
        if ($action === 'alias_restore') {
            $outcome = $aliasOps->restore((string) ($_POST['backup'] ?? ''), (string) ($_POST['version'] ?? ''));
            $tab = 'history';
        } elseif ($mode !== null) {
            $outcome = $aliasOps->save($mode, $_POST);
            $tab = $mode === 'raw' ? 'advanced' : 'groups';
        } else {
            $refuse(400, $fa['errors']['method']);
            return;
        }
        // The page, page size and search of the groups table come back with the form (hidden fields).
        $listState = array_filter([
            'q' => trim((string) ($_POST['q'] ?? '')), 'per' => (string) ($_POST['per'] ?? ''),
            'page' => (string) ($_POST['page'] ?? ''),
        ], static fn (string $v): bool => $v !== '');
        if (in_array($outcome['status'], ['saved', 'restored'], true)) {
            $redirect(http_build_query(['p' => 'aliases', 'tab' => $tab, 'saved' => $outcome['status']]
                + ($tab === 'groups' ? $listState : [])));
            return;
        }
        // Not saved: show the same page again with what was typed and what is wrong with it.
        $aliasPost = [
            'tab' => $tab,
            'result' => $outcome,
            'form' => ['version' => (string) ($_POST['version'] ?? '')] + ($mode === 'group'
                ? ['index' => (string) ($_POST['index'] ?? ''), 'terms' => (string) ($_POST['terms'] ?? '')]
                : []),
            'raw_text' => $mode === 'raw' ? (string) ($_POST['json'] ?? '') : null,
            'list' => $listState,
        ];
    } elseif ($method === 'POST' && $page === 'vps') {
        // "Probe now": one GET /health, recorded in vps_calls and in the audit trail.
        if (($_POST['action'] ?? '') !== 'vps_probe') {
            $refuse(400, $fa['errors']['method']);
            return;
        }
        session_write_close();
        $probe = (new AdminVps($config, $pdo, $audit, $ip))->probe();
        $redirect(http_build_query(['p' => 'vps', 'probed' => $probe['outcome'], 'ms' => $probe['duration_ms']]));
        return;
    } elseif ($method === 'POST' && $page === 'settings') {
        $layers ??= Config::layers(Config::file());
        // M51: a change to the hint blocklist / weight or the intent fill flushes the cache and flags a warm-up.
        $settingsOps = new AdminSettings(
            $config,
            $layers['file'],
            $audit,
            $ip,
            null,
            new AdminOps($config, $pdo, $audit, $ip)
        );
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'settings_restore') {
            $settingsPost = ['tab' => 'history', 'result' => $settingsOps->restore(
                (string) ($_POST['backup'] ?? ''),
                (string) ($_POST['version'] ?? '')
            )];
        } elseif ($action === 'settings_apply_one') {
            $reply = $settingsOps->applyOne($_POST);
            http_response_code($reply['http']);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($reply['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return;
        } elseif ($action === 'settings_check' || $action === 'settings_save') {
            $settingsPost = [
                'tab' => 'settings', 'result' => $settingsOps->submit($_POST, $action === 'settings_save'),
            ];
        } else {
            $refuse(400, $fa['errors']['method']);
            return;
        }
        $outcome = $settingsPost['result'];
        if ($outcome['status'] === 'rejected') {
            $refuse(400, $fa['settings']['rejected']);
            return;
        }
        if (in_array($outcome['status'], ['saved', 'restored'], true)) {
            $redirect(http_build_query(array_filter([
                'p' => 'settings', 'tab' => $settingsPost['tab'] === 'history' ? 'history' : '',
                'saved' => $outcome['status'], 'flush' => !empty($outcome['flush']) ? '1' : '',
            ])));
            return;
        }
        // Not saved (a check, errors, warnings to confirm, a stale file): the page again, with what was typed.
    } elseif ($method === 'POST') {
        // The action runs to the end whatever the browser does, and must not hold the session lock meanwhile.
        session_write_close();
        $ops = new AdminOps($config, $pdo, $audit, $ip);
        $loadStaging = ($_POST['load_staging'] ?? '') === '1';
        $result = match ((string) ($_POST['action'] ?? '')) {
            'validate' => $ops->validate($loadStaging),
            'apply' => $ops->apply($loadStaging),
            'rollback' => $ops->rollback(),
            'flush_cache' => $ops->flushCache(),
            'warm_now' => $ops->warmNow(),
            'vps_reload' => $ops->vpsReload(),
            default => null,
        };
        if ($result === null) {
            $refuse(400, $fa['errors']['method']);
            return;
        }
        $redirect('p=ops&done=' . (int) $result['id']);
        return;
    }

    $tail = '';
    $css = '';
    switch ($page) {
        case 'status':
            $layers = Config::layers(Config::file());
            $status = new AdminStatus($config, $pdo, $audit, $layers['merged'], null, null, $layers['panel']);
            $body = AdminViews::status($status->collect());
            break;
        case 'ops':
            $layers = Config::layers(Config::file());
            $probe = new AdminStatus($config, $pdo, $audit, $layers['merged'], null, null, $layers['panel']);
            $body = AdminOpsViews::page([
                'reload' => (new Reload($pdo, $config))->describe(),
                'vps' => $probe->vps(),
                'redis' => $probe->redis(),
                'doctor' => ConfigDoctor::check($layers['merged'], null, $layers['panel']),
                'warm' => WarmQueue::fromConfig($config)->describe() + ['cron' => '* * * * * php ' . dirname(__DIR__)
                    . '/tools/warm-cache.php --if-pending --quiet >/dev/null 2>&1'],
                'recent' => $audit->latest(AdminOps::ACTIONS, 8),
                'done' => (int) ($_GET['done'] ?? 0),
                'csrf' => $csrf,
                'prefix' => (string) $config['redis']['prefix'],
            ]);
            break;
        case 'settings':
            $layers ??= Config::layers(Config::file());
            $settingsOps ??= new AdminSettings($config, $layers['file'], $audit, $ip);
            $settingsState = $settingsOps->state();
            $settingsTab = (string) ($settingsPost['tab'] ?? $_GET['tab'] ?? 'settings');
            $settingsData = [
                'tab' => $settingsTab, 'csrf' => $csrf, 'state' => $settingsState,
                'writable' => $settingsOps->store()->writable(),
                'result' => $settingsPost['result'] ?? null,
                'saved' => in_array($_GET['saved'] ?? '', ['saved', 'restored'], true) ? $_GET['saved'] : '',
                'flush' => ($_GET['flush'] ?? '') === '1', 'backups' => [], 'diff' => null,
            ];
            if ($settingsTab === 'history') {
                $settingsData['backups'] = $settingsOps->store()->backups();
                $name = (string) ($_GET['diff'] ?? '');
                $content = $name === '' ? null : $settingsOps->store()->backupContent($name);
                if ($content !== null) {
                    $settingsData['diff'] = ['name' => $name, 'rows' => AdminSettingsViews::diffRows(
                        Config::parsePanel($content)['values'],
                        $settingsState['stored']['values']
                    )];
                }
            }
            $body = AdminSettingsViews::page($settingsData);
            break;
        case 'aliases':
            $aliasOps ??= new AdminAliases($config, $pdo, $audit, $ip);
            $state = $aliasOps->state();
            if (($_GET['download'] ?? '') === '1') {
                header('Content-Type: application/json; charset=utf-8');
                header('Content-Disposition: attachment; filename="aliases.json"');
                echo $state['raw'] !== '' ? $state['raw'] : App\AliasStore::encode($state['groups']);
                return;
            }
            $tab = (string) ($aliasPost['tab'] ?? $_GET['tab'] ?? 'groups');
            $edit = $_GET['edit'] ?? null;
            $data = [
                'tab' => $tab, 'csrf' => $csrf, 'state' => $state,
                'list' => $aliasPost['list'] ?? [
                    'q' => (string) ($_GET['q'] ?? ''), 'per' => $_GET['per'] ?? null,
                    'page' => (int) ($_GET['page'] ?? 1),
                ],
                'edit' => $edit === null ? null : (string) $edit, 'prefill' => (string) ($_GET['prefill'] ?? ''),
                'result' => $aliasPost['result'] ?? null, 'form' => $aliasPost['form'] ?? null,
                'raw_text' => $aliasPost['raw_text'] ?? null,
                'saved' => in_array($_GET['saved'] ?? '', ['saved', 'restored'], true) ? $_GET['saved'] : '',
                'writable' => is_dir($aliasOps->store()->directory()) ? is_writable($aliasOps->store()->directory())
                    : is_writable(dirname($aliasOps->store()->directory())),
                'counts' => null, 'backups' => [], 'diff' => null,
            ];
            if (isset($_GET['count']) && isset($state['groups'][(int) $_GET['count']])) {
                $counter = $aliasOps->counts();
                $index = (int) $_GET['count'];
                $data['counts'] = ['index' => $index, 'cap' => $counter->cap(), 'rows' => array_map(
                    static fn (string $term): array => ['term' => $term, 'count' => $counter->count($term)],
                    $state['groups'][$index]
                )];
            }
            if ($tab === 'history') {
                $data['backups'] = $aliasOps->store()->backups();
                $name = (string) ($_GET['diff'] ?? '');
                $content = $name === '' ? null : $aliasOps->store()->backupContent($name);
                if ($content !== null) {
                    $data['diff'] = ['name' => $name] + AdminAliasViews::groupDiff(
                        Synonyms::parseGroups($content) ?? [],
                        $state['groups']
                    );
                }
            }
            $body = AdminAliasViews::aliases($data);
            break;
        case 'categories':
            $categoryOps ??= new AdminCategories($config, $audit, $ip);
            $body = AdminCategories::page([
                'csrf' => $csrf, 'enabled' => (bool) $config['search']['category_priority_enabled'],
                'writable' => $categoryOps->store()->writable(),
                'saved' => in_array($_GET['saved'] ?? '', ['saved', 'reset'], true) ? $_GET['saved'] : '',
                'refresh' => (isset($_GET['flushed']) ? ['cache_flushed' => $_GET['flushed'] === '1'] : [])
                    + ['warm_requested' => ($_GET['warm'] ?? '') === '1'],
                'result' => $categoriesPost, 'state' => $categoryOps->store()->read(),
                'categories' => $categoryOps->categories()->all(),
            ]);
            break;
        case 'intents':
            $intentOps ??= new AdminIntents($config, $pdo, $audit, $ip);
            $test = (string) ($_GET['test'] ?? '');
            $body = AdminIntentsViews::page([
                'csrf' => $csrf, 'writable' => $intentOps->store()->writable(),
                'saved' => in_array($_GET['saved'] ?? '', ['saved', 'deleted', 'imported'], true) ? $_GET['saved'] : '',
                'count' => (int) ($_GET['n'] ?? 0),
                'refresh' => (isset($_GET['flushed']) ? ['cache_flushed' => $_GET['flushed'] === '1'] : [])
                    + ['warm_requested' => ($_GET['warm'] ?? '') === '1'],
                'result' => $intentsPost, 'state' => $intentOps->store()->read(),
                'entries' => $intentOps->map()->entries(), 'categories' => $intentOps->categories()->all(),
                'edit' => App\IntentMap::key((string) ($_GET['edit'] ?? '')),
                'test' => $test === '' || $method !== 'GET' ? null : $intentOps->test($test),
            ]);
            break;
        case 'synonyms':
            $path = $config['paths']['data'] . '/' . Synonyms::SYNONYMS_FILE;
            $synonymGroups = is_file($path) ? Synonyms::parseGroups((string) file_get_contents($path)) : null;
            $body = AdminAliasViews::synonyms([
                'term' => (string) ($_GET['term'] ?? ''), 'filter' => (string) ($_GET['filter'] ?? ''),
                'groups' => (new AdminAliases($config, $pdo, $audit, $ip))->store()->read()['groups'],
                'synonyms' => $synonymGroups,
            ]);
            break;
        case 'tester':
            $q = trim((string) ($_GET['q'] ?? ''));
            // Ranked at the storefront depth, shown to the first N: a shallower request ranks differently.
            $show = (int) ($_GET['show'] ?? 0) === AdminAliasViews::TESTER_SHOW_MORE
                ? AdminAliasViews::TESTER_SHOW_MORE : AdminAliasViews::TESTER_SHOW;
            $view = ['q' => $q, 'asked' => isset($_GET['q']), 'show' => $show];
            if ($q !== '') {
                try {
                    $found = SearchController::fromConfig($pdo, $config, null, null, false)
                        ->search(['q' => $q, 'limit' => GoldenEval::STOREFRONT_DEPTH], true);
                    $found['product_ids'] = array_slice($found['product_ids'], 0, $show);
                    if (isset($found['debug']['results'])) {
                        $found['debug']['results'] = array_slice($found['debug']['results'], 0, $show);
                    }
                    $products = new ProductDetails($pdo, (string) $config['db']['products_table']);
                    $details = $products->fetch($found['product_ids']);
                    $view['result'] = $found;
                    $view['titles'] = array_column($details, 'title', 'id');
                } catch (Throwable $e) {
                    error_log('admin tester: ' . $e->getMessage());
                    $view['error'] = true;
                }
            }
            $body = AdminAliasViews::tester($view);
            break;
        case 'vps':
            $calls = new VpsCallReport($pdo);
            $filters = VpsCallReport::filters($_GET);
            $vpsView = ['available' => $calls->available(), 'csrf' => $csrf];
            if (($_GET['export'] ?? '') === 'csv' && $vpsView['available']) {
                header('Content-Type: text/csv; charset=utf-8');
                header('Content-Disposition: attachment; filename="vps-calls.csv"');
                $out = fopen('php://output', 'wb');
                fputcsv($out, $calls->columns(), ',', '"', '', "\n");
                foreach ($calls->export($filters) as $row) {
                    fputcsv($out, array_map([VpsCallReport::class, 'csvCell'], $row), ',', '"', '', "\n");
                }
                return;
            }
            if ($vpsView['available']) {
                $per = Paging::size($_GET['per'] ?? null, 50);
                $probed = (string) ($_GET['probed'] ?? '');
                $vpsView += [
                    'probed' => in_array($probed, App\VpsCallLog::OUTCOMES, true) ? $probed : '',
                    'probed_ms' => ctype_digit((string) ($_GET['ms'] ?? '')) ? (int) $_GET['ms'] : null,
                    'summary' => [], 'hourly' => [], 'filters' => $filters, 'default_per' => 50,
                    'sizes' => Paging::sizes(50),
                    'incidents' => $calls->incidents(7),
                    'list' => $calls->rows($filters, (int) ($_GET['page'] ?? 1), $per),
                ];
                foreach ([24, 168] as $hours) {
                    $vpsView['embedding'][$hours] = $calls->embedding($hours);
                }
                foreach (['search', 'probe'] as $kind) {
                    $vpsView['hourly'][$kind] = $calls->hourly(7, $kind);
                    foreach ([24, 168] as $hours) {
                        $vpsView['summary'][$hours][$kind] = $calls->summary($hours, $kind);
                    }
                }
            }
            $body = AdminVpsViews::page($vpsView);
            $css = AdminVpsViews::css();
            break;
        case 'audit':
            $body = AdminViews::audit($audit->recent((int) ($_GET['page'] ?? 1)));
            break;
        case 'logs':
            $logs = new LogsPage(
                $pdo,
                (string) $config['db']['search_logs_table'],
                (int) $config['logs']['page_size'],
                (int) $config['logs']['scan_limit']
            );
            $found = $logs->fetch(
                (string) ($_GET['view'] ?? 'recent'),
                (int) ($_GET['page'] ?? 1),
                (string) ($_GET['sort'] ?? ''),
                (string) ($_GET['dir'] ?? ''),
                (string) ($_GET['q'] ?? ''),
                isset($_GET['per']) ? (int) $_GET['per'] : null
            );
            $body = AdminViews::logs($found + [
                'default_per' => $logs->pageSize(), 'sizes' => Paging::sizes($logs->pageSize()),
            ]);
            break;
        case 'help':
            $body = AdminViews::help();
            break;
        default: // analytics
            $report = (new Analytics(
                $pdo,
                (string) $config['db']['search_logs_table'],
                (string) $config['db']['products_table'],
                (string) $config['db']['search_events_table']
            ))->report((string) ($_GET['window'] ?? ''), 20, in_array($_GET['compare'] ?? '', ['1', 'true'], true));
            $report['refresh_seconds'] = max(0, (int) $config['logs']['refresh_seconds']);
            if ($json) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
                return;
            }
            // search_logs.ts is written by the database in its own session zone, which nothing in the
            // app sets; show that zone's current offset beside the dates and shift nothing.
            $dbClock = ['zone' => '', 'offset_minutes' => null];
            try {
                $row = $pdo->query(
                    'SELECT @@session.time_zone AS zone,'
                    . ' TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), NOW()) AS offset_minutes'
                )->fetch(PDO::FETCH_ASSOC);
                $dbClock = ['zone' => (string) $row['zone'], 'offset_minutes' => (int) $row['offset_minutes']];
            } catch (Throwable) {
                // the dates are then labelled as "database clock, zone unknown"
            }
            $body = AdminViews::helpBox($fa['analytics']['help']);
            $tail = '<div class="content">' . AnalyticsPage::body($report, $nonce, ['db_clock' => $dbClock]) . '</div>';
            $css = AnalyticsPage::css();
    }
    $respond(200, AdminPage::shell($page, $body, $ctx + ['tail' => $tail, 'css' => $css]));
} catch (Throwable $e) {
    error_log('admin: ' . $e->getMessage());
    $missingAudit = $e instanceof PDOException && $e->getCode() === '42S02'
        && str_contains($e->getMessage(), (string) $config['db']['admin_audit_table']);
    $refuse(
        $missingAudit ? 503 : 500,
        $fa['errors'][$missingAudit ? 'audit_missing' : 'internal']
    );
}
