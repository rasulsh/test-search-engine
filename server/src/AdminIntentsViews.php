<?php

declare(strict_types=1);

namespace App;

/**
 * The intent map page (M51, `?p=intents`): the live entries (bundle and panel), the add / edit form with the
 * bundle's categories as a filterable checkbox table, the per-key test, and the candidate import box with its
 * preview. Every string comes from AdminStrings::fa()['intents'].
 */
final class AdminIntentsViews
{
    private static function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @param array<string, mixed> $d csrf, writable, saved (status of the redirect), count, refresh, result (a
     *        handle() answer shown again), state (IntentStore::read()), entries (IntentMap::entries()),
     *        categories (Categories::all()), edit (a key to edit, '' for a new entry), test (AdminIntents::test())
     */
    public static function page(array $d): string
    {
        $t = AdminStrings::fa()['intents'];
        $result = $d['result'] ?? null;
        $html = AdminViews::helpBox($t['help']) . '<p class="note">' . self::e($t['intro']) . '</p>';

        $messages = [];
        if (($d['saved'] ?? '') !== '') {
            $done = $t['done'][$d['saved']] ?? $t['done']['saved'];
            $messages[] = ['ok', AdminStrings::fill($done, AdminViews::num((int) ($d['count'] ?? 0)))
                . AdminIntents::refreshText($d['refresh'] ?? [])];
        }
        if ($result !== null && !in_array($result['status'], ['preview'], true)) {
            $messages[] = ['bad', $t['status'][$result['status']] ?? $t['status']['io']];
        }
        if (($d['state']['problem'] ?? null) !== null) {
            $messages[] = ['bad', $t['file_problem']];
        }
        if (empty($d['writable'])) {
            $messages[] = ['warn', $t['not_writable']];
        }
        if ($d['categories'] === []) {
            $messages[] = ['warn', $t['no_categories']];
        }
        foreach ($messages as [$kind, $text]) {
            $html .= '<p class="msg ' . $kind . '" role="status">' . self::e($text) . '</p>';
        }

        if (($d['test'] ?? null) !== null) {
            $html .= self::test($d['test'], $d['categories'], $t);
        }
        $html .= self::form($d, $t) . self::entries($d, $t) . self::import($d, $t);

        return $html;
    }

    /** @param array<string, mixed> $d */
    private static function hidden(array $d, string $version = ''): string
    {
        return '<input type="hidden" name="csrf" value="' . self::e($d['csrf']) . '"><input type="hidden"'
            . ' name="version" value="' . self::e($version !== '' ? $version : ($d['state']['version'] ?? '')) . '">';
    }

    /**
     * @param array<string, list<array{0: string, 1: list<string>}>> $errors
     * @param array<string, mixed> $t
     */
    private static function errors(array $errors, string $field, array $t): string
    {
        $html = '';
        foreach ($errors[$field] ?? [] as [$code, $args]) {
            $html .= '<div class="msg bad" role="alert">' . self::problem($code, $args, $t) . '</div>';
        }

        return $html;
    }

    /**
     * @param list<string> $args
     * @param array<string, mixed> $t
     */
    private static function problem(string $code, array $args, array $t): string
    {
        return self::e(AdminStrings::fill($t['errors'][$code] ?? $code, ...$args));
    }

    /**
     * @param list<array{id: int, name: string, products: int}> $categories
     * @param list<int> $ids
     * @return string names (or "#id" for an id the bundle does not list), separated
     */
    private static function categoryNames(array $categories, array $ids): string
    {
        $names = Categories::labels($categories);
        $sep = AdminStrings::fa()['ui']['list_sep'];

        return implode($sep, array_map(
            static fn (int $id): string => isset($names[$id]) && $names[$id] !== '' ? $names[$id] . ' (' . $id . ')'
                : '#' . $id,
            $ids
        ));
    }

