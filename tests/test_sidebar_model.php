<?php
/**
 * Тест: данные боковой колонки главной (includes/SidebarModel.php) — цвет
 * статуса, порядок строк, полоски величины, значок.
 *
 * Зачем:
 *   - цвет статуса должен быть постоянным и по смыслу: «invalid» — красный,
 *     хотя в нём есть «valid»; «Used_Chek_valid» — проверенный, а не серый
 *     «использованный»; «perechek_new» — перепроверка, а не синий «новый».
 *     Порядок слов в таблице соответствий — единственное, что это держит;
 *   - фиолетового и индиго нет нигде (решение владельца 05.12.2026), красный —
 *     только у «плохих» статусов;
 *   - зелёного и холодных (мятный, бирюзовый, голубой, синий) тоже нет:
 *     «зелёный сюда не вписывается» (владелец, 05.12.2026). Палитра тёплая,
 *     в тон обоям и графиту: хорошие (продан, кинг, валид) — графит, как
 *     главная кнопка;
 *   - пустой статус не должен стать строкой с пустым именем: у него своя
 *     строка «Без статуса»;
 *   - значок стоит на странице дважды — одинаковые id градиента у двух SVG
 *     в одном документе ломают заливку у второго.
 *
 * Запуск:  php tests/test_sidebar_model.php
 * Код выхода: 0 — прошло, 1 — есть падения.
 */

