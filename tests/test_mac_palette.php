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
 *      главной теперь графит (с 05.12.2026 главная кнопка — оранжевый
 *      акцент, см. п. 3), а обои и
 *      статусы тёплые. Проверяем все цвета, записанные в core-mac.css, и
 *      цвета в тех частях главной, что пишут цвет мимо слоя.
 *   2. «При наведении на чекбоксы они становятся белыми, моргают». В светлой
 *      теме правило наведения (core-base) шло ПОСЛЕ правила «отмечено» с той
 *      же силой и заливало отмеченную галочку почти белым — с белой же
 *      галочкой, то есть отметка пропадала под курсором. В тёмной ещё хуже:
 *      «отмечено» было почти белым квадратом с белой галочкой всегда.
 *      Слой главной задаёт свои цвета: отмеченная остаётся залитой и при
 *      наведении, а галочка контрастна заливке в обеих темах.
 *   3. «Чтобы переключатели сочетались с каким-то оранжевым» (тот же день).
 *      Всё, что «включено» или «главное» — галочки, тумблеры быстрых
 *      фильтров, главная кнопка, текущая страница, выбранные строки,
 *      счётчики выбора, кольцо фокуса — красится одним акцентом. Оттенок
 *      взят у тёплого свечения обоев (≈ 27°): в тёмной теме яркий #ff9a42 с
 *      тёмной надписью (белая на нём — 2,1:1, не читается), в светлой —
 *      глубже, #b9570d, с белой (4,7:1). Заодно здесь стерегутся две старые
 *      поломки тёмной темы: номер текущей страницы был невидим (белым по
 *      почти белому), а залипающие ячейки выбранной строки были
 *      полупрозрачными, и при прокрутке вбок сквозь них просвечивал текст.
 *   4. «Очень сильно пёстрый, бьёт по глазам — не настолько насыщенный»
 *      (тот же день, после выкладки п. 3). Акцент приглушён: насыщенность
 *      по OKLCH (chroma — «сколько в цвете краски», без поправки на
 *      светлоту, в отличие от HSL) с 0,156/0,147 до ~0,09–0,11. Оттенок и
 *      читаемость надписей прежние. Стережём коридор: ниже 0,07 оранжевый
 *      превращается в бежевый и сливается со статусом «песочный», выше
 *      0,115 — снова «кислотный».
 *   5. «Хотелось бы немного более ярко насыщенными» (06.12.2026, после
 *      недели с «терракотой»). Насыщенность поднята до ~0,13 — посередине
 *      между п. 3 и п. 4; надписи читаются так же. Коридор сдвинут:
 *      0,115–0,14. Ниже — снова «терракота», от которой владелец ушёл;
 *      выше 0,14 — уже первый вариант, который «бьёт по глазам».
 *
 * Живой замер на стенде — в отчёте PR; здесь — инварианты, которые ломаются
 * незаметно для глаза в одной из тем.
 */