    /** @param array<string, mixed> $t */
    private static function form(array $d, array $t): string
    {
        $result = $d['result'] ?? null;
        $failedSave = $result !== null && ($result['action'] ?? '') === AdminIntents::SAVE;
        $entries = $d['entries'];
        $edit = (string) ($d['edit'] ?? '');
        $form = ['key' => '', 'original' => '', 'cat' => [], 'tags' => ''];
        if ($failedSave) {
            $form = $result['form'] + $form;
        } elseif ($edit !== '' && isset($entries[$edit])) {
            $entry = $entries[$edit];
            $form = ['key' => $edit, 'original' => $edit, 'cat' => array_map('strval', $entry['ids']),
                'tags' => implode("\n", $entry['tags'])];
        }
        $errors = $failedSave ? $result['errors'] : [];
        $selected = array_flip($form['cat']);
        $rows = '';
        $labels = Categories::labels($d['categories']);
        foreach ($d['categories'] as $category) {
            $on = isset($selected[(string) $category['id']]);
            $label = $labels[$category['id']];
            $rows .= '<tr data-changed="' . ($on ? '1' : '0') . '"><td class="c"><input type="checkbox" name="cat[]"'
                . ' value="' . $category['id'] . '"' . ($on ? ' checked' : '') . ' aria-label="'
                . self::e($label) . '"></td><td class="c">' . AdminViews::num($category['id']) . '</td>'
                . '<td dir="auto">' . self::e($label !== '' ? $label : $t['unnamed']) . '</td>'
                . '<td class="c">' . AdminViews::num($category['products']) . '</td></tr>';
        }
        $catTable = $rows === '' ? '' : '<div class="controls"><input type="search" data-filter="intent-cats"'
            . ' placeholder="' . self::e($t['cat_filter']) . '" aria-label="' . self::e($t['cat_filter']) . '"> <label>'
            . '<input type="checkbox" data-changed-only="intent-cats"> ' . self::e($t['only_selected'])
            . '</label></div>'
            . '<div class="scroll card" style="max-height:18rem"><table id="intent-cats"><thead><tr><th class="c">'
            . self::e($t['pick']) . '</th><th class="c">' . self::e($t['id']) . '</th><th>' . self::e($t['category'])
            . '</th><th class="c">' . self::e($t['products']) . '</th></tr></thead><tbody>' . $rows
            . '</tbody></table></div>';
        $disabled = empty($d['writable']) ? ' disabled' : '';
        $title = $form['original'] !== '' ? AdminStrings::fill($t['edit_title'], $form['original']) : $t['add_title'];

        return '<section class="card"><h2>' . self::e($title) . '</h2><form method="post" action="?p=intents">'
            . self::hidden($d, $failedSave ? (string) $result['version'] : '')
            . '<input type="hidden" name="original" value="' . self::e($form['original']) . '">'
            . '<p><label>' . self::e($t['key']) . '<br><input type="text" name="key" dir="auto" maxlength="120"'
            . ' value="' . self::e($form['key']) . '" required></label></p>' . self::errors($errors, 'key', $t)
            . '<p class="note">' . self::e($t['key_note']) . '</p>'
            . '<h3>' . self::e($t['categories']) . '</h3>' . $catTable . self::errors($errors, 'cat', $t)
            . '<p><label>' . self::e($t['tags']) . '<br><textarea name="tags" rows="3" dir="auto">'
            . self::e($form['tags']) . '</textarea></label></p><p class="note">' . self::e($t['tags_note']) . '</p>'
            . self::errors($errors, 'tags', $t)
            . '<div class="actions"><button class="btn primary" name="action" value="' . AdminIntents::SAVE . '"'
            . $disabled . '>' . self::e($t['save']) . '</button>'
            . ($form['original'] !== '' ? ' <a class="btn" href="?p=intents">' . self::e($t['cancel']) . '</a>' : '')
            . '</div></form></section><br>';
    }

