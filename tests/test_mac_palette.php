<?php
/**
 * Тест: палитра материала главной «как Почта на Маке» (assets/css/core-mac.css)
 * — без зелёного и холодных цветов — и галочки, которые не мигают.
 *
 * Запуск:  php tests/test_mac_palette.php
 * Код выхода: 0 — прошло, 1 — есть падения.
 *
 * Зачем (05.12.2026, жалобы владельца):
 *   1. «Зелёный сюда не вписывается». Зелёный приходил из пяти мест сразу:
 *      точки статусов в колонке (sold, king…), значки «хороших» статусов в
 *      таблице, кнопка «Восстановить» в корзине, «+N» у изменений, мятное
 *      пятно обоев в тёмной теме за стеклом колонки. Цвет «успеха» в слое
 *      главной теперь графит — тот же, что у главной кнопки, — а обои и
 *      статусы тёплые. Проверяем все цвета, записанные в core-mac.css, и
 *      цвета в тех частях главной, что пишут цвет мимо слоя.
 *   2. «При наведении на чекбоксы они становятся белыми, моргают». В светлой
 *      теме правило наведения (core-base) шло ПОСЛЕ правила «отмечено» с той
 *      же силой и заливало отмеченную галочку почти белым — с белой же
 *      галочкой, то есть отметка пропадала под курсором. В тёмной ещё хуже:
 *      «отмечено» было почти белым квадратом с белой галочкой всегда.
 *      Слой главной задаёт свои цвета: отмеченная остаётся залитой и при
 *      наведении, а галочка контрастна заливке в обеих темах.
 *
 * Живой замер на стенде — в отчёте PR; здесь — инварианты, которые ломаются
 * незаметно для глаза в одной из тем.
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

/**
 * Цвет → [оттенок 0..360, насыщенность 0..1, светлота 0..1] или null.
 * Понимает #rgb, #rrggbb, rgb()/rgba() с запятыми или пробелами.
 */
function colorHsl(string $c): ?array {
    $c = strtolower(trim($c));
    if (preg_match('~^#([0-9a-f]{3})$~', $c, $m)) {
        $r = hexdec($m[1][0] . $m[1][0]); $g = hexdec($m[1][1] . $m[1][1]); $b = hexdec($m[1][2] . $m[1][2]);
    } elseif (preg_match('~^#([0-9a-f]{6})$~', $c, $m)) {
        $r = hexdec(substr($m[1], 0, 2)); $g = hexdec(substr($m[1], 2, 2)); $b = hexdec(substr($m[1], 4, 2));
    } elseif (preg_match('~^rgba?\(\s*([\d.]+)[\s,]+([\d.]+)[\s,]+([\d.]+)~', $c, $m)) {
        $r = (float)$m[1]; $g = (float)$m[2]; $b = (float)$m[3];
    } else {
        return null;
    }
    $r /= 255; $g /= 255; $b /= 255;
    $max = max($r, $g, $b); $min = min($r, $g, $b);
    $l = ($max + $min) / 2;
    $d = $max - $min;
    if ($d < 1e-9) {
        return array(0.0, 0.0, $l);
    }
    $s = $l > 0.5 ? $d / (2 - $max - $min) : $d / ($max + $min);
    if ($max === $r)      { $h = 60 * fmod((($g - $b) / $d), 6); }
    elseif ($max === $g)  { $h = 60 * ((($b - $r) / $d) + 2); }
    else                  { $h = 60 * ((($r - $g) / $d) + 4); }
    if ($h < 0) { $h += 360; }
    return array($h, $s, $l);
}

/** Зелёный или холодный (мятный, бирюзовый, голубой, синий) заметной насыщенности. */
function isGreenOrCool(string $c): bool {
    $hsl = colorHsl($c);
    if ($hsl === null) {
        return false;
    }
    list($h, $s, $l) = $hsl;
    return $h >= 75 && $h <= 250 && $s >= 0.25 && $l > 0.08 && $l < 0.96;
}