set_error_handler(static function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

// TEST_ROOT — чтобы прогнать тот же тест по старому дереву и увидеть его красным.
$ROOT = getenv('TEST_ROOT') ? rtrim((string)getenv('TEST_ROOT'), '/') : dirname(__DIR__);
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

/**
 * Насыщенность цвета по OKLCH (chroma, 0..~0,37) или null.
 * Понимает только #rrggbb — акцент записан именно так.
 * Почему не HSL: у HSL «насыщенность» тёмного и светлого цвета несравнима
 * (у прежнего светлого акцента #a65f36 по HSL 51 %, у тёмного #d4976b —
 * 55 %, а по OKLCH наоборот: 0,108 и 0,094). OKLCH меряет количество краски одинаково
 * на любой светлоте. Формулы — Björn Ottosson,
 * «A perceptual color space for image processing» (2020).
 */
function oklchChroma(string $c): ?float {
    if (!preg_match('~^#([0-9a-f]{6})$~i', trim($c), $m)) {
        return null;
    }
    $lin = array();
    foreach (array(0, 2, 4) as $i) {
        $v = hexdec(substr($m[1], $i, 2)) / 255;
        $lin[] = $v <= 0.04045 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4);
    }
    list($r, $g, $b) = $lin;
    $l = pow(0.4122214708 * $r + 0.5363325363 * $g + 0.0514459929 * $b, 1 / 3);
    $mm = pow(0.2119034982 * $r + 0.6806995451 * $g + 0.1073969566 * $b, 1 / 3);
    $s = pow(0.0883024619 * $r + 0.2817188376 * $g + 0.6299787005 * $b, 1 / 3);
    $a  = 1.9779984951 * $l - 2.4285922050 * $mm + 0.4505937099 * $s;
    $bb = 0.0259040371 * $l + 0.7827717662 * $mm - 0.8086757660 * $s;
    return sqrt($a * $a + $bb * $bb);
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

/**
 * Токен темы с подстановкой var(--x). Тёмная тема — тот же <html>, поэтому
 * чего нет в её блоке, она берёт из светлого ($base).
 */
function themeToken(string $name, string $block, string $base): ?string {
    for ($hop = 0; $hop < 6; $hop++) {
        $v = tokenValue($block, $name);
        if ($v === null) {
            $v = tokenValue($base, $name);
        }
        if ($v === null) {
            return null;
        }
        if (preg_match('~^var\(\s*(--[\w-]+)\s*\)$~', $v, $m)) {
            $name = $m[1];
            continue;
        }
        return $v;
    }
    return null;
}

/** Контраст двух непрозрачных цветов по WCAG 2.x (1…21) или null. */
function contrastRatio(string $a, string $b): ?float {
    $lum = function (string $c): ?float {
        $c = strtolower(trim($c));
        if (preg_match('~^#([0-9a-f]{3})$~', $c, $m)) {
            $c = '#' . $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2];
        }
        if (preg_match('~^#([0-9a-f]{6})$~', $c, $m)) {
            $rgb = array(hexdec(substr($m[1], 0, 2)), hexdec(substr($m[1], 2, 2)), hexdec(substr($m[1], 4, 2)));
        } elseif (preg_match('~^rgb\(\s*([\d.]+)[\s,]+([\d.]+)[\s,]+([\d.]+)\s*\)$~', $c, $m)) {
            $rgb = array((float)$m[1], (float)$m[2], (float)$m[3]);
        } else {
            return null;
        }
        $lin = array();
        foreach ($rgb as $v) {
            $v /= 255;
            $lin[] = $v <= 0.04045 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4);
        }
        return 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
    };
    $x = $lum($a);
    $y = $lum($b);
    if ($x === null || $y === null) {
        return null;
    }
    return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
}

/** Все правила CSS: [селектор, тело]. Вложенные в @media тоже. */
function cssRules(string $css): array {
    $css = preg_replace('~/\*.*?\*/~s', '', $css);
    preg_match_all('~([^{}]+)\{([^{}]*)\}~', $css, $m, PREG_SET_ORDER);
    $out = array();
    foreach ($m as $r) {
        $out[] = array(trim(preg_replace('~\s+~', ' ', $r[1])), $r[2]);
    }
    return $out;
}

/** Есть ли правило, где среди селекторов есть $selector, а тело совпадает с $bodyRe. */
function hasRule(array $rules, string $selector, string $bodyRe): bool {
    foreach ($rules as $r) {
        $sels = array_map('trim', explode(',', $r[0]));
        if (in_array($selector, $sels, true) && preg_match($bodyRe, $r[1]) === 1) {
            return true;
        }
    }
    return false;
}

$macCss = (string)file_get_contents($ROOT . '/assets/css/core-mac.css');
$light  = cssBlock($macCss, 'html.mac-ui');
$dark   = cssBlock($macCss, 'html.mac-ui[data-bs-theme="dark"]');

echo "── Слой главной без зелёного и холодных\n";
check('блоки токенов светлой и тёмной темы на месте', $light !== '' && $dark !== '');
// Единственное исключение — токены «валидного» --mac-ok* (просьба владельца
// 06.12.2026: зелёная галочка у «Валидных» в окне проверки). Их объявления
// вырезаем перед проверкой, а ниже отдельно стережём, что зелёный живёт
// только в них и читается в обеих темах.
$macNoOk = preg_replace('~--mac-ok(?:-[a-z]+)?\s*:[^;]*;~', '', $macCss);
$green = array_values(array_filter(cssColors($macNoOk), 'isGreenOrCool'));
check('в core-mac.css нет зелёных и холодных цветов (кроме токенов --mac-ok*)', $green === array(), implode(', ', $green));
foreach (array('green', 'mint', 'teal', 'cyan', 'blue') as $gone) {
    check("токена --st-{$gone} нет", strpos($macCss, "--st-{$gone}:") === false);
}