    /** @param array<string, mixed> $t */
    private static function entries(array $d, array $t): string
    {
        $entries = $d['entries'];
        if ($entries === []) {
            return '<section class="card"><h2>' . self::e($t['list_title']) . '</h2><p>' . self::e($t['empty'])
                . '</p></section><br>';
        }
        ksort($entries, SORT_STRING);
        $stored = [];
        foreach (array_keys($d['state']['entries'] ?? []) as $key) {
            $stored[IntentMap::key((string) $key)] = true;
        }
        $disabled = empty($d['writable']) ? ' disabled' : '';
        $rows = '';
        foreach ($entries as $key => $entry) {
            $key = (string) $key;
            $categories = self::categoryNames($d['categories'], $entry['ids']);
            $names = implode(AdminStrings::fa()['ui']['list_sep'], $entry['categories']);
            $cats = trim($categories . ($categories !== '' && $names !== '' ? AdminStrings::fa()['ui']['list_sep'] : '')
                . $names);
            $panel = $entry['source'] === 'panel';
            $actions = '<a href="?p=intents&amp;test=' . rawurlencode($key) . '">' . self::e($t['test']) . '</a> · '
                . '<a href="?p=intents&amp;edit=' . rawurlencode($key) . '">'
                . self::e($panel ? $t['edit'] : $t['override']) . '</a>';
            if ($panel && isset($stored[$key])) {
                $actions .= ' · <form method="post" action="?p=intents" class="inline" data-confirm="'
                    . self::e(AdminStrings::fill($t['delete_confirm'], $key)) . '">' . self::hidden($d)
                    . '<input type="hidden" name="key" value="' . self::e($key) . '"><button class="btn danger"'
                    . ' name="action" value="' . AdminIntents::DELETE . '"' . $disabled . '>' . self::e($t['delete'])
                    . '</button></form>';
            }
            $rows .= '<tr><td dir="auto"><bdi>' . self::e($key) . '</bdi></td><td class="c">'
                . self::e($t['sources'][$entry['source']]) . '</td><td dir="auto">'
                . self::e($cats === '' ? '—' : $cats) . '</td><td dir="auto">' . self::e($entry['tags'] === [] ? '—'
                    : implode(AdminStrings::fa()['ui']['list_sep'], $entry['tags'])) . '</td><td class="c">' . $actions
                . '</td></tr>';
        }

        $title = AdminStrings::fill($t['list_title_n'], AdminViews::num(count($entries)));

        return '<section class="card"><h2>' . self::e($title) . '</h2><div class="controls"><input type="search"'
            . ' data-filter="intent-list" placeholder="' . self::e($t['filter']) . '" aria-label="'
            . self::e($t['filter']) . '"></div><div class="scroll"><table'
            . ' id="intent-list"><thead><tr><th>' . self::e($t['key']) . '</th><th class="c">' . self::e($t['source'])
            . '</th><th>' . self::e($t['categories']) . '</th><th>' . self::e($t['tags']) . '</th><th class="c">'
            . self::e($t['actions']) . '</th></tr></thead><tbody>' . $rows . '</tbody></table></div></section><br>';
    }

    /**
     * @param array<string, mixed> $test AdminIntents::test()
     * @param list<array{id: int, name: string, products: int}> $categories
     * @param array<string, mixed> $t
     */
    private static function test(array $test, array $categories, array $t): string
    {
        $r = $test['resolved'];
        $sep = AdminStrings::fa()['ui']['list_sep'];
        $none = AdminStrings::fa()['ui']['none'];
        $cats = implode($sep, array_filter(
            [self::categoryNames($categories, $r['category_ids']), implode($sep, $r['categories'])],
            static fn (string $part): bool => $part !== ''
        ));
        $html = '<section class="card"><h2>' . self::e(AdminStrings::fill($t['test_title'], $test['key'])) . '</h2>'
            . '<dl class="kv"><dt>' . self::e($t['test_keys']) . '</dt><dd>'
            . self::e($r['keys'] === [] ? $none : implode($sep, $r['keys'])) . '</dd><dt>' . self::e($t['categories'])
            . '</dt><dd>' . self::e($cats === '' ? $none : $cats) . '</dd><dt>' . self::e($t['tags']) . '</dt><dd>'
            . self::e($r['tags'] === [] ? $none : implode($sep, $r['tags'])) . '</dd></dl>';
        if ($test['error']) {
            return $html . '<p class="msg bad">' . self::e($t['test_failed']) . '</p></section><br>';
        }
        $tester = AdminStrings::fa()['tester'];
        $rows = '';
        foreach ($test['rows'] as $row) {
            $type = $row['keyword_hit'] === null ? 'semantic' : (string) $row['keyword_hit']['match_type'];
            $rows .= '<tr><td class="c">' . AdminViews::num($row['rank']) . '</td><td class="c">'
                . AdminViews::num($row['product_id']) . '</td><td dir="auto">'
                . self::e($test['titles'][$row['product_id']] ?? '') . '</td><td class="c">'
                . self::e(($row['tier'] ?? '') === 'intent'
                    ? $tester['intent_fill'] : ($tester['match_types'][$type] ?? $type)) . '</td></tr>';
        }

        return $html . '<h3>' . self::e($t['test_results']) . '</h3><div class="scroll"><table><thead><tr>'
            . '<th class="c">' . self::e($tester['rank']) . '</th><th class="c">' . self::e($tester['id']) . '</th><th>'
            . self::e($tester['product']) . '</th><th class="c">' . self::e($tester['match'])
            . '</th></tr></thead><tbody>'
            . ($rows === '' ? '<tr><td colspan="4">' . self::e($tester['no_results']) . '</td></tr>' : $rows)
            . '</tbody></table></div><p class="note"><a href="?p=tester&amp;q=' . rawurlencode($test['key']) . '">'
            . self::e($t['open_tester']) . '</a></p></section><br>';
    }

