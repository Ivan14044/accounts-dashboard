<?php
/**
 * Анимированные значки (includes/AnimatedIcons.php + assets/css/animated-icons.css).
 *
 * Значки перенесены по чертежам набора Lucide Animated (21st.dev, лицензия MIT)
 * без React: разметка — SVG внутри <i>, движение — CSS. Тест стережёт:
 *  - разметку каждого значка (обёртка <i class="ai ai-имя">, SVG 24×24,
 *    цвет от текста, без встроенных стилей);
 *  - что каждое имя, которое зовут шаблоны, есть в наборе (опечатка в имени
 *    даёт пустое место вместо значка, и глазами её легко пропустить);
 *  - что нужные кнопки получили анимированный значок, а старый шрифтовой убран;
 *  - что у каждого значка есть движение, и всё движение спрятано под
 *    «мышь с наведением» и «движение не уменьшено»;
 *  - что автообновление больше не перезаписывает содержимое своей кнопки
 *    (иначе анимированный значок заменился бы старым шрифтовым при щелчке).
 */

set_error_handler(function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

$root = dirname(__DIR__);
require_once $root . '/includes/AnimatedIcons.php';

$fails = 0;
$checks = 0;
function check($cond, $msg)
{
    global $fails, $checks;
    $checks++;
    if (!$cond) {
        $fails++;
        echo "FAIL: {$msg}\n";
    }
}

$names = AnimatedIcons::names();
check(count($names) >= 8, 'в наборе не меньше 8 значков');

foreach ($names as $name) {
    $html = AnimatedIcons::html($name);
    check(strpos($html, '<i class="ai ai-' . $name . '" aria-hidden="true">') === 0, "{$name}: обёртка <i class=\"ai ai-{$name}\" aria-hidden>");
    check(substr($html, -4) === '</i>', "{$name}: закрыт </i>");
    check(strpos($html, 'viewBox="0 0 24 24"') !== false, "{$name}: SVG 24×24");
    check(strpos($html, 'style=') === false, "{$name}: без встроенных стилей");
    check(strpos($html, 'fill="none"') !== false && strpos($html, 'stroke="currentColor"') !== false, "{$name}: линия цветом текста");
    $doc = new DOMDocument();
    check(@$doc->loadXML($html) !== false, "{$name}: разметка корректна (закрытые теги)");
}

check(AnimatedIcons::html('нет-такого') === '', 'неизвестное имя → пустая строка, не фатал');
check(strpos(AnimatedIcons::html('refresh', 'me-1'), 'class="ai ai-refresh me-1"') !== false, 'дополнительный класс дописывается');
check(strpos(AnimatedIcons::html('refresh', '"><script>'), '<script>') === false, 'дополнительный класс экранируется');

// Все вызовы в шаблонах и страницах — по существующим именам
$used = array();
$pageFiles = array();
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/templates'));
foreach ($it as $f) {
    if (substr($f->getFilename(), -4) === '.php') $pageFiles[] = $f->getPathname();
}
foreach (glob($root . '/*.php') as $f) $pageFiles[] = $f;
foreach ($pageFiles as $path) {
    $f = new SplFileInfo($path);
    $src = file_get_contents($f->getPathname());
    if (preg_match_all("/AnimatedIcons::html\\('([a-z-]+)'/", $src, $m)) {
        foreach ($m[1] as $n) {
            $used[$n] = true;
            check(in_array($n, $names, true), "шаблон " . basename($f->getPathname()) . " зовёт неизвестный значок «{$n}»");
        }
        check(strpos($src, "AnimatedIcons.php") !== false, basename($f->getPathname()) . ': сам подключает AnimatedIcons.php (партиал самодостаточен)');
    }
}
check(count($used) >= 8, 'шаблоны используют не меньше 8 разных значков');

// Нужные кнопки получили новые значки
$tpl = file_get_contents($root . '/templates/dashboard.php');
$hdr = file_get_contents($root . '/templates/partials/dashboard/header.php');
$flt = file_get_contents($root . '/templates/partials/dashboard/filters.php');
$expect = array(
    array($hdr, 'id="themeToggle"', 'theme', 'fa-moon'),
    array($hdr, 'autoRefreshToggle', 'refresh', 'fa-sync-alt'),
    array($hdr, 'data-bs-target="#settingsModal"', 'settings', 'fa-cog'),
    array($hdr, 'trash.php', 'trash', 'fa-trash-alt'),
    array($tpl, 'id="addAccountBtn"', 'plus', 'fa-plus'),
    array($tpl, 'id="validateAccountsBtn"', 'check-check', 'fa-check-double'),
    array($tpl, 'id="undoLastActionBtn"', 'undo', 'fa-undo'),
    array($tpl, 'id="actionJournalBtn"', 'history', 'fa-history'),
    array($tpl, 'id="deleteSelected"', 'trash', 'fa-trash"'),
    array($flt, 'class="filters-modern-btn"', 'sliders', 'fa-sliders-h'),
    array($flt, 'id="applyFiltersBtn"', 'refresh', 'fa-sync-alt'),
    array($tpl, 'id="transferAccountsBtn"', 'transfer', 'fa-exchange-alt'),
    array($tpl, 'id="findByListBtn"', 'clipboard-check', 'fa-clipboard-list'),
    array($tpl, 'id="clearAllSelectedBtn"', 'x', 'fa-times-circle'),
    array($tpl, 'id="changeStatusSelected"', 'tag', 'fa-tag'),
    array($tpl, 'id="bulkEditFieldBtn"', 'square-pen', 'fa-edit'),
    array($tpl, 'id="exportSelectedCsv"', 'file-sheet', 'fa-file-csv'),
    array($tpl, 'id="exportSelectedTxt"', 'file-text', 'fa-file-alt'),
);

// Подпись «Фильтры» — линейная воронка, как и кнопки рядом
check(strpos($flt, "AnimatedIcons::html('funnel')") !== false && strpos(substr($flt, 0, 800), 'fa-filter') === false, 'подпись «Фильтры»: воронка из набора вместо шрифтовой');

// «Сохранённые фильтры» рисует JS — разметка закладки повторена дословно
$sf = file_get_contents($root . '/assets/js/saved-filters.js');
check(strpos($sf, AnimatedIcons::html('bookmark', 'me-1')) !== false, 'saved-filters.js: закладка совпадает с AnimatedIcons::html(\'bookmark\', \'me-1\')');
check(strpos($sf, 'fa-bookmark me-1') === false, 'saved-filters.js: шрифтовая закладка на кнопке убрана');
foreach ($expect as $e) {
    list($src, $marker, $icon, $old) = $e;
    $p = strpos($src, $marker);
    check($p !== false, "кнопка {$marker} найдена");
    if ($p === false) continue;
    // Содержимое кнопки — до ближайшего закрывающего тега кнопки/ссылки
    $end = min(array_filter(array(strpos($src, '</button>', $p), strpos($src, '</a>', $p)), 'is_int'));
    $body = substr($src, $p, $end - $p);
    check(strpos($body, "AnimatedIcons::html('{$icon}'") !== false, "{$marker}: значок «{$icon}»");
    check(strpos($body, $old) === false, "{$marker}: старый шрифтовой значок {$old} убран");
}

// CSS: движение есть у каждого значка и только под нужными условиями
$css = file_get_contents($root . '/assets/css/animated-icons.css');
$noComments = preg_replace('~/\*.*?\*/~s', '', $css);
foreach ($names as $name) {
    if (in_array($name, AnimatedIcons::STILL, true)) continue;
    check(strpos($noComments, '.ai-' . $name) !== false, "CSS: есть правила для «{$name}»");
}
check(count(array_diff(AnimatedIcons::STILL, $names)) === 0, 'STILL — только имена из набора');
$motionPos = strpos($noComments, '@media (hover: hover) and (prefers-reduced-motion: no-preference)');
check($motionPos !== false, 'CSS: движение под (hover: hover) и (prefers-reduced-motion: no-preference)');
$before = $motionPos === false ? $noComments : substr($noComments, 0, $motionPos);
check(!preg_match('/\b(animation|transition)\s*:/', $before), 'CSS: до блока движения нет ни анимаций, ни переходов');
check(!preg_match('/cubic-bezier\([^)]*,\s*1\.[0-9]+/', $noComments) && !preg_match('/cubic-bezier\([^,]+,\s*-/', $noComments), 'CSS: без кривых с перелётом');
check(strpos($noComments, 'dashboard-perf-light') !== false, 'CSS: облегчённый режим глушит движение');

// Сборка: файл стилей в бандле до core-mac.css
$bundles = file_get_contents($root . '/includes/AssetBundles.php');
$pa = strpos($bundles, "assets/css/animated-icons.css");
$pm = strpos($bundles, "assets/css/core-mac.css");
check($pa !== false && $pm !== false && $pa < $pm, 'animated-icons.css в бандле core.css и раньше core-mac.css');

// Автообновление не переписывает содержимое кнопки
$ar = file_get_contents($root . '/assets/js/modules/auto-refresh.js');
check(strpos($ar, 'toggleBtn.innerHTML') === false, 'auto-refresh.js не перезаписывает значок кнопки');

// Кнопка темы: theme-toggle.js не подменяет значок с движением
$tt = file_get_contents($root . '/assets/js/theme-toggle.js');
check(strpos($tt, "classList.contains('ai')") !== false, 'theme-toggle.js не трогает значок .ai');
check(strpos($noComments, 'html[data-bs-theme="dark"] .ai-theme .ai-moon') !== false, 'CSS: в тёмной теме луна спрятана, видно солнце');

// ── Другие страницы (с 06.12.2026) ──
// Страница → значки, которые обязаны на ней стоять, и шрифтовые, которых на
// кнопках больше быть не должно (по одному маркеру-кнопке на строку).
$pages = array(
    'templates/favorites.php' => array(
        array('id="themeToggle"', 'theme', 'fa-moon'),
        array('page-nav-back">', 'arrow-left', 'fa-arrow-left'),
        array('title="Выйти из системы"', 'logout', 'fa-sign-out-alt'),
        array('title="Сбросить поиск"', 'x', 'fa-times'),
        array('class="btn-table-open">', 'arrow-right', 'fa-arrow-right'),
    ),
    'templates/trash.php' => array(
        array('id="themeToggle"', 'theme', 'fa-moon'),
        array('id="saveRetentionBtn">', 'check', 'fa-save'),
        array('id="purgeOldBtn">', 'sparkles', 'fa-broom'),
        array('id="restoreSelectedBtn" disabled>', 'undo', 'fa-undo'),
        array('id="deletePermanentlyBtn" disabled>', 'trash', 'fa-minus-circle'),
        array('id="emptyTrashBtn">', 'flame', 'fa-dumpster-fire'),
        array('title="История изменений">', 'history', 'fa-clock-rotate-left'),
        array('id="confirmDeleteOk" disabled>', 'trash', 'fa-minus-circle'),
    ),
    'view.php' => array(
        array('id="themeToggle"', 'theme', 'fa-moon'),
        array('data-av-action="copy-json"', 'code', 'fa-code'),
        array('id="downloadJsonBtn"', 'download', 'fa-download'),
        array('<a class="av-back"', 'arrow-left', 'fa-arrow-left'),
        array('data-av-action="duplicate"', 'copy-plus', 'fa-clone'),
        array('data-av-action="copy-all"', 'clipboard-check', 'fa-clipboard-list'),
        array('data-av-action="copy-access"', 'key', 'fa-key'),
    ),
    'history.php' => array(array('id="themeToggle"', 'theme', 'fa-moon')),
    'login.php' => array(array('id="themeToggle"', 'theme', 'fa-moon')),
    'log.php' => array(
        array('id="themeToggle"', 'theme', 'fa-moon'),
        array('onclick="location.reload()"', 'refresh', 'fa-sync-alt'),
        array('onclick="clearLogs()"', 'trash', 'fa-trash'),
    ),
    'admin_logs.php' => array(
        array('id="themeToggle"', 'theme', 'fa-moon'),
        array('id="autoRefreshBtn"', 'refresh', 'fa-sync-alt'),
        array('class="action-btn view-btn"', 'eye', 'fa-eye'),
        array('class="action-btn history-btn"', 'history', 'fa-history'),
        array('class="action-btn filter-btn"', 'funnel', 'fa-filter'),
    ),
    'admin_duplicates.php' => array(array('id="themeToggle"', 'theme', 'fa-moon')),
    'bundles.php' => array(
        array('id="themeToggle"', 'theme', 'fa-moon'),
        array('href="bundles.php?download=', 'download', 'fa-download'),
    ),
    'export_logs.php' => array(array('id="themeToggle"', 'theme', 'fa-moon')),
);
foreach ($pages as $rel => $buttons) {
    $src = (string)file_get_contents($root . '/' . $rel);
    check(strpos($src, 'includes/AnimatedIcons.php') !== false, "{$rel}: подключает AnimatedIcons.php");
    // Стили значков: страницы колонки берут их из бандла core.css, остальные —
    // отдельной ссылкой ДО мобильного слоя (порядок как в бандле)
    if (strpos($src, "AssetBundles::tags('core.css')") === false) {
        $pa = strpos($src, 'assets/css/animated-icons.css');
        $pt = strpos($src, '<link href="assets/css/core-touch.css');
        check($pa !== false && $pt !== false && $pa < $pt, "{$rel}: animated-icons.css подключён до core-touch.css");
    }
    foreach ($buttons as $b) {
        list($marker, $icon, $old) = $b;
        $p = strpos($src, $marker);
        check($p !== false, "{$rel}: кнопка {$marker} найдена");
        if ($p === false) continue;
        $end = min(array_filter(array(strpos($src, '</button>', $p), strpos($src, '</a>', $p)), 'is_int'));
        $body = substr($src, $p, $end - $p);
        check(strpos($body, "AnimatedIcons::html('{$icon}'") !== false, "{$rel}: {$marker} — значок «{$icon}»");
        check(strpos($body, $old) === false, "{$rel}: {$marker} — шрифтовой {$old} убран");
    }
}
// Окно подробностей журнала рисует JS: разметку значков отдаёт PHP, своей копии нет
$al = (string)file_get_contents($root . '/admin_logs.php');
check(strpos($al, 'const MODAL_ICONS = <?= json_encode(') !== false, 'admin_logs.php: значки окна подробностей приходят из AnimatedIcons');
check(strpos($al, 'fa-eye me-1') === false && strpos($al, 'fa-filter me-1') === false, 'admin_logs.php: в окне подробностей нет шрифтовых значков');
// «Скопировано» на странице аккаунта показывается display — inline сломал бы размер SVG
$avCss = (string)file_get_contents($root . '/assets/css/account-view.css');
check(strpos($avCss, '.av-btn.is-copied .av-done { display: inline-block; }') !== false
    && strpos($avCss, '.av-copy.is-copied .av-done { display: inline-block; }') !== false,
    'account-view.css: галочка «Скопировано» — inline-block (у SVG есть размер)');

echo $fails ? "\n{$fails} из {$checks} проверок упали\n" : "OK: {$checks} проверок\n";
exit($fails ? 1 : 0);
