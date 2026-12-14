<?php
/**
 * Тест: во время прокрутки строки под неподвижной мышкой не мелькают.
 * Логика режима (когда включается, когда снимается) — в
 * tests/scroll-calm.test.cjs; здесь — связи между файлами и стили.
 *
 * Запуск:  php tests/test_scroll_calm_wiring.php
 * Код выхода: 0 — прошло, 1 — есть падения.
 *
 * ── Зачем (стенд 14.12.2026, жалоба владельца «при прокрутке колёсиком
 *    иногда мерцания») ──
 *
 * Мышь стоит, таблица едет под ней. На каждый щелчок колеса браузер
 * переносит наведение на новую строку: строка подсвечивается, а в ячейку под
 * курсором cell-actions.js вставляет панельку «глазик / карандаш /
 * копировать». Подсветку браузер пересчитывает позже, чем двигает прокрутку,
 * — на снимках подсветка и панелька уезжают вверх вместе с «своей» строкой
 * и потом перескакивают под курсор. Это и есть мелькание под курсором.
 *
 * Как устроено. modules/scroll-calm.js на время прокрутки ставит на таблицу
 * класс is-scrolling. Все правила подсветки строк при наведении написаны с
 * условием «:where(:not(.is-scrolling))» на таблице — во время прокрутки они
 * просто не срабатывают, и строка выглядит ровно как без наведения. :where()
 * не добавляет правилу силы, поэтому вне прокрутки порядок правил прежний.
 * Панельку cell-actions.js во время прокрутки не ставит, а после — ставит в
 * ячейку под курсором.
 *
 * Что стережёт тест:
 *   1) каждое правило подсветки строки, которое может достать до таблицы
 *      аккаунтов, — с условием :where(:not(.is-scrolling)): новое правило без
 *      условия вернёт мелькание;
 *   2) модуль в манифесте раньше dashboard-main.js, и тот его запускает;
 *   3) cell-actions.js во время прокрутки панельку не ставит и возвращает её
 *      после.
 */