echo "── «Валидный» — зелёный только в токенах --mac-ok*\n";
foreach (array('light' => $light, 'dark' => $dark) as $theme => $block) {
    $ok   = tokenValue($block, '--mac-ok');
    $surf = themeToken('--mac-surface', $block, $light);
    check("{$theme}: --mac-ok задан и зелёный", $ok !== null && isGreen($ok), (string)$ok);
    check("{$theme}: заданы --mac-ok-soft и --mac-ok-glow",
        tokenValue($block, '--mac-ok-soft') !== null && tokenValue($block, '--mac-ok-glow') !== null);
    $cr = $ok === null ? null : contrastRatio($ok, (string)$surf);
    check("{$theme}: число «Валидные» читается на листе (≥ 4,5:1)", $cr !== null && $cr >= 4.5,
        "{$ok} на {$surf}: " . ($cr === null ? '?' : round($cr, 2)));
}
// Зелёный по-прежнему не расползается: «валидный» цвет берут только части
// окна проверки (галочки, итог, искры, полоса доли).
preg_match_all('~var\(--mac-ok[^)]*\)~', $macNoOk, $okUse);
check('в core-mac.css токены --mac-ok* нигде не используются (только объявлены)', $okUse[0] === array(), implode(', ', $okUse[0]));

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

// Страницы без колонки (вход, страница аккаунта, история, журналы, дубли,
// связки) с 06.12.2026 в том же материале. Их файлы оформления обязаны быть
// без зелёного и холодных; полная проверка (плюс розовый и фиолетовый,
// порядок слоёв, встроенные стили только токенами) — tests/test_solo_pages.php.
echo "── Страницы без колонки: без зелёного и холодных\n";
foreach (array(
    'assets/css/solo-pages.css', 'assets/css/account-view.css', 'login.php', 'view.php', 'history.php',
    'admin_logs.php', 'admin_duplicates.php', 'bundles.php', 'log.php', 'export_logs.php',
) as $soloRel) {
    $soloText  = is_file($ROOT . '/' . $soloRel) ? (string)file_get_contents($ROOT . '/' . $soloRel) : '';
    $soloGreen = array_values(array_filter(cssColors($soloText), 'isGreenOrCool'));
    check("$soloRel: нет зелёных и холодных цветов", $soloText !== '' && $soloGreen === array(),
        $soloText === '' ? 'файл не найден' : implode(', ', $soloGreen));
}

echo "── Значок «Кольцо» — сегменты в той же палитре\n";
require_once $ROOT . '/includes/SidebarModel.php';
$ringSvg = SidebarModel::brandMarkSvg('t') . (string)file_get_contents($ROOT . '/assets/favicon.svg');
preg_match_all('~stroke="(#[0-9a-fA-F]{6})"~', $ringSvg, $ringM);
$ringGreen = array_values(array_unique(array_filter($ringM[1], 'isGreenOrCool')));
check('в кольце (колонка, шапка, значок вкладки) нет зелёного и холодных', $ringM[1] !== array() && $ringGreen === array(), implode(', ', $ringGreen));