/**
 * Только зелёный (без синих). Встроенные стили главной и окна проверки ещё
 * содержат синие Bootstrap — их перебивает core-mac.css (раздел «Остатки
 * синего»), а зелёный там писался готовым цветом и до слоя не доходил.
 */
function isGreen(string $c): bool {
    $hsl = colorHsl($c);
    return $hsl !== null && $hsl[0] >= 75 && $hsl[0] <= 170 && $hsl[1] >= 0.25 && $hsl[2] > 0.08 && $hsl[2] < 0.96;
}

/** Все цвета, записанные в тексте CSS (без комментариев и data:-картинок). */
function cssColors(string $css): array {
    $css = preg_replace('~/\*.*?\*/~s', '', $css);
    $css = preg_replace('~url\("data:[^"]*"\)~', 'url()', $css);
    preg_match_all('~#[0-9a-fA-F]{6}\b|#[0-9a-fA-F]{3}\b|rgba?\([^)]*\)~', $css, $m);
    return array_values(array_unique($m[0]));
}

/** Тело первого блока с точно таким селектором. */
function cssBlock(string $css, string $selector): string {
    $at = strpos($css, $selector . ' {');
    if ($at === false) {
        return '';
    }
    $open = strpos($css, '{', $at);
    $close = strpos($css, "\n}", $open);
    return substr($css, $open + 1, $close - $open - 1);
}

function tokenValue(string $block, string $name): ?string {
    return preg_match('~' . preg_quote($name, '~') . '\s*:\s*([^;]+);~', $block, $m) ? trim($m[1]) : null;
}

$macCss = (string)file_get_contents($ROOT . '/assets/css/core-mac.css');
$light  = cssBlock($macCss, 'html.mac-ui');
$dark   = cssBlock($macCss, 'html.mac-ui[data-bs-theme="dark"]');

echo "── Слой главной без зелёного и холодных\n";
check('блоки токенов светлой и тёмной темы на месте', $light !== '' && $dark !== '');
$green = array_values(array_filter(cssColors($macCss), 'isGreenOrCool'));
check('в core-mac.css нет зелёных и холодных цветов', $green === array(), implode(', ', $green));
foreach (array('green', 'mint', 'teal', 'cyan', 'blue') as $gone) {
    check("токена --st-{$gone} нет", strpos($macCss, "--st-{$gone}:") === false);
}

echo "── «Успех» на главной — графит, а не зелёный\n";
// Bootstrap и старые слои красят «успех» своими переменными; слой главной
// обязан переопределить их в ОБЕИХ темах, иначе зелёный вернётся в
// значках «хороших» статусов, кнопке «Восстановить», тостах, «+N».
foreach (array('light' => $light, 'dark' => $dark) as $theme => $block) {
    foreach (array('--success-500', '--success-600', '--success-700', '--bs-success', '--bs-success-text-emphasis') as $tok) {
        $v = tokenValue($block, $tok);
        check("{$theme}: {$tok} задан и не зелёный", $v !== null && !isGreenOrCool($v), (string)$v);
    }
    $rgb = tokenValue($block, '--bs-success-rgb');
    check("{$theme}: --bs-success-rgb задан и не зелёный", $rgb !== null && !isGreenOrCool('rgb(' . $rgb . ')'), (string)$rgb);
}

