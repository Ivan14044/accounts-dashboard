<?php
/**
 * Окна главной, избранного и корзины — в том же материале, что и страница.
 *
 * Запуск:  php tests/test_mac_windows.php
 * Код выхода: 0 — всё ок, 1 — есть провал. Без сети, без БД.
 *
 * Зачем. 05.12.2026 владелец прислал снимок окна «Проверка на валидность» в
 * тёмной теме: плитка «Невалидные» — светло-розовая, «Пропущено» — почти
 * белая, блок действий — в красной рамке. «Это окно не оптимизировано, и ещё
 * очень много окон не оптимизировано. Нужно абсолютно всё сделать под наш
 * стиль». Перебор всех окон на стенде (12 окон главной, журнал, меню, быстрый
 * поиск, уведомления, окна корзины) показал, что слой главной (core-mac.css)
 * до окон почти не дошёл:
 *   1. Шапки с собственной заливкой (bg-success / bg-warning / bg-danger /
 *      bg-light). Дизайн-слой красит такие классы СВЕТЛЫМ, поэтому в тёмной
 *      теме шапка «Массового переноса» была кремовой, «Подтверждения
 *      удаления» в корзине — бледно-розовой, а заголовок на них не читался.
 *   2. Готовые цвета мимо палитры: розовые и серые плитки окна проверки,
 *      БЕЛОЕ окно быстрого поиска в тёмной теме (стили вписаны в скрипт),
 *      белая плашка «Обработка массового переноса» с синим таймером, синяя
 *      карточка по умолчанию.
 *   3. Яркие «опасно» и «внимание»: кнопка «Удалить» #dc2626 (насыщенность
 *      по OKLCH 0,215 — вдвое выше акцента, который владелец в тот же день
 *      просил приглушить), ярко-жёлтые предупреждения, розовый <code>.
 *   4. Главная кнопка окна была трёх цветов: акцент, белая (btn-success в
 *      тёмной теме) и жёлтая (btn-warning).
 *
 * Здесь — инварианты, которые ломаются незаметно: достаточно вернуть в
 * разметку bg-warning или вписать в скрипт #fff. Живой перебор окон в обеих
 * темах — в отчёте PR.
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

function src(string $rel): string {
    global $ROOT;
    $p = $ROOT . '/' . $rel;
    return is_file($p) ? (string)file_get_contents($p) : '';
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

/** Токен темы: чего нет в блоке тёмной темы, берётся из светлого. var(--x) раскрывается. */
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

/** #rrggbb → [r, g, b] в линейном свете, или null. */
function linRgb(string $c): ?array {
    if (!preg_match('~^#([0-9a-f]{6})$~i', trim($c), $m)) {
        return null;
    }
    $lin = array();
    foreach (array(0, 2, 4) as $i) {
        $v = hexdec(substr($m[1], $i, 2)) / 255;
        $lin[] = $v <= 0.04045 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4);
    }
    return $lin;
}

/** #rrggbb → [насыщенность (chroma), оттенок 0..360] по OKLCH, или null. */
function oklch(string $c): ?array {
    $lin = linRgb($c);
    if ($lin === null) {
        return null;
    }
    list($r, $g, $b) = $lin;
    $l = pow(0.4122214708 * $r + 0.5363325363 * $g + 0.0514459929 * $b, 1 / 3);
    $m = pow(0.2119034982 * $r + 0.6806995451 * $g + 0.1073969566 * $b, 1 / 3);
    $s = pow(0.0883024619 * $r + 0.2817188376 * $g + 0.6299787005 * $b, 1 / 3);
    $a  = 1.9779984951 * $l - 2.4285922050 * $m + 0.4505937099 * $s;
    $bb = 0.0259040371 * $l + 0.7827717662 * $m - 0.8086757660 * $s;
    $h = rad2deg(atan2($bb, $a));
    return array(sqrt($a * $a + $bb * $bb), $h < 0 ? $h + 360 : $h);
}

