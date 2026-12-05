<?php
/**
 * Тест: числа на главной пишутся по-русски — разряды через неразрывный
 * пробел («147 137»), а не через запятую («147,137»).
 *
 * Зачем: по-русски запятая — знак дроби, «4,693» читается как «четыре
 * целых». До 05.12.2026 сервер рисовал счётчики через number_format()
 * (запятая), а карточки после первого обновления переписывал JS через
 * toLocaleString('ru-RU') (пробел) — на одном экране стояли «147,137» в
 * колонке и «147 137» на карточке. Теперь сервер (format_count), список
 * статусов (formatCount), выбор статуса (countLabel) и колонка пишут
 * одинаково; JS-сторону стерегут status-filter.test.cjs,
 * status-picker.test.cjs и sidebar.test.cjs теми же числами.
 *
 * Запуск:  php tests/test_format_count.php
 * Код выхода: 0 — прошло, 1 — есть падения.
 */

set_error_handler(static function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

$ROOT = dirname(__DIR__);
require_once $ROOT . '/includes/Utils.php';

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

$nb = "\u{00A0}";

echo "── format_count()\n";
$cases = [
    [147137, "147{$nb}137"],
    [1234567, "1{$nb}234{$nb}567"],
    [14319, "14{$nb}319"],
    [1000, "1{$nb}000"],
    [999, '999'],
    [26, '26'],
    [0, '0'],
    ['7632', "7{$nb}632"],
    [null, '0'],
    ['мусор', '0'],
    [-5, '0'],
    [12.9, '12'],
];
foreach ($cases as $c) {
    $got = format_count($c[0]);
    check(var_export($c[0], true) . ' → «' . str_replace($nb, '␣', $c[1]) . '»', $got === $c[1],
        'получили «' . str_replace($nb, '␣', $got) . '»');
}
check('разделитель — неразрывный пробел, как toLocaleString(\'ru-RU\') в браузере',
    strpos(format_count(1000), "\xC2\xA0") !== false);

echo "── На главной счётчики идут через format_count, а не number_format\n";
foreach ([
    'templates/partials/dashboard/sidebar.php',
    'templates/partials/dashboard/filters.php',
    'templates/partials/dashboard/stats-cards.php',
] as $rel) {
    $src = (string)file_get_contents($ROOT . '/' . $rel);
    check("{$rel}: без number_format()", strpos($src, 'number_format(') === false);
    check("{$rel}: использует format_count()", strpos($src, 'format_count(') !== false);
}

echo "── «Найдено» под таблицей и «Показано … из N» над ней\n";
// До 05.12.2026 на одном экране стояло «Показано: 50 из 4198» (без
// разделителя) и «Найдено: 4,198» (запятая). Строк на странице не больше
// 200 (RequestHandler: 25/50/100/200), поэтому разделитель нужен только итогу.
foreach (['templates/partials/table/footer.php', 'templates/partials/table/toolbar.php'] as $rel) {
    $src = (string)file_get_contents($ROOT . '/' . $rel);
    check("{$rel}: итог через format_count()", preg_match('/id="(foundTotal|foundTotalTop)"><\?= format_count\(/', $src) === 1);
    check("{$rel}: без number_format()", strpos($src, 'number_format(') === false);
}
echo "── Избранное и корзина (с 05.12.2026) — так же, как главная\n";
// В корзине было три записи сразу: «Всего записей: 1,234» (запятая) и
// «удалит 1 234» (обычный пробел, который переносится посреди числа).
foreach (['templates/favorites.php', 'templates/trash.php'] as $rel) {
    $src = (string)file_get_contents($ROOT . '/' . $rel);
    check("{$rel}: без number_format()", strpos($src, 'number_format(') === false);
    check("{$rel}: использует format_count()", strpos($src, 'format_count(') !== false);
}
$trashJs = (string)file_get_contents($ROOT . '/assets/js/trash.js');
check('trash.js: числа в сообщениях — через formatCount (toLocaleString(\'ru-RU\'))',
    strpos($trashJs, "toLocaleString('ru-RU')") !== false
    && preg_match("/'(Восстановлено|Окончательно удалено) ' \+ (?!formatCount)/u", $trashJs) === 0);
check('trash.js: число для подтверждения вводом остаётся цифрами (иначе «4 198» не совпадёт с набранным)',
    preg_match('/openTypedConfirm\(\s*cfg\.filteredTotal,/', $trashJs) === 1);

$refresh = (string)file_get_contents($ROOT . '/assets/js/modules/dashboard-refresh.js');
check('после обновления таблицы итог пишется так же (toLocaleString(\'ru-RU\'), как карточки)',
    preg_match('/foundTotalTopEl\.textContent = [^;]*toLocaleString\(\'ru-RU\'\)/', $refresh) === 1
    && preg_match('/foundTotalEl\.textContent = [^;]*toLocaleString\(\'ru-RU\'\)/', $refresh) === 1);

echo "── Числа, которые пишет JS главной, — тоже по-русски\n";
// toLocaleString() без языка берёт язык БРАУЗЕРА: в Хроме на английском
// карточка «Всего» сразу после загрузки становилась «4,197» — сервер
// присылал «4 197», а initStatValues() переписывал его по-своему
// (увидено на снимке стенда в английском браузере 05.12.2026).
foreach (['assets/js/dashboard-init.js', 'assets/js/modules/dashboard-modals.js'] as $rel) {
    $src = (string)file_get_contents($ROOT . '/' . $rel);
    $bare = preg_match_all('/toLocaleString\(\s*\)/', $src);
    check("{$rel}: нет toLocaleString() без 'ru-RU'", $bare === 0, "найдено: {$bare}");
}

echo "\n";
if ($failures > 0) {
    echo "ПРОВАЛ: $failures (пройдено $passed)\n";
    exit(1);
}
echo "OK: $passed проверок\n";
exit(0);