    /** @param array<string, mixed> $t */
    private static function import(array $d, array $t): string
    {
        $result = $d['result'] ?? null;
        $mine = $result !== null
            && in_array($result['action'] ?? '', [AdminIntents::PREVIEW, AdminIntents::IMPORT], true);
        $json = $mine ? (string) ($result['form']['json'] ?? '') : '';
        $disabled = empty($d['writable']) ? ' disabled' : '';
        $html = '<section class="card"><h2>' . self::e($t['import_title']) . '</h2><p class="note">'
            . self::e($t['import_note']) . '</p><form method="post" action="?p=intents">' . self::hidden($d)
            . '<textarea name="json" rows="6" dir="ltr" aria-label="' . self::e($t['import_title']) . '">'
            . self::e($json) . '</textarea>' . ($mine ? self::errors($result['errors'], 'json', $t) : '')
            . '<div class="actions"><button class="btn" name="action" value="' . AdminIntents::PREVIEW . '">'
            . self::e($t['preview']) . '</button></div>';
        $preview = $mine ? $result['preview'] : null;
        if ($preview === null) {
            return $html . '</form></section>';
        }
        $rows = '';
        $sep = AdminStrings::fa()['ui']['list_sep'];
        foreach ($preview as $row) {
            $ok = $row['errors'] === [];
            $problems = '';
            foreach ($row['errors'] as $list) {
                foreach ($list as [$code, $args]) {
                    $problems .= '<div class="msg bad">' . self::problem($code, $args, $t) . '</div>';
                }
            }
            $rows .= '<tr data-changed="' . ($ok ? '1' : '0') . '"><td class="c"><input type="checkbox" name="accept[]"'
                . ' value="' . self::e($row['key']) . '"' . ($ok ? ' checked' : ' disabled') . ' aria-label="'
                . self::e($row['key']) . '"></td><td dir="auto"><bdi>' . self::e($row['key'] === '' ? '—' : $row['key'])
                . '</bdi>' . ($row['replaces'] ? '<div class="note">' . self::e($t['replaces']) . '</div>' : '')
                . '</td><td dir="auto">'
                . self::e(self::categoryNames($d['categories'], $row['entry']['category_ids'] ?? []) ?: '—')
                . '</td><td dir="auto">' . self::e(implode($sep, $row['entry']['tags'] ?? []) ?: '—') . '</td><td>'
                . ($ok ? self::e($t['valid']) : $problems) . '</td></tr>';
        }

        return $html . '<div class="scroll"><table><thead><tr><th class="c">' . self::e($t['accept']) . '</th><th>'
            . self::e($t['key']) . '</th><th>' . self::e($t['categories']) . '</th><th>' . self::e($t['tags'])
            . '</th><th>' . self::e($t['check']) . '</th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
            . '<div class="actions"><button class="btn primary" name="action" value="' . AdminIntents::IMPORT . '"'
            . ' data-confirm="' . self::e($t['import_confirm']) . '"' . $disabled . '>' . self::e($t['import'])
            . '</button></div></form></section>';
    }
}