/** Контраст двух #rrggbb по WCAG 2.x, или null. */
function contrastRatio(string $a, string $b): ?float {
    $x = linRgb($a);
    $y = linRgb($b);
    if ($x === null || $y === null) {
        return null;
    }
    $lx = 0.2126 * $x[0] + 0.7152 * $x[1] + 0.0722 * $x[2];
    $ly = 0.2126 * $y[0] + 0.7152 * $y[1] + 0.0722 * $y[2];
    return (max($lx, $ly) + 0.05) / (min($lx, $ly) + 0.05);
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

/**
 * Готовые цвета, вписанные мимо палитры: всё, что осталось после вычитания
 * var(--токен, запасной-цвет). Запасной цвет внутри var() — не «мимо палитры»:
 * он срабатывает только там, где слоя главной нет.
 */
function literalColors(string $code): array {
    $code = preg_replace('~/\*.*?\*/~s', '', $code);
    $code = preg_replace('~(^|\s)//[^\n]*~', '$1', $code);   // строчные комментарии скриптов («#123» в примере)
    $code = preg_replace('~url\((["\']?)data:[^)]*\1\)~', 'url()', $code);
    for ($i = 0; $i < 4; $i++) {
        $code = preg_replace('~var\(\s*--[\w-]+\s*(?:,(?:[^()]|\([^()]*\))*)?\)~', 'VAR', $code);
    }
    preg_match_all('~#[0-9a-fA-F]{6}\b|#[0-9a-fA-F]{3}\b(?![\w-])|rgba?\([^)]*\)~', $code, $m);
    // rgba(var(--x-rgb), .15) — тоже палитра: после вычитания от неё остаётся rgba(VAR, …)
    return array_values(array_unique(array_filter($m[0], function ($c) { return strpos($c, 'VAR') === false; })));
}

$macCss = src('assets/css/core-mac.css');
$light  = cssBlock($macCss, 'html.mac-ui');
$dark   = cssBlock($macCss, 'html.mac-ui[data-bs-theme="dark"]');
$rules  = cssRules($macCss);

echo "── Шапки и главные кнопки окон\n";
$tpls = array_merge(
    array('templates/dashboard.php', 'templates/trash.php', 'templates/favorites.php'),
    array_map(function ($p) use ($ROOT) { return substr($p, strlen($ROOT) + 1); },
        glob($ROOT . '/templates/partials/dashboard/modals/*.php') ?: array())
);
check('шаблоны окон найдены', count($tpls) >= 6, (string)count($tpls));
$badHeaders = array();
$badFooterBtns = array();
foreach ($tpls as $t) {
    $html = src($t);
    if (preg_match_all('~class="([^"]*\bmodal-header\b[^"]*)"~', $html, $m)) {
        foreach ($m[1] as $cls) {
            if (preg_match('~\bbg-[a-z]+|\btext-white\b~', $cls)) {
                $badHeaders[] = "$t: $cls";
            }
        }
    }
    // Кнопки внутри .modal-footer: от открытия подвала до ближайшего </div>
    if (preg_match_all('~<div class="[^"]*\bmodal-footer\b[^"]*">(.*?)</div>~s', $html, $m)) {
        foreach ($m[1] as $footer) {
            if (preg_match_all('~class="([^"]*\bbtn-(success|warning)\b[^"]*)"~', $footer, $b)) {
                foreach ($b[1] as $cls) {
                    $badFooterBtns[] = "$t: $cls";
                }
            }
        }
    }
}
check('у шапок окон нет своей заливки (bg-*, text-white): в тёмной теме она светлая, заголовок не читается',
    $badHeaders === array(), implode(' | ', $badHeaders));
check('главная кнопка окна — одна на все окна (btn-primary), без btn-success и btn-warning в подвале',
    $badFooterBtns === array(), implode(' | ', $badFooterBtns));

echo "── Готовые цвета мимо палитры\n";
$main = src('templates/dashboard.php');
$vldStyle = preg_match('~id="validateAccountsModal"[^>]*>\s*<style>(.*?)</style>~s', $main, $m) ? $m[1] : '';
check('встроенные стили окна проверки найдены', $vldStyle !== '');
$vldLit = literalColors($vldStyle);
check('окно проверки: во встроенных стилях нет готовых цветов (плитки, полосы, шаги — через палитру)',
    $vldStyle !== '' && $vldLit === array(), implode(', ', $vldLit));
foreach (array(
    'assets/js/quick-search.js'                 => 'окно быстрого поиска',
    'assets/js/modules/cell-actions.js'         => 'окно «весь текст ячейки»',
    'assets/js/modules/dashboard-modals.js'     => 'плашка «Обработка массового переноса»',
    'assets/js/modules/dashboard-export.js'     => 'плашка хода выгрузки',
    'assets/js/modules/dashboard-validate.js'   => 'подпись соотношения в окне проверки',
) as $file => $what) {
    $js = src($file);
    $lit = literalColors($js);
    check("{$what}: в скрипте нет готовых цветов мимо палитры ({$file})",
        $js !== '' && $lit === array(), implode(', ', array_slice($lit, 0, 8)));
}
$blue = array();
foreach (array('assets/js/modules/custom-cards.js', 'assets/js/dashboard-init.js') as $file) {
    // Синий допустим только как «старое значение по умолчанию», которое заменяем при показе
    $js = preg_replace('~LEGACY_DEFAULT_CARD_COLOR\s*=\s*\'#3b82f6\'~', '', src($file));
    if (preg_match_all('~#3b82f6|59,\s*130,\s*246|#667eea~i', $js, $m)) {
        $blue[] = $file . ': ' . implode(', ', array_unique($m[0]));
    }
}
check('своя карточка и правка её названия — без синего и фиолетового по умолчанию',
    $blue === array(), implode(' | ', $blue));
check('цвет новой карточки задан в одном месте и он из палитры (акцент светлой темы)',
    (bool)preg_match('~DEFAULT_CARD_COLOR\s*=\s*\'#b35d27\'~', src('assets/js/modules/custom-cards.js'))
    && (bool)preg_match('~id="customCardColor"[^>]*value="#b35d27"~', $main));
check('в форме своей карточки цвет по умолчанию — не синий',
    strpos($main, 'id="customCardColor"') !== false
    && !preg_match('~id="customCardColor"[^>]*value="#3b82f6"|value="#3b82f6"[^>]*id="customCardColor"~i', $main));

echo "── «Опасно» и «внимание» — спокойные\n";
foreach (array('светлая' => $light, 'тёмная' => $dark) as $theme => $block) {
    $d    = themeToken('--mac-danger', $block, $light);
    $dh   = themeToken('--mac-danger-hover', $block, $light);
    $dink = themeToken('--mac-danger-ink', $block, $light);
    $win  = themeToken('--mac-win', $block, $light);
    $warn = themeToken('--mac-warn', $block, $light);
    $acc  = themeToken('--mac-accent', $block, $light);
    check("{$theme}: заданы «опасный» цвет, его наведение, надпись на нём, мягкая заливка и рамка",
        $d !== null && $dh !== null && $dink !== null
        && tokenValue($block, '--mac-danger-soft') !== null && tokenValue($block, '--mac-danger-line') !== null,
        "$d / $dh / $dink");
    check("{$theme}: задан лист окна (--mac-win) и затемнение под окном (--mac-backdrop)",
        $win !== null && tokenValue($block, '--mac-backdrop') !== null);
    foreach (array('«опасный»' => $d, '«опасный» при наведении' => $dh) as $what => $v) {
        $o = $v !== null ? oklch($v) : null;
        check("{$theme}: {$what} — красный, а не оранжевый акцент (оттенок по OKLCH 15–35°)",
            $o !== null && $o[1] >= 15 && $o[1] <= 35, $v . ($o ? ' → ' . round($o[1]) . '°' : ''));
        // Ниже 0,10 красный читается как пудра-статус; выше 0,15 — снова «бьёт по глазам»
        check("{$theme}: {$what} — спокойный, насыщенность по OKLCH 0,10–0,15 (был #dc2626 — 0,215)",
            $o !== null && $o[0] >= 0.10 && $o[0] <= 0.15, $v . ($o ? ' → ' . round($o[0], 3) : ''));
    }
    $oa = $acc !== null ? oklch($acc) : null;
    $od = $d !== null ? oklch($d) : null;
    check("{$theme}: «опасный» отличим от акцента (оттенки разнесены ≥ 15°)",
        $oa !== null && $od !== null && abs($oa[1] - $od[1]) >= 15,
        $oa && $od ? round($od[1]) . '° и ' . round($oa[1]) . '°' : '');
    foreach (array('«опасном»' => $d, '«опасном» при наведении' => $dh) as $where => $bg) {
        $cr = $bg !== null && $dink !== null ? contrastRatio($dink, $bg) : null;
        check("{$theme}: надпись на {$where} читается (≥ 4,5:1)", $cr !== null && $cr >= 4.5,
            $cr !== null ? round($cr, 2) . ':1' : "$dink на $bg");
    }
    $cr = $d !== null && $win !== null ? contrastRatio($d, $win) : null;
    check("{$theme}: «опасный» текст читается на листе окна (≥ 4,5:1)", $cr !== null && $cr >= 4.5,
        $cr !== null ? round($cr, 2) . ':1' : "$d на $win");
    $cr = $warn !== null && $win !== null ? contrastRatio($warn, $win) : null;
    check("{$theme}: цвет «внимание» задан и читается на листе окна (≥ 4,5:1)", $cr !== null && $cr >= 4.5,
        $cr !== null ? round($cr, 2) . ':1' : "$warn на $win");
    $ow = $warn !== null ? oklch($warn) : null;
    check("{$theme}: «внимание» — приглушённый янтарь (насыщенность ≤ 0,115, а не #f59e0b с 0,165)",
        $ow !== null && $ow[0] <= 0.115 && $ow[1] >= 60 && $ow[1] <= 95,
        $warn . ($ow ? ' → ' . round($ow[0], 3) . ', ' . round($ow[1]) . '°' : ''));
    // Старые слои и Bootstrap красят «опасно» и «внимание» этими переменными
    foreach (array('--danger-500', '--danger-600', '--danger-700', '--bs-danger', '--warning-500', '--warning-600', '--bs-warning') as $tok) {
        $v = tokenValue($block, $tok);
        if ($v !== null && preg_match('~^var\(~', $v)) {
            $v = themeToken($tok, $block, $light);
        }
        $o = $v !== null ? oklch($v) : null;
        check("{$theme}: {$tok} переопределён и не ярче 0,15", $o !== null && $o[0] <= 0.15,
            (string)$v . ($o ? ' → ' . round($o[0], 3) : ''));
    }
}

echo "── Материал окон\n";
check('лист окна — свой цвет --mac-win, а не цвет страницы',
    hasRule($rules, 'html.mac-ui .modal-content', '~background\s*:\s*var\(--mac-win\)~'));
check('затемнение под окном — тёплое, из палитры',
    hasRule($rules, 'html.mac-ui .modal-backdrop', '~background(-color)?\s*:\s*var\(--mac-backdrop\)~'));
check('шапка и подвал окна — без своих полос заливки',
    hasRule($rules, 'html.mac-ui .modal-header', '~background\s*:\s*transparent~')
    && hasRule($rules, 'html.mac-ui .modal-footer', '~background\s*:\s*transparent~'));
foreach (array(
    'html.mac-ui .offcanvas'            => 'боковая панель (журнал действий)',
    'html.mac-ui .dropdown-menu'        => 'выпадающее меню',
    'html.mac-ui .toast'                => 'уведомление',
    'html.mac-ui .status-picker-list'   => 'список выбора статуса',
) as $sel => $what) {
    check("{$what} — тот же лист, что и окно ({$sel})",
        hasRule($rules, $sel, '~background(-color)?\s*:\s*var\(--mac-win\)~'));
}
foreach (array(
    'assets/js/quick-search.js'             => 'окно быстрого поиска',
    'assets/js/modules/cell-actions.js'     => 'окно «весь текст ячейки»',
    'assets/js/modules/dashboard-modals.js' => 'плашка «Обработка массового переноса»',
    'assets/js/modules/dashboard-export.js' => 'плашка хода выгрузки',
) as $file => $what) {
    $js = src($file);
    check("{$what} — тот же лист и та же тень, что у окна ({$file})",
        strpos($js, 'var(--mac-win,') !== false && strpos($js, 'var(--mac-win-shadow,') !== false);
}
check('кнопка «Удалить» — спокойный «опасный» с надписью своего цвета',
    hasRule($rules, 'html.mac-ui .btn-danger', '~background\s*:\s*var\(--mac-danger\)[^;]*;.*color\s*:\s*var\(--mac-danger-ink\)~s'));
check('жёлтая и белая кнопки (btn-warning, btn-success) — тот же акцент, что главная',
    hasRule($rules, 'html.mac-ui .btn-warning', '~background\s*:\s*var\(--mac-accent\)~')
    && hasRule($rules, 'html.mac-ui .btn-success', '~background\s*:\s*var\(--mac-accent\)~'));
check('предупреждения — нейтральный лист, цвет только у значка',
    hasRule($rules, 'html.mac-ui .alert-warning', '~background\s*:\s*var\(--mac-fill-2\)~')
    && hasRule($rules, 'html.mac-ui .alert-warning', '~color\s*:\s*var\(--mac-ink\)~'));
check('тёмная тема: .text-danger и .text-warning перебиты (core-dark.css пишет их готовым цветом с !important)',
    hasRule($rules, 'html.mac-ui[data-bs-theme="dark"] .text-danger', '~color\s*:\s*var\(--mac-danger\)\s*!important~')
    && hasRule($rules, 'html.mac-ui[data-bs-theme="dark"] .text-warning', '~color\s*:\s*var\(--mac-warn\)\s*!important~'));
check('<code> — не розовый Bootstrap, а цвет текста на серой подложке',
    hasRule($rules, 'html.mac-ui code', '~color\s*:\s*var\(--mac-ink\)~'));
// Полоса хода. Дизайн-слой (core-theme.css) красит .bg-primary / .bg-success
// «не кнопок» почти белым с !important и силой в три класса, поэтому правило
// из двух классов проигрывало: полоса хода проверки была цвета подложки —
// в светлой теме почти белая на белом (замер на стенде 05.12.2026:
// rgb(244, 243, 241) на листе #fff). Нужен селектор сильнее трёх классов.
check('полоса хода залита акцентом правилом сильнее, чем .bg-primary:not(.btn):not(.btn-primary)',
    hasRule($rules, 'html.mac-ui .progress > .progress-bar[class]', '~background-color\s*:\s*var\(--mac-accent\)\s*!important~'));
// У окна проверки была тонкая полоса (10px): процент внутри неё не помещался
// и висел поверх. С 06.12.2026 полосы нет — ход показывает кольцо, процент в
// его центре, а в подписи — «сколько из скольких», без второго процента.
// Подробно кольцо стережёт tests/test_validate_motion_markup.php.
check('окно проверки: процент хода — в центре кольца, а не второй раз в подписи',
    strpos($main, 'id="vldRingPct"') !== false && strpos($main, 'id="vldProgressBar"') === false
    && substr_count(src('assets/js/modules/dashboard-validate.js'), "' · ' + pct + '%'") === 0);
// Хром красит выбранную строку <select multiple> системным синим, одну заливку
// игнорирует (стенд 05.12.2026: выбранные статусы в окне своей карточки были
// rgb(153, 200, 255)). С 06.12.2026 статусы там — галочки: системного списка
// с выбором Ctrl-щелчком больше нет, и синему взяться неоткуда.
$ccTpl = src('templates/dashboard.php');
check('окно своей карточки: статусы — галочки, а не список с Ctrl-щелчком',
    preg_match('~<select[^>]*id="customCardStatuses"~', $ccTpl) === 0
    && (bool)preg_match('~id="customCardStatuses".*?<input class="form-check-input" type="checkbox"~s', $ccTpl)
    && strpos($ccTpl, 'Ctrl/Cmd+Click') === false);
// Таблицы внутри окон (предпросмотр загружаемого файла, история в корзине).
// Bootstrap даёт ячейкам свой фон и рамки (холодный #212529 и #495057 в тёмной
// теме), а строке с ошибкой — готовый розовый #f8d7da: в тёмной теме светлый
// текст на нём не читался (стенд 05.12.2026, снимок предпросмотра).
check('таблица в окне — на листе окна, с линиями палитры',
    hasRule($rules, 'html.mac-ui .modal .table', '~--bs-table-bg\s*:\s*transparent~')
    && hasRule($rules, 'html.mac-ui .modal .table', '~--bs-table-border-color\s*:\s*var\(--mac-sep\)~'));
check('строка с ошибкой в таблице — спокойный «опасный» палитры, а не розовый Bootstrap',
    hasRule($rules, 'html.mac-ui .table-danger', '~--bs-table-bg\s*:\s*var\(--mac-danger-soft\)~')
    && hasRule($rules, 'html.mac-ui .table-danger', '~--bs-table-color\s*:\s*var\(--mac-ink\)~'));
check('предпросмотр файла: розовая строка и тёмный заголовок из core-plugins.css перебиты',
    hasRule($rules, 'html.mac-ui .csv-preview .table-danger', '~background-color\s*:\s*transparent~')
    && hasRule($rules, 'html.mac-ui .modal .csv-preview h6', '~color\s*:\s*var\(--mac-ink\)~'));
check('шапка таблицы в окне читается: свой цвет текста сильнее серого из core-theme.css',
    hasRule($rules, 'html.mac-ui .modal .table thead th', '~color\s*:\s*var\(--mac-ink-2\)\s*!important~'));
check('шапка таблицы .table-light — без светлой подложки и светлых линий Bootstrap',
    hasRule($rules, 'html.mac-ui .table-light', '~--bs-table-border-color\s*:\s*var\(--mac-sep\)~'));
// Плашки внутри окон, написанные в core-components.css готовым цветом для
// тёмной темы (#fbbf24, #fca5a5, rgba(245,158,11,…)): расчёт в окне смены
// статуса, вопрос «точно отменить?» в журнале, «не нашли» в «Найти по списку».
check('плашки «внимание» в окне смены статуса и в журнале — нейтральный лист',
    hasRule($rules, 'html.mac-ui .status-preview__alert.is-warning', '~background\s*:\s*var\(--mac-fill-2\)~')
    && hasRule($rules, 'html.mac-ui .action-journal__confirm', '~background\s*:\s*var\(--mac-fill-2\)~'));
check('плашка ошибки в окне смены статуса — спокойный «опасный» палитры',
    hasRule($rules, 'html.mac-ui .status-preview__alert.is-error', '~background\s*:\s*var\(--mac-danger-soft\)~'));
check('«Найти по списку»: «не нашли» и предупреждения — цвета палитры',
    hasRule($rules, 'html.mac-ui .find-list__group.is-danger .find-list__group-title', '~color\s*:\s*var\(--mac-danger\)~')
    && hasRule($rules, 'html.mac-ui .find-list__group.is-warning .find-list__group-title', '~color\s*:\s*var\(--mac-warn\)~'));
// Корзина, тёмная тема: во встроенных стилях страницы остались готовые яркие
// цвета — предупреждение о безвозвратном удалении (#fcd34d на янтарной
// подложке) и срок хранения в строках (#fbbf24, #f87171).
check('корзина: предупреждение и срок хранения в тёмной теме — цвета палитры',
    hasRule($rules, 'html.mac-ui[data-bs-theme="dark"] .trash-warning', '~color\s*:\s*var\(--warning-700\)~')
    && hasRule($rules, 'html.mac-ui[data-bs-theme="dark"] .age-soon', '~color\s*:\s*var\(--mac-warn\)~')
    && hasRule($rules, 'html.mac-ui[data-bs-theme="dark"] .age-overdue', '~color\s*:\s*var\(--mac-danger\)~'));
check('размытие под окном выключается при «уменьшить прозрачность»',
    (bool)preg_match('~@media \(prefers-reduced-transparency: reduce\)\s*\{.*?\.modal-backdrop[^{]*\{[^}]*backdrop-filter\s*:\s*none~s',
        preg_replace('~/\*.*?\*/~s', '', $macCss)));

// Страница аккаунта (view.php, с 06.12.2026 в том же материале): её
// уведомление собирает account-view.js. Раньше это была зелёная или красная
// плашка Bootstrap с белым текстом — теперь тот же лист, что уведомления
// главной (раздел 9.11), цвет только у значка.
echo "── Страница аккаунта: уведомление\n";
$avJs  = src('assets/js/account-view.js');
$avCss = src('assets/css/account-view.css');
check('уведомление страницы аккаунта — лист окна, а не цветная плашка Bootstrap',
    strpos($avJs, "'toast av-toast ") !== false
    && !preg_match('~\b(bg-success|bg-danger|text-white|btn-close-white)\b~', $avJs));
check('значок уведомления об ошибке — «опасный» палитры',
    (bool)preg_match('~\.av-toast--error \.av-toast-icon\s*\{[^}]*color\s*:\s*var\(--mac-danger\)~', $avCss));

echo "\n" . ($failures === 0 ? "ВСЁ ОК" : "ПРОВАЛОВ: $failures") . " (пройдено: $passed)\n";
exit($failures === 0 ? 0 : 1);