set_error_handler(static function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

require_once dirname(__DIR__) . '/includes/SidebarModel.php';

$failures = 0;
$passed   = 0;

function check(string $name, bool $ok, string $detail = ''): void {
    global $failures, $passed;
    if ($ok) {
        $passed++;
        echo "  ✓ $name\n";
    } else {
        $failures++;
        echo "  ✗ $name" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

echo "── Цвет по смыслу имени\n";
$expect = [
    'ban' => 'red', 'INVALID_EMAIL' => 'red', 'dead_acc' => 'red', 'disabled' => 'red',
    'Used_Chek_valid' => 'ink', 'valid' => 'ink',
    'invalid' => 'red',
    'trash_document_2' => 'gray', 'used' => 'gray', 'used_button_true_1' => 'gray',
    'sold' => 'ink', 'king_ready' => 'ink',
    'premium' => 'amber', 'checkpoint' => 'copper', 'trend_x' => 'copper', 'returned' => 'copper',
    'perechek_new' => 'sand', 'warmup_day1' => 'sand',
    'NEW_TAR' => 'rose', 'active' => 'rose',
    'farm_2' => 'umber', 'fp_2019' => 'umber',
    'reserve' => 'sand',
];
foreach ($expect as $status => $color) {
    $got = SidebarModel::colorFor($status);
    check("«{$status}» → {$color}", $got === $color, "получили {$got}");
}

echo "── Остальные — по имени, постоянно\n";
$palette = SidebarModel::HASH_PALETTE;
$names = ['bm_ready', 'archived', 'journal_a', 'yaroslav_rychnoy_farm_x', 'Тест', 'x', '1', 'ÄÖÜ'];
foreach ($names as $n) {
    $c1 = SidebarModel::colorFor($n);
    $c2 = SidebarModel::colorFor($n);
    if (in_array(strtolower($n), ['yaroslav_rychnoy_farm_x'], true)) {
        continue; // в нём есть «farm» — проверено выше
    }
    check("«{$n}» — один и тот же цвет при повторе", $c1 === $c2, "$c1 / $c2");
}
check('регистр не меняет цвет', SidebarModel::colorFor('Archived') === SidebarModel::colorFor('archived'));
check('в запасной палитре нет красного (он только для «плохих»)', !in_array('red', $palette, true));
$allColors = array_unique(array_merge($palette, array_map(function ($p) { return $p[1]; }, SidebarModel::KEYWORD_COLORS)));
check('в запасной палитре нет графита (он только для «хороших»)', !in_array('ink', $palette, true));
foreach (['purple', 'indigo', 'violet', 'green', 'mint', 'teal', 'cyan', 'blue'] as $banned) {
    check("нет цвета «{$banned}»", !in_array($banned, $allColors, true));
}
// Каждый цвет обязан существовать как токен --st-* в core-mac.css, иначе точка будет прозрачной
$css = (string)file_get_contents(dirname(__DIR__) . '/assets/css/core-mac.css');
foreach ($allColors as $c) {
    check("токен --st-{$c} объявлен в обеих темах", substr_count($css, "--st-{$c}:") === 2, (string)substr_count($css, "--st-{$c}:"));
}

echo "── Строки колонки\n";
$r = SidebarModel::statusRows(['sold' => 1585, 'active' => 101, '' => 7, 'Ban' => 0, 'archived' => 12, '1' => 3]);
$order = array_map(function ($row) { return $row['name']; }, $r['rows']);
check('пустой статус — не строка, а отдельное число', $r['empty'] === 7 && !in_array('', $order, true), json_encode($order));
check('порядок — по имени без учёта регистра (как в списке фильтра)', $order === ['1', 'active', 'archived', 'Ban', 'sold'], json_encode($order));
check('числовое имя статуса осталось строкой', $r['rows'][0]['name'] === '1');
$byName = [];
foreach ($r['rows'] as $row) { $byName[$row['name']] = $row; }
check('самый большой статус — полная полоска', $byName['sold']['share'] === 1.0, (string)$byName['sold']['share']);
check('маленький, но не ноль — полоска не меньше 0.02', $byName['1']['share'] === 0.02, (string)$byName['1']['share']);
check('ноль — пустая полоска', $byName['Ban']['share'] === 0.0, (string)$byName['Ban']['share']);
check('доля округлена до тысячных', $byName['active']['share'] === round(101 / 1585, 3), (string)$byName['active']['share']);
check('max — самый большой статус', $r['max'] === 1585);
$e = SidebarModel::statusRows([]);
check('пустая таблица — без строк и без деления на ноль', $e['rows'] === [] && $e['empty'] === 0 && $e['max'] === 0);
$only = SidebarModel::statusRows(['' => 5]);
check('только пустой статус', $only['rows'] === [] && $only['empty'] === 5);

echo "── Заголовок «где я» (те же случаи, что в sidebar.test.cjs)\n";
$viewCases = [
    [[], false, ['a' => 5, '' => 2], 7, 'Все аккаунты', 7],
    [['ban'], false, ['ban' => 122, 'sold' => 1585], 4198, 'ban', 122],
    [['ban', 'sold'], false, ['ban' => 122, 'sold' => 1585], 4198, 'ban, sold', 1707],
    [['a', 'b', 'c', 'd'], false, ['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4], 99, 'a, b и ещё 2', 10],
    [[], true, ['' => 7, 'ban' => 3], 10, 'Без статуса', 7],
    [['ban'], true, ['ban' => 3, '' => 7], 10, 'ban, Без статуса', 10],
    [['ban', 'ban'], false, ['ban' => 3], 10, 'ban', 3],
    [['нет_такого'], false, [], 10, 'нет_такого', 0],
    [['1'], false, [1 => 4], 10, '1', 4],
];
foreach ($viewCases as $c) {
    $got = SidebarModel::viewTitle($c[0], $c[1], $c[2], $c[3]);
    check('«' . $c[4] . '» — ' . $c[5], $got === ['title' => $c[4], 'count' => $c[5]], json_encode($got, JSON_UNESCAPED_UNICODE));
}
echo "── Папки: раскладка и заголовок (случаи общие с status-folders.test.cjs)\n";
$fx = json_decode((string)file_get_contents(__DIR__ . '/fixtures/status_folders_layout.json'), true);
check('файл общих случаев читается', is_array($fx) && isset($fx['layout'], $fx['title']));
$names = function (array $rows) {
    return array_map(function ($r) { return (string)$r['name']; }, $rows);
};
foreach ($fx['layout'] as $c) {
    $rows = [];
    foreach ($c['rows'] as $r) { $rows[] = ['name' => (string)$r[0], 'count' => (int)$r[1]]; }
    $got = SidebarModel::folderLayout($rows, $c['folders'], $c['open'], $c['small']);
    $plain = [
        'folders' => array_map(function ($f) use ($names) {
            return ['id' => $f['id'], 'name' => $f['name'], 'count' => $f['count'], 'rows' => $names($f['rows']), 'open' => $f['open']];
        }, $got['folders']),
        'loose' => $names($got['loose']),
        'small' => $got['small'] === null ? null
            : ['count' => $got['small']['count'], 'rows' => $names($got['small']['rows']), 'open' => $got['small']['open']],
    ];
    check('раскладка: ' . $c['name'], $plain === $c['want'], json_encode($plain, JSON_UNESCAPED_UNICODE));
}
foreach (isset($fx['looks']) ? $fx['looks'] : [] as $c) {
    $rows = [];
    foreach ($c['rows'] as $r) { $rows[] = ['name' => (string)$r[0], 'count' => (int)$r[1]]; }
    $got = SidebarModel::folderLayout($rows, $c['folders'], [], false);
    $plain = array_map(function ($f) {
        return ['id' => $f['id'], 'icon' => $f['icon'], 'color' => $f['color']];
    }, $got['folders']);
    check('оформление в раскладке: ' . $c['name'], $plain === $c['want'], json_encode($plain, JSON_UNESCAPED_UNICODE));
}
check('общие случаи оформления есть', !empty($fx['looks']));
$tg = $fx['title'];
foreach ($tg['cases'] as $c) {
    $got = SidebarModel::viewTitle($c[0], $c[1], $tg['byStatus'], $tg['total'], $tg['groups']);
    check('заголовок с папками: ' . json_encode($c[0], JSON_UNESCAPED_UNICODE) . ($c[1] ? ' + без статуса' : '') . ' → «' . $c[2] . '»',
        $got === ['title' => $c[2], 'count' => $c[3]], json_encode($got, JSON_UNESCAPED_UNICODE));
}
$lay = SidebarModel::folderLayout(
    [['name' => 'a', 'count' => 1], ['name' => 'b', 'count' => 2], ['name' => 'c', 'count' => 3]],
    [['id' => 'f', 'name' => 'F', 'statuses' => ['c', 'gone']]],
    [],
    true
);
check('группы для заголовка: папка — со всеми своими статусами, «Мелкие» — с теми, что внутри',
    SidebarModel::titleGroups($lay) === [['name' => 'F', 'statuses' => ['c', 'gone']], ['name' => 'Мелкие', 'statuses' => ['a', 'b']]],
    json_encode(SidebarModel::titleGroups($lay), JSON_UNESCAPED_UNICODE));
check('мусор вместо папок не роняет раскладку',
    SidebarModel::folderLayout([['name' => 'a', 'count' => 5]], ['x', ['name' => 'N'], ['id' => 'q', 'name' => 'Q', 'statuses' => 'a']], ['f'], true)['loose'][0]['name'] === 'a');

$nb = "\u{00A0}";
foreach ([[0, '0 аккаунтов'], [1, '1 аккаунт'], [2, '2 аккаунта'], [4, '4 аккаунта'], [5, '5 аккаунтов'],
          [11, '11 аккаунтов'], [14, '14 аккаунтов'], [21, '21 аккаунт'], [22, '22 аккаунта'], [111, '111 аккаунтов'],
          [1585, "1{$nb}585 аккаунтов"], [1001, "1{$nb}001 аккаунт"]] as $c) {
    $got = SidebarModel::countCaption($c[0]);
    check("подпись для {$c[0]}", $got === $c[1], $got);
}

echo "── Значок\n";
$a = SidebarModel::brandMarkSvg('sbLogo');
$b = SidebarModel::brandMarkSvg('hdLogo');
preg_match('/id="([^"]+)"/', $a, $ma);
preg_match('/id="([^"]+)"/', $b, $mb);
check('у двух значков разные id градиента', isset($ma[1], $mb[1]) && $ma[1] !== $mb[1]);
check('заливка ссылается на свой градиент', isset($ma[1]) && strpos($a, 'url(#' . $ma[1] . ')') !== false);
check('значок декоративный (aria-hidden)', strpos($a, 'aria-hidden="true"') !== false);
check('мусор в приставке не попадает в id', strpos(SidebarModel::brandMarkSvg('a"><x'), '"><x') === false);

echo "\n";
if ($failures > 0) {
    echo "ПРОВАЛ: $failures (пройдено $passed)\n";
    exit(1);
}
echo "OK: $passed проверок\n";
exit(0);
