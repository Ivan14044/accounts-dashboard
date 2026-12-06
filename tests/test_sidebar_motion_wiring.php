<?php
/**
 * Тест: движение строк левой колонки подключено там, где строки переставляются.
 *
 * Зачем (06.12.2026). Владелец: закрепление и перенос статусов в колонке
 * «без анимации как-то работает. Вот мне не нравится». Само движение живёт в
 * assets/js/modules/sidebar-motion.js (его логику стережёт
 * tests/sidebar-motion.test.cjs), а здесь — что до него вообще доходит дело:
 *   - модуль грузится РАНЬШЕ колонки на всех трёх страницах с колонкой:
 *     на главной — в бандле, в избранном и корзине — отдельным тегом. Иначе
 *     колонка при запуске не найдёт window.DashboardSidebarMotion и тихо
 *     останется без движения;
 *   - все места, которые переставляют строки, перерисовывают через
 *     withMotion(): закреплённые (renderPinned), раскрыть/свернуть папку
 *     (setOpen), перекладка по папкам (relayout) и «Свернуть/Раскрыть все»
 *     (setAllOpen) — одним движением, а не десятком подряд;
 *   - без модуля колонка работает как раньше: withMotion() просто
 *     перерисовывает.
 *
 * Запуск:  php tests/test_sidebar_motion_wiring.php
 * Код выхода: 0 — прошло, 1 — есть падения.
 */

set_error_handler(static function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

$ROOT = dirname(__DIR__);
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

function src(string $rel): string {
    global $ROOT;
    $path = $ROOT . '/' . $rel;
    return is_file($path) ? (string)file_get_contents($path) : '';
}

/** Тело функции `function name(...) { ... }` по балансу скобок ('' если нет). */
function fnBody(string $js, string $name): string {
    if (!preg_match('~function\s+' . preg_quote($name, '~') . '\s*\([^)]*\)\s*\{~', $js, $m, PREG_OFFSET_CAPTURE)) {
        return '';
    }
    $i = $m[0][1] + strlen($m[0][0]);
    $depth = 1;
    $n = strlen($js);
    for ($j = $i; $j < $n; $j++) {
        if ($js[$j] === '{') $depth++;
        if ($js[$j] === '}') { $depth--; if ($depth === 0) return substr($js, $i, $j - $i); }
    }
    return '';
}

$bundles  = src('includes/AssetBundles.php');
$sidebar  = src('assets/js/modules/sidebar.js');
$folders  = src('assets/js/modules/sidebar-folders.js');
$motion   = src('assets/js/modules/sidebar-motion.js');

echo "── Модуль и подключение\n";
check('модуль движения колонки есть', $motion !== '');
check('модуль объявляет window.DashboardSidebarMotion с around()',
    (bool)preg_match('~window\.DashboardSidebarMotion\s*=\s*\{[^}]*\baround\b~s', $motion));
$posM = strpos($bundles, "'assets/js/modules/sidebar-motion.js'");
$posS = strpos($bundles, "'assets/js/modules/sidebar.js'");
$posF = strpos($bundles, "'assets/js/modules/sidebar-folders.js'");
check('в бандле главной модуль стоит ДО sidebar.js и sidebar-folders.js',
    $posM !== false && $posS !== false && $posF !== false && $posM < $posS && $posM < $posF);
foreach (array('templates/favorites.php', 'templates/trash.php') as $tpl) {
    $html = src($tpl);
    $m = strpos($html, 'assets/js/modules/sidebar-motion.js?v=');
    $s = strpos($html, 'assets/js/modules/sidebar.js?v=');
    check("$tpl: модуль подключён и стоит ДО sidebar.js", $m !== false && $s !== false && $m < $s);
}

echo "── Перестановки идут через движение\n";
foreach (array('renderPinned', 'setOpen') as $fn) {
    $body = fnBody($sidebar, $fn);
    check("sidebar.js: $fn() перерисовывает через withMotion()", $body !== '' && strpos($body, 'withMotion(') !== false);
}
foreach (array('relayout', 'setAllOpen') as $fn) {
    $body = fnBody($folders, $fn);
    check("sidebar-folders.js: $fn() перерисовывает через withMotion()", $body !== '' && strpos($body, 'withMotion(') !== false);
}
foreach (array('sidebar.js' => $sidebar, 'sidebar-folders.js' => $folders) as $name => $js) {
    $w = fnBody($js, 'withMotion');
    check("$name: withMotion() без модуля просто перерисовывает",
        $w !== '' && strpos($w, 'DashboardSidebarMotion') !== false && (bool)preg_match('~:\s*fn\(\)~', $w));
}
check('поиск в колонке не анимируется (строки прячутся мгновенно)',
    strpos(fnBody($sidebar, 'applySearch'), 'withMotion(') === false);

echo "\n";
echo $failures === 0 ? "ИТОГ: прошло $passed\n" : "ИТОГ: не прошло $failures из " . ($passed + $failures) . "\n";
exit($failures === 0 ? 0 : 1);