set_error_handler(static function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

ini_set('pcre.jit', '0');
ini_set('pcre.backtrack_limit', '10000000');

$ROOT = dirname(__DIR__);
$failures = 0;
$passed   = 0;

/**
 * @param string   $name
 * @param callable $fn возвращает array(ok, сообщение при провале)
 */
function scCheck($name, callable $fn)
{
    global $failures, $passed;
    try {
        $res = $fn();
        $ok  = $res[0];
        $msg = isset($res[1]) ? $res[1] : '';
    } catch (Throwable $e) {
        $ok  = false;
        $msg = get_class($e) . ': ' . $e->getMessage();
    }
    if ($ok) {
        $passed++;
        echo "  [OK]   $name\n";
    } else {
        $failures++;
        echo "  [FAIL] $name — $msg\n";
    }
}

/**
 * Прочитать файл проекта. Отсутствие файла — провал проверки, а не Warning.
 *
 * @param string $rel путь от корня
 * @return string
 */
function scSource($rel)
{
    global $ROOT;
    $path = $ROOT . '/' . $rel;
    if (!is_file($path)) {
        throw new RuntimeException("нет файла $rel");
    }
    return (string)file_get_contents($path);
}

/**
 * Убрать комментарии JS (/* *\/ и //), не трогая строки с «//» внутри URL
 * настолько, насколько это нужно для поиска вызовов.
 *
 * @param string $code
 * @return string
 */
function scStripJs($code)
{
    $code = preg_replace('~/\*.*?\*/~s', '', $code);
    return preg_replace('~(^|[^:\'"])//[^\n]*~', '$1', $code);
}

/**
 * Все селекторы стилей, к которым относится блок правил: текст перед каждой
 * «{», кроме @-правил, разбитый по запятым. Вложенность @media не важна —
 * важен только сам селектор.
 *
 * @param string $css
 * @return string[]
 */
function scSelectors($css)
{
    $css = preg_replace('~/\*.*?\*/~s', '', $css);
    $out = array();
    if (!preg_match_all('~([^{}]+)\{~', $css, $m)) {
        return $out;
    }
    foreach ($m[1] as $head) {
        $head = trim($head);
        if ($head === '' || $head[0] === '@') {
            continue;
        }
        foreach (explode(',', $head) as $sel) {
            $sel = trim(preg_replace('~\s+~', ' ', $sel));
            if ($sel !== '') {
                $out[] = $sel;
            }
        }
    }
    return $out;
}

/**
 * Подсветка строки таблицы при наведении: в селекторе есть «tr…:hover».
 * Скобки :where()/:is() разбивают селектор по запятым неверно, но в правилах
 * строк их нет — если появятся, тест покажет такой селектор как нарушение.
 *
 * @param string $sel
 * @return bool
 */
function scIsRowHover($sel)
{
    return (bool)preg_match('/(^|[\s>+~(])tr(?![\w-])[^\s>+~,]*:hover/', $sel);
}

/**
 * Может ли правило достать до таблицы аккаунтов: она #accountsTable с
 * классами «ac-table table-hover». Класса table у неё нет (ни в шаблоне, ни
 * из скриптов), поэтому общие правила .table tbody tr:hover её не касаются и
 * условие им НЕ ставится — см. следующую проверку.
 *
 * @param string $sel
 * @return bool
 */
function scTargetsAccounts($sel)
{
    return (bool)preg_match('~(\.ac-table|#accountsTable)(?![\w-])~', $sel)
        && strpos($sel, 'mac-solo') === false;
}

$CSS_FILES = array(
    'assets/css/core-base.css',
    'assets/css/core-components.css',
    'assets/css/core-dark.css',
    'assets/css/core-design-v2.css',
    'assets/css/core-mac.css',
    'assets/css/core-mobile.css',
    'assets/css/core-plugins.css',
    'assets/css/core-tables.css',
    'assets/css/core-theme.css',
    'assets/css/core-touch.css',
);

echo "Во время прокрутки строки под мышкой не мелькают\n";

// ── 1. Стили ────────────────────────────────────────────────────────────────
scCheck('все правила подсветки строк таблицы — с условием :where(:not(.is-scrolling))', function () use ($CSS_FILES) {
    $sources = array();
    foreach ($CSS_FILES as $rel) {
        $sources[$rel] = scSource($rel);
    }
    // Встроенные стили главной тоже подключаются к таблице.
    $tpl = scSource('templates/dashboard.php');
    if (preg_match_all('~<style[^>]*>(.*?)</style>~s', $tpl, $m)) {
        $sources['templates/dashboard.php'] = implode("\n", $m[1]);
    }
    $found = 0;
    $bad = array();
    foreach ($sources as $rel => $css) {
        foreach (scSelectors($css) as $sel) {
            if (!scIsRowHover($sel) || !scTargetsAccounts($sel)) {
                continue;
            }
            $found++;
            if (strpos($sel, ':where(:not(.is-scrolling))') === false) {
                $bad[] = "$rel: $sel";
            }
        }
    }
    if ($found < 10) {
        return array(false, "нашлось только $found правил подсветки строк — разбор стилей сломался?");
    }
    return array(!$bad, "без условия:\n         " . implode("\n         ", $bad));
});

scCheck('условие стоит на таблице, а не на строке (иначе не сработает)', function () use ($CSS_FILES) {
    $bad = array();
    foreach ($CSS_FILES as $rel) {
        foreach (scSelectors(scSource($rel)) as $sel) {
            if (strpos($sel, '.is-scrolling') === false) {
                continue;
            }
            if (!preg_match('~(\.ac-table|#accountsTable):where\(:not\(\.is-scrolling\)\)~', $sel)) {
                $bad[] = "$rel: $sel";
            }
        }
    }
    return array(!$bad, implode('; ', $bad));
});

scCheck('у таблицы аккаунтов нет класса table — общие правила .table её не касаются', function () {
    $tpl = scSource('templates/partials/table/table.php');
    if (!preg_match('~<table[^>]*id="accountsTable"[^>]*>~', $tpl, $m)) {
        return array(false, 'не нашёл <table id="accountsTable">');
    }
    if (!preg_match('~class="([^"]*)"~', $m[0], $c)) {
        return array(false, 'у таблицы нет class');
    }
    return array(!in_array('table', preg_split('~\s+~', trim($c[1])), true),
        'таблице вернули класс table — тогда правила .table tbody tr:hover тоже нужно писать с условием');
});

// Цена переключения. Браузер на смену класса is-scrolling у таблицы
// перепроверяет только те элементы внутри неё, на которые указывает правая
// часть правил с этим классом. Правило «… tr:hover td» без класса у ячейки
// заставляло перепроверять ВСЕ ~10 800 ячеек страницы: 17–19 мс на каждое
// включение и выключение (стенд 14.12.2026, 200 строк × 54 колонки), против
// 1,6 мс, когда правая часть — строка (200 штук) или ячейка с классом.
scCheck('правила с is-scrolling не кончаются голой ячейкой (иначе переключение стоит 17 мс)', function () use ($CSS_FILES) {
    $bad = array();
    foreach ($CSS_FILES as $rel) {
        foreach (scSelectors(scSource($rel)) as $sel) {
            if (strpos($sel, '.is-scrolling') === false) {
                continue;
            }
            $parts = preg_split('~\s*[\s>+\~]\s*~', $sel);
            $last = end($parts);
            if (preg_match('~^(td|th|span|div|i|a|button)(:[\w-]+(\([^)]*\))?)*$~', $last)) {
                $bad[] = "$rel: $sel";
            }
        }
    }
    return array(!$bad, implode('; ', $bad));
});

// ── 2. Подключение ──────────────────────────────────────────────────────────
scCheck('модуль подключён в dashboard.sync.js раньше dashboard-main.js', function () use ($ROOT) {
    require_once $ROOT . '/includes/AssetBundles.php';
    $files = AssetBundles::files('dashboard.sync.js');
    $mod  = array_search('assets/js/modules/scroll-calm.js', $files, true);
    $main = array_search('assets/js/modules/dashboard-main.js', $files, true);
    if ($mod === false) {
        return array(false, 'scroll-calm.js нет в манифесте dashboard.sync.js');
    }
    return array($main !== false && $mod < $main, 'модуль должен загружаться раньше dashboard-main.js, который его запускает');
});

scCheck('dashboard-main.js запускает модуль', function () {
    $code = scStripJs(scSource('assets/js/modules/dashboard-main.js'));
    return array((bool)preg_match('~DashboardScrollCalm\.init\s*\(~', $code), 'нет вызова DashboardScrollCalm.init()');
});

// ── 3. Панелька кнопок ячейки ───────────────────────────────────────────────
scCheck('cell-actions.js во время прокрутки панельку не ставит', function () {
    $code = scStripJs(scSource('assets/js/modules/cell-actions.js'));
    if (!preg_match('~function\s+onMouseOver\s*\([^)]*\)\s*\{(.*?)\n  \}~s', $code, $m)) {
        return array(false, 'не нашёл onMouseOver');
    }
    return array((bool)preg_match('~scrollCalm\s*\(\s*\)~', $m[1]) && strpos($m[1], 'removePanel') !== false,
        'onMouseOver должна при прокрутке убирать панель и выходить (scrollCalm())');
});

scCheck('cell-actions.js возвращает панельку в ячейку под курсором после прокрутки', function () {
    $code = scStripJs(scSource('assets/js/modules/cell-actions.js'));
    $listens = (bool)preg_match('~addEventListener\(\s*[\'"]dashboard:scrollcalm[\'"]~', $code);
    $hover = strpos($code, 'tr:hover') !== false && strpos($code, 'td:hover') !== false;
    return array($listens && $hover, 'нужно слушать dashboard:scrollcalm и искать ячейку под курсором (tr:hover, потом td:hover)');
});

echo "\nИтого: пройдено $passed, упало $failures\n";
exit($failures > 0 ? 1 : 0);