echo "── Галочки\n";
foreach (array('light' => $light, 'dark' => $dark) as $theme => $block) {
    $on   = themeToken('--mac-check-on', $block, $light);
    $tick = themeToken('--mac-check-tick', $block, $light);
    $off  = themeToken('--mac-check-bg', $block, $light);
    check("{$theme}: заданы заливка, фон и галочка", $on !== null && $tick !== null && $off !== null);
    if ($on !== null && $tick !== null) {
        // Цвет галочки — в обводке SVG: stroke='%23xxxxxx'. Порог 3:1 — норма
        // WCAG для значков и элементов управления (галочка — значок, не текст).
        $tickColor = preg_match("~stroke='%23([0-9a-fA-F]{3,6})'~", $tick, $m) ? '#' . $m[1] : '';
        $cr = contrastRatio($on, $tickColor);
        check("{$theme}: галочка контрастна заливке (≥ 3:1)",
            $cr !== null && $cr >= 3.0,
            "заливка {$on}, галочка {$tickColor}, контраст " . ($cr === null ? '?' : round($cr, 2)));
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

echo "── Оранжевый акцент: цвета\n";
foreach (array('light' => $light, 'dark' => $dark) as $theme => $block) {
    $acc  = themeToken('--mac-accent', $block, $light);
    $hov  = themeToken('--mac-accent-hover', $block, $light);
    $ink  = themeToken('--mac-accent-ink', $block, $light);
    $surf = themeToken('--mac-surface', $block, $light);
    check("{$theme}: заданы акцент, его наведение и цвет надписи на нём",
        $acc !== null && $hov !== null && $ink !== null,
        "акцент {$acc}, наведение {$hov}, надпись {$ink}");
    if ($acc === null || $hov === null || $ink === null) {
        continue;
    }
    $hsl = colorHsl($acc);
    check("{$theme}: акцент — оранжевый, в тон тёплому свечению обоев (оттенок 18–36°)",
        $hsl !== null && $hsl[0] >= 18 && $hsl[0] <= 36,
        $hsl === null ? $acc : sprintf('%s: оттенок %.1f°', $acc, $hsl[0]));
    // П. 4–5 шапки: акцент и его наведение — насыщенные («чуть ярче»), но
    // не «кислотные», как первый вариант.
    foreach (array('акцент' => $acc, 'наведение' => $hov) as $what => $col) {
        $chroma = oklchChroma($col);
        check("{$theme}: {$what} — насыщенность по OKLCH 0,115–0,14",
            $chroma !== null && $chroma >= 0.115 && $chroma <= 0.14,
            $chroma === null ? $col : sprintf('%s: %.3f', $col, $chroma));
    }
    foreach (array('акценте' => $acc, 'наведении' => $hov) as $where => $fill) {
        $cr = contrastRatio($ink, $fill);
        check("{$theme}: надпись на {$where} читается (≥ 4,5:1)", $cr !== null && $cr >= 4.5,
            "{$ink} на {$fill}: " . ($cr === null ? '?' : round($cr, 2)));
    }
    $cr = contrastRatio($acc, (string)$surf);
    check("{$theme}: включённое отличимо от листа (акцент на листе ≥ 3:1)", $cr !== null && $cr >= 3.0,
        "{$acc} на {$surf}: " . ($cr === null ? '?' : round($cr, 2)));
    // Галочки и кружки выбора — тот же акцент, а не графит/белый.
    check("{$theme}: отмеченная галочка залита акцентом",
        themeToken('--mac-check-on', $block, $light) === $acc
        && themeToken('--mac-check-on-hover', $block, $light) === $hov
        && themeToken('--mac-check-dot', $block, $light) === $ink);
    // Кольцо фокуса — полупрозрачный акцент (те же три числа).
    $rgb = colorHsl($acc) !== null && preg_match('~^#([0-9a-f]{6})$~i', $acc, $hm)
        ? hexdec(substr($hm[1], 0, 2)) . ', ' . hexdec(substr($hm[1], 2, 2)) . ', ' . hexdec(substr($hm[1], 4, 2))
        : '';
    $focus = (string)themeToken('--shadow-focus', $block, $light);
    check("{$theme}: кольцо фокуса — цвета акцента", $rgb !== '' && strpos($focus, "rgba({$rgb},") !== false, $focus);
    // Выбранная строка — сплошной цвет (смесь акцента с листом), без
    // прозрачности: залипающие ячейки обязаны закрывать текст под собой.
    $sel = (string)tokenValue($block, '--mac-row-sel');
    check("{$theme}: цвет выбранной строки непрозрачный (смесь акцента с листом)",
        preg_match('~^color-mix\(in srgb,\s*var\(--mac-accent\)\s+\d+%,\s*var\(--mac-surface\)\)$~', $sel) === 1, $sel);
}

echo "── Оранжевый акцент: где он стоит\n";
$rules = cssRules($macCss);
check('тумблер быстрого фильтра во включённом виде — акцент',
    hasRule($rules, 'html.mac-ui .toggle-switch input:checked + .toggle-switch-slider', '~background(-color)?:\s*var\(--mac-accent\)~'));
check('ореол тумблера при наведении — акцент, а не зелёный из core-plugins.css',
    hasRule($rules, 'html.mac-ui .toggle-switch-slider:hover', '~box-shadow:[^;]*var\(--mac-accent-soft\)~'));
check('включённая плашка фильтра — мягкий акцент с рамкой акцента (обе темы)',
    hasRule($rules, 'html.mac-ui .toggle-switch-wrapper.active', '~var\(--mac-accent-soft\)[\s\S]*var\(--mac-accent-line\)~')
    && hasRule($rules, 'html.mac-ui[data-bs-theme="dark"] .toggle-switch-wrapper.active', '~var\(--mac-accent-soft\)~'));
$grayActive = false;
foreach ($rules as $r) {
    if (preg_match('~\.toggle-switch-wrapper\.active\s*(,|$)~', $r[0]) && strpos($r[1], '--mac-fill-2') !== false) {
        $grayActive = true;
    }
}
check('старого серого «включено» у плашки фильтра не осталось', !$grayActive);
check('главная кнопка — акцент с надписью цвета --mac-accent-ink (обе темы)',
    hasRule($rules, 'html.mac-ui .btn-primary', '~background:\s*var\(--mac-accent\)\s*!important[\s\S]*color:\s*var\(--mac-accent-ink\)\s*!important~')
    && hasRule($rules, 'html.mac-ui .toolbar .btn-primary', '~var\(--mac-accent\)~'));
check('у главной кнопки в тёмной теме не осталось белой заливки #f2f2f4',
    !hasRule($rules, 'html.mac-ui[data-bs-theme="dark"] .btn-primary', '~#f2f2f4~'));
check('текущая страница внизу таблицы — акцент с тёмной/белой надписью (в тёмной теме номер был невидим)',
    hasRule($rules, 'html.mac-ui .page-item.active .page-link', '~background:\s*var\(--mac-accent\)\s*!important[\s\S]*color:\s*var\(--mac-accent-ink\)\s*!important~'));
check('счётчик включённых фильтров — акцент',
    hasRule($rules, 'html.mac-ui .filters-modern-badge', '~background:\s*var\(--mac-accent\)~'));
check('«таблетка» выбранных строк над таблицей — акцент',
    hasRule($rules, 'html.mac-ui .toolbar-row--selection .toolbar-selected', '~background:\s*var\(--mac-accent\)[\s\S]*color:\s*var\(--mac-accent-ink\)~'));
check('выбранная строка и её залипающие ячейки — один непрозрачный цвет',
    hasRule($rules, 'html.mac-ui .ac-table tr.row-selected td.ac-cell--checkbox', '~background(-color)?:\s*var\(--mac-row-sel\)\s*!important~')
    && hasRule($rules, 'html.mac-ui .ac-table tr.row-selected td.ac-cell--actions', '~background(-color)?:\s*var\(--mac-row-sel\)\s*!important~'));
check('на телефоне залипающая галочка выбранной строки тоже непрозрачна (core-touch.css там сильнее)',
    hasRule($rules, 'html.mac-ui #accountsTable tr.row-selected td.ac-cell--checkbox', '~var\(--mac-row-sel\)\s*!important~'));
check('панель кнопок ячейки в выбранной строке — того же цвета, что строка',
    hasRule($rules, 'html.mac-ui .ac-table tbody tr.row-selected', '~--cha-bg:\s*var\(--mac-row-sel\)~'));
$translucentSticky = false;
foreach ($rules as $r) {
    if (strpos($r[0], 'row-selected') !== false && strpos($r[0], 'ac-cell--') !== false && strpos($r[1], 'var(--bg-active)') !== false) {
        $translucentSticky = true;
    }
}
check('полупрозрачного фона (--bg-active) у залипающих ячеек выбранной строки нет', !$translucentSticky);
check('стандартные элементы браузера (ползунки, полосы) тоже в акценте: accent-color',
    preg_match('~html\.mac-ui\s*\{[^}]*accent-color:\s*var\(--mac-accent\)~', $noComments) === 1);

echo "\n";
if ($failures > 0) {
    echo "ПРОВАЛ: $failures (пройдено $passed)\n";
    exit(1);
}
echo "OK: $passed проверок\n";
exit(0);
