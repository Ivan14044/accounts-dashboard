<?php
/**
 * Тест: обои и зерно страницы — отдельный слой .mac-wall, а не
 * псевдоэлементы <body> (assets/css/core-mac.css, раздел 2).
 *
 * Запуск:  php tests/test_mac_wall_layer.php
 * Код выхода: 0 — прошло, 1 — есть падения. Без сети и БД. TEST_ROOT
 * позволяет прогнать тест по другому дереву (старый коммит — убедиться,
 * что он там падает).
 *
 * Зачем. Жалоба владельца (07.12.2026): при отметке и переносе 200
 * аккаунтов «микрофризы». После разбора таблицы первая отметка на живой
 * панели всё ещё отзывалась за 0,3 с, а следующие — за 0,02–0,05.
 * Первая отметка ставит класс has-selection на <body>; так же Bootstrap
 * ставит modal-open на <body> при открытии ЛЮБОГО окна. Замер на проде
 * (Хром владельца, 1707×1213, 200 строк, медианы по 4–5 повторам):
 *   класс на <body>, не задевающий ни одного правила — 0,22 с до кадра;
 *   тот же класс на <html>, на таблице, на панели   — 0,01 с;
 *   без обоев на body::before/::after               — 0,006–0,013 с;
 *   обои отдельным элементом, вид тот же:
 *     класс на <body>                0,226 → 0,011 с,
 *     «как открытие окна»            0,252 → 0,026 с,
 *     отступ снизу у <body>          0,217 → 0,017 с.
 * Любая правка <body> пересчитывает его псевдоэлементы, а обои — это два
 * слоя во весь экран (четыре мягких пятна и зерно из SVG-шума). Браузер
 * рисует их заново, а за ними — всё стекло поверх (колонка, шапка, панель
 * выбранных). Почему пересчёт псевдоэлементов ведёт к перерисовке, внутри
 * браузера не выяснялось; сам эффект воспроизводится стабильно.
 *
 * Тест стережёт:
 *   1) в стилях обоев на body::before / body::after больше нет — ни в
 *      основном правиле, ни в разделе «Уменьшить прозрачность»;
 *   2) у .mac-wall тот же вид и место: fixed во весь экран, под всем
 *      (отрицательный z-index), не ловит мышь, пятна — на самом слое, зерно —
 *      на его ::after с той же прозрачностью;
 *   3) на каждой странице с классом mac-ui элемент обоев стоит первым в
 *      <body> и скрыт от чтения с экрана.
 */

set_error_handler(static function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

$ROOT = getenv('TEST_ROOT') ?: dirname(__DIR__);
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

/** Текст без комментариев CSS, чтобы пояснения не давали ложных совпадений. */
function cssPlain(string $css): string {
    return (string)preg_replace('~/\*.*?\*/~s', '', $css);
}

/** Тело правила по точному селектору (первое вхождение) или null. */
function ruleBody(string $css, string $selectorRe): ?string {
    if (preg_match('~(?:^|[}\s])' . $selectorRe . '\s*\{([^}]*)\}~', $css, $m) === 1) {
        return $m[1];
    }
    return null;
}

$css = cssPlain((string)file_get_contents($ROOT . '/assets/css/core-mac.css'));

echo "── Стили\n";
check('обоев на body::before / body::after больше нет',
    // (?<![\w-]) — чтобы не путать с .sb-fold-body::before (папки колонки)
    preg_match('~(?<![\w-])body::(before|after)~', $css) === 0,
    'любая правка <body> перерисовывает их и стекло над ними — 0,2 с на проде');

$wall = ruleBody($css, 'html\.mac-ui \.mac-wall');
check('правило слоя обоев есть', $wall !== null);
$wall = (string)$wall;
check('слой во весь экран и не прокручивается',
    preg_match('~position:\s*fixed~', $wall) === 1 && preg_match('~inset:\s*0~', $wall) === 1);
check('слой под всем содержимым (отрицательный z-index)', preg_match('~z-index:\s*-\d~', $wall) === 1);
check('слой не перехватывает мышь', preg_match('~pointer-events:\s*none~', $wall) === 1);
check('пятна обоев — на самом слое', substr_count($wall, 'radial-gradient(') === 4 && strpos($wall, 'var(--mac-wall)') !== false);

$grain = ruleBody($css, 'html\.mac-ui \.mac-wall::after');
check('зерно — на ::after слоя', $grain !== null);
$grain = (string)$grain;
check('зерно с прежней прозрачностью',
    strpos($grain, 'var(--mac-grain)') !== false
    && preg_match('~opacity:\s*calc\(var\(--mac-grain-o\)\s*\*\s*\.6\)~', $grain) === 1);
check('зерно лежит поверх пятен и во весь слой',
    preg_match('~position:\s*absolute~', $grain) === 1 && preg_match('~inset:\s*0~', $grain) === 1);

$rtPos = strpos($css, 'prefers-reduced-transparency: reduce');
$rt = $rtPos === false ? '' : substr($css, (int)$rtPos, 3000);
check('«Уменьшить прозрачность» по-прежнему убирает зерно',
    preg_match('~html\.mac-ui \.mac-wall::after[^{]*\{\s*display:\s*none~', $rt) === 1
    || preg_match('~html\.mac-ui \.mac-wall::after\s*\{\s*display:\s*none~', $rt) === 1);

echo "── Страницы\n";
$pages = array_merge(glob($ROOT . '/*.php') ?: [], glob($ROOT . '/templates/*.php') ?: []);
$macPages = 0;
foreach ($pages as $file) {
    $src = (string)file_get_contents($file);
    if (preg_match('~<html[^>]*class="[^"]*\bmac-ui\b~', $src) !== 1) {
        continue;
    }
    $macPages++;
    $name = substr($file, strlen($ROOT) + 1);
    $ok = preg_match('~<body[^>]*>\s*<div class="mac-wall" aria-hidden="true"></div>~', $src) === 1;
    check("$name: слой обоев первым в <body>", $ok, 'без него страница останется без пятен и зерна');
}
check('страниц в материале главной найдено не меньше 11', $macPages >= 11, "найдено $macPages");

echo "\n";
echo $failures === 0 ? "ALLOK ($passed)\n" : "FAILED: $failures, passed: $passed\n";
exit($failures === 0 ? 0 : 1);
