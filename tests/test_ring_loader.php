<?php
/**
 * Кольцо загрузки главной (assets/css/ring-loader.css, с 06.12.2026).
 *
 * Стережёт:
 * - стили кольца в бандле core.css и раньше core-touch.css (размеры в
 *   core-mac.css запрещены, поэтому файл отдельный);
 * - все три места главной (вся страница, таблица, карточки) рисуют новое
 *   кольцо, а не старую серую дугу `.loader`;
 * - у кольца ровно четыре дуги — CSS красит их по :nth-child(1..4);
 * - плашка таблицы встаёт в середину видимой части таблицы (скрипт, а не
 *   sticky): на телефоне таблица выше экрана, и кольцо по центру таблицы
 *   оказывалось за краем (замер 390×844: 3 391px);
 * - вуаль таблицы в тёмной теме задана здесь: core-dark.css делал её почти
 *   непрозрачной (.78), и строки под загрузкой пропадали;
 * - запасная разметка в JS и окно массового переноса — тоже на кольце, а
 *   переносу экран загрузки отдаёт только фон, без «Открываем панель».
 *
 * Запуск: php tests/test_ring_loader.php (код выхода 0 = успех).
 */
error_reporting(E_ALL);
set_error_handler(function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

$root = dirname(__DIR__);
$fail = 0;
$total = 0;
function check($ok, $msg)
{
    global $fail, $total;
    $total++;
    if (!$ok) {
        $fail++;
        echo "FAIL: {$msg}\n";
    }
}
function src($root, $rel)
{
    $p = $root . '/' . $rel;
    return is_file($p) ? file_get_contents($p) : '';
}

// 1. Бандл: файл есть и стоит раньше core-touch.css
$css = src($root, 'assets/css/ring-loader.css');
check($css !== '', 'assets/css/ring-loader.css существует');
$bundles = src($root, 'includes/AssetBundles.php');
$pr = strpos($bundles, 'assets/css/ring-loader.css');
$pt = strpos($bundles, 'assets/css/core-touch.css');
check($pr !== false && $pt !== false && $pr < $pt, 'ring-loader.css в бандле core.css и раньше core-touch.css');

// 2. Четыре дуги в CSS и происхождение
for ($n = 1; $n <= 4; $n++) {
    check(strpos($css, ".ring-loader > i:nth-child({$n})") !== false, "в CSS есть дуга №{$n}");
}
check(strpos($css, 'Kokonut UI') !== false && strpos($css, 'MIT') !== false, 'в шапке CSS указан источник и лицензия');
$refresh = src($root, 'assets/js/modules/dashboard-refresh.js');
check((bool)preg_match('/placeLoadingCard\(overlay\);\s*overlay\.classList\.add\(\'show\'\)/', $refresh), 'плашка таблицы ставится в видимую часть перед показом');
check(!preg_match('/\.table-loading-card\s*\{[^}]*position:\s*sticky/s', $css), 'у плашки нет sticky (у карточки таблицы overflow: hidden — не работает)');
check((bool)preg_match('/\[data-bs-theme="dark"\] \.dashboard-table__loader\s*\{[^}]*background:/s', $css), 'вуаль таблицы в тёмной теме задана в ring-loader.css');
check(strpos($css, 'page-loader--backdrop') !== false, 'есть режим «только фон» для экрана загрузки');

// 3. Разметка: каждое кольцо — ровно четыре <i></i>
$places = array(
    'templates/dashboard.php' => 'ring-loader--lg',
    'templates/partials/table/table.php' => 'ring-loader--sm',
    'templates/partials/dashboard/stats-cards.php' => 'ring-loader',
    'assets/js/dashboard-init.js' => 'ring-loader--lg',
    'assets/js/modules/dashboard-modals.js' => 'ring-loader',
);
foreach ($places as $rel => $cls) {
    $s = src($root, $rel);
    check(strpos($s, $cls) !== false, "{$rel}: есть кольцо ({$cls})");
    if (preg_match_all('/<span class="ring-loader(?: ring-loader--[a-z]+)?"[^>]*>(.*?)<\/span>/s', $s, $m)) {
        foreach ($m[1] as $inner) {
            check(substr_count($inner, '<i></i>') === 4 && trim(str_replace('<i></i>', '', $inner)) === '', "{$rel}: в кольце ровно четыре дуги");
        }
    } else {
        check(false, "{$rel}: разметка кольца не найдена");
    }
}

// 4. Старой дуги на главной больше нет
foreach (array('templates/dashboard.php', 'templates/partials/table/table.php', 'templates/partials/dashboard/stats-cards.php') as $rel) {
    check(strpos(src($root, $rel), 'class="loader') === false, "{$rel}: старой дуги .loader нет");
}
$dash = src($root, 'templates/dashboard.php');
check((bool)preg_match('/id="pageLoader"[^>]*role="status"/', $dash), 'экран загрузки объявлен для экранных чтецов (role=status)');
check(strpos($dash, 'Открываем панель') !== false, 'на экране загрузки есть подпись');
$table = src($root, 'templates/partials/table/table.php');
check(strpos($table, 'table-loading-card') !== false && strpos($table, 'Загружаем данные') !== false, 'у таблицы плашка с подписью');

// 5. Перенос: экран загрузки — только фон; своё окно — на кольце
$modals = src($root, 'assets/js/modules/dashboard-modals.js');
check(strpos($modals, 'showPageLoader({ backdrop: true })') !== false, 'массовый перенос зовёт экран загрузки в режиме «только фон»');
check(strpos($modals, 'fa-circle-notch fa-spin') === false, 'в окне переноса нет старого крутящегося значка');
$init = src($root, 'assets/js/dashboard-init.js');
check(strpos($init, "classList.toggle('page-loader--backdrop'") !== false, 'showPageLoader переключает режим «только фон»');

echo ($fail === 0 ? "OK" : "FAILED") . ": {$total} проверок, провалов {$fail}\n";
exit($fail === 0 ? 0 : 1);