echo "── Места, которые пишут цвет мимо слоя\n";
$mainTpl = (string)file_get_contents($ROOT . '/templates/dashboard.php');
$tplGreen = array_values(array_filter(cssColors($mainTpl), 'isGreen'));
check('templates/dashboard.php: во встроенных стилях нет зелёного', $tplGreen === array(), implode(', ', $tplGreen));
$vldJs = (string)file_get_contents($ROOT . '/assets/js/modules/dashboard-validate.js');
$jsGreen = array_values(array_filter(cssColors($vldJs), 'isGreen'));
check('dashboard-validate.js: в разметке итога нет зелёного', $jsGreen === array(), implode(', ', $jsGreen));
// Заливка под графиком на карточке «Всего» писалась готовым синим
// (stop-color="#3b82f6") — линия и точка шли через --primary-500 и стали
// графитом, а заливка под ними осталась синей. Цвет берётся из currentColor.
$cardsTpl = (string)file_get_contents($ROOT . '/templates/partials/dashboard/stats-cards.php');
preg_match_all('~stop-color="([^"]*)"~', $cardsTpl, $stopM);
$stopBad = array_values(array_filter($stopM[1], function ($c) { return $c !== 'currentColor'; }));
check('stats-cards.php: заливка графика — currentColor, а не готовый цвет',
    $stopM[1] !== array() && $stopBad === array(), implode(', ', $stopBad));
$designCss = (string)file_get_contents($ROOT . '/assets/css/core-design-v2.css');
check('core-design-v2.css: у .sparkline задан color (иначе currentColor = чёрный)',
    preg_match('~\.sparkline\s*\{[^}]*\bcolor:\s*var\(--primary-500\)~', preg_replace('~/\*.*?\*/~s', '', $designCss)) === 1);

echo "── Значок «Кольцо» — сегменты в той же палитре\n";
require_once $ROOT . '/includes/SidebarModel.php';
$ringSvg = SidebarModel::brandMarkSvg('t') . (string)file_get_contents($ROOT . '/assets/favicon.svg');
preg_match_all('~stroke="(#[0-9a-fA-F]{6})"~', $ringSvg, $ringM);
$ringGreen = array_values(array_unique(array_filter($ringM[1], 'isGreenOrCool')));
check('в кольце (колонка, шапка, значок вкладки) нет зелёного и холодных', $ringM[1] !== array() && $ringGreen === array(), implode(', ', $ringGreen));

echo "── Галочки\n";
foreach (array('light' => $light, 'dark' => $dark) as $theme => $block) {
    $on   = tokenValue($block, '--mac-check-on');
    $tick = tokenValue($block, '--mac-check-tick');
    $off  = tokenValue($block, '--mac-check-bg');
    check("{$theme}: заданы заливка, фон и галочка", $on !== null && $tick !== null && $off !== null);
    if ($on !== null && $tick !== null) {
        // Цвет галочки — в обводке SVG: stroke='%23xxxxxx'
        $tickColor = preg_match("~stroke='%23([0-9a-fA-F]{3,6})'~", $tick, $m) ? '#' . $m[1] : '';
        $hOn = colorHsl($on); $hTick = colorHsl($tickColor);
        check("{$theme}: галочка контрастна заливке (разница светлоты ≥ 0,6)",
            $hOn !== null && $hTick !== null && abs($hOn[2] - $hTick[2]) >= 0.6,
            "заливка {$on}, галочка {$tickColor}");
    }
}
$noComments = preg_replace('~/\*.*?\*/~s', '', $macCss);
check('отмеченная при наведении остаётся залитой (правило :checked:hover со своей заливкой)',
    preg_match('~input\[type="checkbox"\]:checked:hover[^{]*\{[^}]*background-color:\s*var\(--mac-check-on-hover\)~', $noComments) === 1);
check('правило :checked:hover идёт после :hover неотмеченной (иначе наведение перекрасит отметку)',
    ($a = strpos($noComments, 'input[type="checkbox"]:hover')) !== false
    && ($b = strpos($noComments, 'input[type="checkbox"]:checked:hover')) !== false && $b > $a);
check('у отметки нет текстового «✓» поверх картинки (иначе две галочки)',
    preg_match('~input\[type="checkbox"\]:checked::after[^{]*\{[^}]*content:\s*none~', $noComments) === 1);

echo "\n";
if ($failures > 0) {
    echo "ПРОВАЛ: $failures (пройдено $passed)\n";
    exit(1);
}
echo "OK: $passed проверок\n";
exit(0);
