<?php

declare(strict_types=1);

namespace App;

/**
 * The category priority page (M50, `?p=categories`): the bundle's categories.json as a table with one factor
 * per category, saved to storage/category_priority.json through {@see CategoryPriority} (lock, stale check,
 * backup, atomic write) with one audit row per save. A save that changes a factor then flushes the result
 * cache and asks the cron job for a warm-up ({@see AdminOps::refreshResults()}, reason `category_priority`);
 * the result-cache key also carries the file's version, so an entry written before the save is never served
 * even when the flush fails.
 */
final class AdminCategories
{
    public const SAVE = 'categories_save';
    public const RESET = 'categories_reset';
    /** The reason the warm-up flag records after a save (WarmQueue). */
    public const WARM_REASON = 'category_priority';
    /** admin_audit.detail holds 512 characters: list at most this many changed ids. */
    private const AUDIT_IDS = 30;

    private CategoryPriority $store;
    private Categories $categories;

    /** @param array<string, mixed> $config the loaded server config */
    public function __construct(
        array $config,
        private readonly Audit $audit,
        private readonly string $ip,
        ?CategoryPriority $store = null,
        ?Categories $categories = null,
        private readonly ?AdminOps $ops = null
    ) {
        $this->store = $store ?? CategoryPriority::fromConfig($config);
        $this->categories = $categories ?? Categories::fromDirectory((string) $config['paths']['data']);
    }

    public function store(): CategoryPriority
    {
        return $this->store;
    }

    public function categories(): Categories
    {
        return $this->categories;
    }

    /**
     * Saves the posted factors (action categories_save) or clears every factor (categories_reset).
     * Factors are posted as f[<category id>]; an empty field is 1.0. A stored factor of a category the
     * current bundle does not list is kept by a save (the category may come back) and cleared by a reset.
     *
     * @param array<string, mixed> $post
     * @return array{status: string, errors: array<int, string>, form: array<int, string>, version: string,
     *     cache_flushed?: bool, warm_requested?: bool}
     *         status: saved | reset | invalid | rejected | stale | busy | io; the two flags after a save that
     *         changed a factor (a save that changed nothing leaves the cache alone)
     */
    public function save(array $post): array
    {
        $version = (string) ($post['version'] ?? '');
        $action = (string) ($post['action'] ?? '');
        $posted = $post['f'] ?? [];
        $result = ['status' => 'rejected', 'errors' => [], 'form' => [], 'version' => $version];
        if (!in_array($action, [self::SAVE, self::RESET], true) || !is_array($posted)) {
            return $result;
        }
        $current = $this->store->read()['factors'];
        $next = [];
        if ($action === self::SAVE) {
            foreach ($posted as $id => $text) {
                $id = (string) $id;
                if (!ctype_digit($id) || !$this->categories->has((int) $id) || !is_string($text)) {
                    return $result;
                }
                $text = trim(strtr($text, ['٫' => '.', '/' => '.', '،' => '.']));
                $text = strtr($text, array_combine(
                    ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'],
                    ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9']
                ));
                $result['form'][(int) $id] = $text;
                $factor = $text === '' ? 1.0 : (is_numeric($text) ? (float) $text : null);
                if ($factor === null || !CategoryPriority::validFactor($factor)) {
                    $result['errors'][(int) $id] = $text;
                    continue;
                }
                $next[(int) $id] = round($factor, 2);
            }
            if ($result['errors'] !== []) {
                return ['status' => 'invalid'] + $result;
            }
            // Categories the form did not carry (another bundle's ids, a row the form lacked) keep their factor.
            $next += $current;
        }
        try {
            $new = $this->store->save($next, $version);
        } catch (SettingsStoreException $e) {
            return ['status' => in_array($e->reason(), ['stale', 'busy'], true) ? $e->reason() : 'io'] + $result;
        }
        $changed = [];
        foreach ($current + $next as $id => $unused) {
            if (abs(($current[$id] ?? 1.0) - ($next[$id] ?? 1.0)) > 1e-9) {
                $changed[] = $id;
            }
        }
        sort($changed);
        $refresh = $changed !== [] && $this->ops !== null ? $this->ops->refreshResults(self::WARM_REASON) : [];
        $this->audit->write($this->ip, Audit::CATEGORY_PRIORITY_SAVE, (string) json_encode([
            'reset' => $action === self::RESET,
            'total' => count($changed),
            'ids' => array_slice($changed, 0, self::AUDIT_IDS),
            'listed' => count(array_filter($next, static fn (float $f): bool => abs($f - 1.0) > 1e-9)),
        ] + $refresh));

        return ['status' => $action === self::RESET ? 'reset' : 'saved', 'version' => $new] + $refresh + $result;
    }

    /**
     * The flush / warm-up outcome of a save as text (the operations page's wording), '' when there was none.
     *
     * @param array<string, mixed> $refresh `cache_flushed` and `warm_requested`, as save() returns them
     */
    public static function refreshText(array $refresh): string
    {
        $t = AdminStrings::fa()['ops']['results'];
        $text = '';
        if (array_key_exists('cache_flushed', $refresh)) {
            $text .= $refresh['cache_flushed'] ? $t['cache_also'] : $t['cache_not'];
        }
        if (($refresh['warm_requested'] ?? false) === true) {
            $text .= $t['warm_scheduled'];
        }

        return $text;
    }

