<?php
/**
 * Тест: колонка «как Почта на Маке» шторкой на планшете и телефоне
 * (вид «как Почта на Маке», шаг 3, с 05.12.2026).
 *
 * Зачем: от 1200px колонка стоит слева всегда; уже — она выезжает шторкой по
 * кнопке в шапке. Это держится на четырёх местах сразу: кнопка в
 * partials/dashboard/header.php, затемнение в partials/dashboard/sidebar.php,
 * правила в core-mac.css и поведение в modules/sidebar.js. Выпадет одно —
 * кнопка ничего не откроет, шторка не закроется или уедет под нижнюю панель
 * вкладок телефона. Поведение целиком проверяется на стенде в браузере;
 * здесь — связи и правила, которые легко сломать правкой рядом.
 *
 * Запуск:  php tests/test_sidebar_drawer.php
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
    return (string)file_get_contents($ROOT . '/' . $rel);
}

function domOf(string $html): DOMXPath {
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
    libxml_clear_errors();
    return new DOMXPath($doc);
}

echo "── Кнопка в шапке\n";
$header = preg_replace('~<\?php.*?\?>~s', '', src('templates/partials/dashboard/header.php'));
$x = domOf($header);
$btn = $x->query('//header//button[@id="sbOpenBtn"]')->item(0);
check('кнопка есть в шапке', $btn !== null);
if ($btn !== null) {
    check('обычная кнопка (type="button"), не отправляет форму', $btn->getAttribute('type') === 'button');
    check('управляет колонкой: aria-controls="macSidebar", закрыта по умолчанию',
        $btn->getAttribute('aria-controls') === 'macSidebar' && $btn->getAttribute('aria-expanded') === 'false');
    check('подписана для чтения с экрана и подсказкой',
        trim($btn->getAttribute('aria-label')) !== '' && trim($btn->getAttribute('title')) !== '');
    $cls = ' ' . $btn->getAttribute('class') . ' ';
    check('размер под палец — от header-action-btn (core-touch.css), свой класс sb-open',
        strpos($cls, ' header-action-btn ') !== false && strpos($cls, ' sb-open ') !== false);
    $first = null;
    foreach ($x->query('//header')->item(0)->childNodes as $n) {
        if ($n instanceof DOMElement) { $first = $n; break; }
    }
    check('стоит первой в шапке (слева, как в «Почте»)', $first !== null && $first->getAttribute('id') === 'sbOpenBtn');
}

echo "── Затемнение\n";
$side = src('templates/partials/dashboard/sidebar.php');
check('затемнение рядом с колонкой, скрыто по умолчанию и не читается вслух',
    preg_match('~<div class="sb-scrim" id="sbScrim" hidden aria-hidden="true"></div>~', $side) === 1);

echo "── Вид (core-mac.css)\n";
$css = preg_replace('~/\*.*?\*/~s', '', src('assets/css/core-mac.css'));
check('кнопка скрыта по умолчанию', preg_match('/html\.mac-ui \.sb-open \{ display: none; \}/', $css) === 1);
$narrowAt = strpos($css, '@media (max-width: 1199.98px)');
check('есть блок «уже 1200px»', $narrowAt !== false);
$narrow = '';
if ($narrowAt !== false) {
    $depth = 0;
    for ($i = strpos($css, '{', $narrowAt); $i < strlen($css); $i++) {
        if ($css[$i] === '{') { $depth++; }
        if ($css[$i] === '}' && --$depth === 0) { break; }
    }
    $narrow = substr($css, $narrowAt, $i - $narrowAt + 1);
}
check('уже 1200px кнопка видна', preg_match('/html\.mac-ui \.sb-open \{[^}]*display: inline-flex/', $narrow) === 1);
check('закрытая шторка за левым краем и не в порядке Tab (visibility: hidden)',
    preg_match('/html\.mac-ui \.sb \{[^}]*transform: translateX\([^}]*visibility: hidden/s', $narrow) === 1);
check('открывается классом sb-drawer-open на <html>',
    preg_match('/html\.mac-ui\.sb-drawer-open \.sb \{[^}]*transform: none;[^}]*visibility: visible/s', $narrow) === 1);
// Нижняя панель вкладок телефона — 1040 (core-touch.css), окна Bootstrap — 1055
if (preg_match('/html\.mac-ui \.sb \{[^}]*z-index: (\d+)/s', $narrow, $zm)) {
    check('шторка выше панели вкладок (1040) и ниже окон (1055)', (int)$zm[1] > 1040 && (int)$zm[1] < 1055, $zm[1]);
} else {
    check('шторка выше панели вкладок (1040) и ниже окон (1055)', false, 'нет z-index');
}
check('затемнение на весь экран, под шторкой',
    preg_match('/html\.mac-ui \.sb-scrim \{[^}]*position: fixed;[^}]*inset: 0/s', $narrow) === 1);
check('пока шторка открыта, страница под ней не прокручивается',
    preg_match('/html\.mac-ui\.sb-drawer-open body \{[^}]*overflow: hidden/s', $narrow) === 1);
$wideAt = strpos($css, '@media (min-width: 1200px)');
check('шире 1200px шторки нет: кнопка и затемнение скрыты',
    $wideAt !== false && preg_match('/html\.mac-ui \.sb-open,\s*html\.mac-ui \.sb-scrim \{ display: none !important; \}/', substr($css, $wideAt)) === 1);
$reduce = substr($css, (int)strpos($css, 'prefers-reduced-motion: reduce'));
check('«Уменьшить движение» — шторка без выезда', strpos($reduce, 'html.mac-ui .sb,') !== false || strpos($reduce, 'html.mac-ui .sb {') !== false);

echo "── Поведение (modules/sidebar.js)\n";
$js = src('assets/js/modules/sidebar.js');
check('кнопка открывает шторку', strpos($js, "getElementById('sbOpenBtn')") !== false);
check('затемнение закрывает', strpos($js, "getElementById('sbScrim')") !== false);
check('Esc закрывает', strpos($js, "'Escape'") !== false);
check('шире 1200px шторка закрывается сама', strpos($js, "matchMedia('(min-width: 1200px)')") !== false);
check('кнопка сообщает, открыто ли (aria-expanded)', strpos($js, "setAttribute('aria-expanded'") !== false);
check('открытая шторка — окно для чтения с экрана (aria-modal)', strpos($js, "'aria-modal'") !== false);
check('API наружу: openDrawer / closeDrawer',
    preg_match('/window\.DashboardSidebar = \{[^}]*openDrawer[^}]*closeDrawer/s', $js) === 1);

echo "\n";
if ($failures > 0) {
    echo "ПРОВАЛ: $failures (пройдено $passed)\n";
    exit(1);
}
echo "OK: $passed проверок\n";
exit(0);