    /**
     * The query string the page redirects to after a save (`saved`, and the flush / warm-up outcome).
     *
     * @param array<string, mixed> $result save()'s answer with status saved or reset
     */
    public static function redirectQuery(array $result): string
    {
        $query = 'p=categories&saved=' . $result['status'];
        if (array_key_exists('cache_flushed', $result)) {
            $query .= '&flushed=' . ($result['cache_flushed'] ? '1' : '0');
        }

        return $query . (($result['warm_requested'] ?? false) === true ? '&warm=1' : '');
    }

    /**
     * @param array<string, mixed> $d csrf, enabled (search.category_priority_enabled), writable, saved
     *        ('saved' | 'reset' | ''), refresh (cache_flushed / warm_requested of the save, from the redirect),
     *        result (a failed save()), state (CategoryPriority::read()),
     *        categories (Categories::all())
     */
    public static function page(array $d): string
    {
        $t = AdminStrings::fa()['categories'];
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $state = $d['state'];
        $result = $d['result'] ?? null;
        $html = AdminViews::helpBox($t['help']) . '<p class="note">' . $e($t['intro']) . '</p>';

        $messages = [];
        if (($d['saved'] ?? '') !== '') {
            $messages[] = ['ok', $t[$d['saved'] === 'reset' ? 'reset_done' : 'saved']
                . self::refreshText($d['refresh'] ?? [])];
        }
        if ($result !== null) {
            $messages[] = ['bad', $t['status'][$result['status']] ?? $t['status']['io']];
        }
        if (empty($d['enabled'])) {
            $messages[] = ['warn', $t['disabled']];
        }
        if (($state['problem'] ?? null) !== null) {
            $messages[] = ['bad', $t['file_problem']];
        }
        if (empty($d['writable'])) {
            $messages[] = ['warn', $t['not_writable']];
        }
        foreach ($messages as [$kind, $text]) {
            $html .= '<p class="msg ' . $kind . '" role="status">' . $e($text) . '</p>';
        }
        if ($d['categories'] === []) {
            return $html . '<p class="msg warn">' . $e($t['no_categories']) . '</p>';
        }

        $factors = $state['factors'];
        $form = $result['form'] ?? [];
        $errors = $result['errors'] ?? [];
        $rows = '';
        $labels = Categories::labels($d['categories']);
        foreach ($d['categories'] as $category) {
            $id = $category['id'];
            $stored = $factors[$id] ?? 1.0;
            $value = $form[$id] ?? number_format($stored, 2, '.', '');
            $bad = isset($errors[$id]);
            $rows .= '<tr data-changed="' . (abs($stored - 1.0) > 1e-9 ? '1' : '0') . '"><td class="c">'
                . AdminViews::num($id) . '</td><td dir="auto">'
                . $e($labels[$id] !== '' ? $labels[$id] : $t['unnamed']) . '</td><td class="c">'
                . AdminViews::num($category['products']) . '</td><td class="c"><input type="number" dir="ltr"'
                . ' name="f[' . $id . ']" value="' . $e($value) . '" min="' . CategoryPriority::MIN . '" max="'
                . CategoryPriority::MAX . '" step="' . CategoryPriority::STEP . '" aria-label="' . $e($t['factor'])
                . '"' . ($bad ? ' aria-invalid="true" class="bad"' : '') . '>'
                . ($bad ? '<div class="note">' . $e($t['bad_factor']) . '</div>' : '') . '</td></tr>';
        }
        $disabled = empty($d['writable']) ? ' disabled' : '';
        $hidden = '<input type="hidden" name="csrf" value="' . $e((string) $d['csrf']) . '">'
            . '<input type="hidden" name="version" value="' . $e((string) ($result['version'] ?? $state['version']))
            . '">';

        return $html . '<form method="post" action="?p=categories">' . $hidden
            . '<div class="controls"><input type="search" data-filter="cat-table" placeholder="' . $e($t['filter'])
            . '" aria-label="' . $e($t['filter']) . '"> <label><input type="checkbox" data-changed-only="cat-table"> '
            . $e($t['only_changed']) . '</label></div>'
            . '<div class="scroll tall card"><table id="cat-table"><thead><tr><th class="c">' . $e($t['id'])
            . '</th><th>' . $e($t['name']) . '</th><th class="c">' . $e($t['products']) . '</th><th class="c">'
            . $e($t['factor']) . '</th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
            . '<div class="actions bar-sticky"><button class="btn primary" name="action" value="' . self::SAVE . '"'
            . $disabled . '>' . $e($t['save']) . '</button> <button class="btn" name="action" value="' . self::RESET
            . '" data-confirm="' . $e($t['reset_confirm']) . '"' . $disabled . '>' . $e($t['reset']) . '</button></div>'
            . '</form>';
    }
}
