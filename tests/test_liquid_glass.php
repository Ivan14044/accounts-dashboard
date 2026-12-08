<?php
/**
 * Тест: «жидкое стекло» во всех всплывающих окнах главной (с 08.12.2026).
 *
 * Владелец: «чтобы каждый элемент был с эффектом жидкого стекла… формы
 * всплывающие — добавить аккаунт, переносы, проверка на валидность, папки…
 * максимально премиум, дорого, стильно, с анимациями». Снимки стенда до
 * правки: лист окна в тёмной теме — ровный тёмно-серый, стекла не видно.
 * Причины, найденные по computed-стилям и снимкам:
 *   1. Затемнение под окном (0,56 в тёмной, 0,34 в светлой) гасило страницу
 *      почти до чёрного — стеклу нечего было показывать.
 *   2. Поля и кнопки внутри окна — сплошные (#141416, #2c2c2e): лист
 *      покрыт непрозрачными плашками, стекло видно только в щелях.
 *   3. Меню, список выбора статуса, меню папок, уведомления — сплошной
 *      лист (--mac-win), а окна — стекло: материал разный.
 *   4. На телефоне (шторка снизу) стекла не было вовсе.
 *
 * Что держит этот файл:
 *   — затемнение светлее, но окно всё ещё отделено от страницы;
 *   — у всех всплывающих поверхностей один материал (--mac-win-blur) с
 *     обоими префиксами, и каждая выключается настройкой «меньше
 *     прозрачности»;
 *   — поля и кнопки окон — полупрозрачные (стеклянные), а не сплошные;
 *     поле красится background-color, а не сокращённым background —
 *     иначе пропадает стрелка у выпадающих списков (CLAUDE.md);
 *   — блик главной кнопки — background-image: цвет акцента не трогается;
 *   — появление меню анимирует scale/translate, а НЕ transform: Popper
 *     ставит меню на место инлайновым transform, и анимация transform
 *     уводила бы меню в угол на время появления;
 *   — на телефоне стекло шторки на ::after: ::before там — «ручка»;
 *     .modal не гаснет прозрачностью (предок с opacity < 1 отрезает
 *     размытие), а Bootstrap ждёт выезд шторки до конца.
 *
 * Как выглядит и читается — проверяется на стенде (снимки, контраст по
 * пикселям); здесь — то, что держит это в коде.
 *
 * Запуск:  php tests/test_liquid_glass.php
 * Код выхода: 0 — прошло, 1 — есть падения.
 */

set_error_handler(static function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

$ROOT = dirname(__DIR__);
$failures = 0;
$passed   = 0;

function check($name, $ok, $detail = '')
{
    global $failures, $passed;
    if ($ok) {
        $passed++;
        echo "  ✓ $name\n";
    } else {
        $failures++;
        echo "  ✗ $name" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

/** Разбить список селекторов по запятым верхнего уровня (не внутри :is()). */
function split_selectors($head)
{
    $out = array();
    $depth = 0;
    $cur = '';
    $len = strlen($head);
    for ($i = 0; $i < $len; $i++) {
        $ch = $head[$i];
        if ($ch === '(') { $depth++; }
        if ($ch === ')') { $depth--; }
        if ($ch === ',' && $depth === 0) {
            $out[] = trim($cur);
            $cur = '';
            continue;
        }
        $cur .= $ch;
    }
    if (trim($cur) !== '') { $out[] = trim($cur); }
    return $out;
}

/**
 * CSS → плоский список правил с условием @media (вложенные склеены
 * « and »). Тела @keyframes собираются отдельно: имя → текст.
 */
function css_parse($css, &$keyframes)
{
    $css = (string)preg_replace('~/\*.*?\*/~s', '', $css);
    $rules = array();
    $keyframes = array();
    $stack = array();
    $buf = '';
    $len = strlen($css);
    for ($i = 0; $i < $len; $i++) {
        $ch = $css[$i];
        if ($ch === '{') {
            $head = trim($buf);
            $buf = '';
            if ($head !== '' && $head[0] === '@') {
                if (preg_match('~^@media\s+(.*)$~is', $head, $m)) {
                    $stack[] = array('media', trim($m[1]));
                    continue;
                }
                if (preg_match('~^@(-webkit-)?keyframes\s+([\w-]+)~i', $head, $m) || preg_match('~^@font-face|^@property~i', $head)) {
                    $start = $i + 1;
                    $depth = 1;
                    for ($i++; $i < $len && $depth > 0; $i++) {
                        if ($css[$i] === '{') { $depth++; }
                        elseif ($css[$i] === '}') { $depth--; }
                    }
                    $i--;
                    if (!empty($m[2])) { $keyframes[$m[2]] = substr($css, $start, $i - $start); }
                    continue;
                }
                $stack[] = array('other', '');
                continue;
            }
            $end = strpos($css, '}', $i);
            if ($end === false) { break; }
            $body = substr($css, $i + 1, $end - $i - 1);
            $i = $end;
            $decl = array();
            foreach (explode(';', $body) as $d) {
                $p = strpos($d, ':');
                if ($p === false) { continue; }
                $decl[strtolower(trim(substr($d, 0, $p)))] = trim(substr($d, $p + 1));
            }
            $media = array();
            foreach ($stack as $s) {
                if ($s[0] === 'media') { $media[] = $s[1]; }
            }
            $rules[] = array('media' => implode(' and ', $media), 'selectors' => split_selectors($head), 'decl' => $decl);
        } elseif ($ch === '}') {
            array_pop($stack);
            $buf = '';
        } else {
            $buf .= $ch;
        }
    }
    return $rules;
}

/** Правила, где среди селекторов есть ровно такой (без учёта пробелов). */
function rules_for(array $rules, $selector)
{
    $want = preg_replace('~\s+~', ' ', $selector);
    $out = array();
    foreach ($rules as $r) {
        foreach ($r['selectors'] as $s) {
            if (preg_replace('~\s+~', ' ', $s) === $want) { $out[] = $r; break; }
        }
    }
    return $out;
}

function cssBlock($css, $selector)
{
    $at = strpos($css, $selector . ' {');
    if ($at === false) { return ''; }
    $open = strpos($css, '{', $at);
    $close = strpos($css, "\n}", $open);
    return substr($css, $open + 1, $close - $open - 1);
}

function tokenValue($block, $name)
{
    return preg_match('~' . preg_quote($name, '~') . '\s*:\s*([^;]+);~', $block, $m) ? trim($m[1]) : null;
}

/** Альфа rgba(…) или null. */
function alphaOf($v)
{
    return preg_match('~rgba\(\s*[\d.]+\s*,\s*[\d.]+\s*,\s*[\d.]+\s*,\s*([\d.]+)\s*\)~', (string)$v, $m) ? (float)$m[1] : null;
}

$css = (string)file_get_contents($ROOT . '/assets/css/core-mac.css');
$kf = array();
$rules = css_parse($css, $kf);
$light = cssBlock($css, 'html.mac-ui');
$dark  = cssBlock($css, 'html.mac-ui[data-bs-theme="dark"]');

echo "── Материал: токены в обеих темах\n";
foreach (array('светлая' => $light, 'тёмная' => $dark) as $theme => $block) {
    foreach (array('--mac-win-blur', '--mac-backdrop-blur', '--mac-win-lens', '--mac-win-glow', '--mac-pop-glass',
                   '--mac-field', '--mac-field-line', '--mac-field-in', '--mac-btn-glass', '--mac-btn-glass-hover',
                   '--mac-btn-line', '--mac-btn-in', '--mac-gloss', '--mac-gloss-in', '--mac-chip-hi') as $tok) {
        $v = tokenValue($block, $tok);
        if ($v === null && $theme === 'тёмная' && in_array($tok, array('--mac-win-blur'), true)) {
            $v = tokenValue($light, $tok);   // размытие одно на обе темы
        }
        check("{$theme}: задан {$tok}", $v !== null);
    }
}

echo "── Затемнение под окном: стеклу есть что показать, но окно отделено\n";
$bl = alphaOf(tokenValue($light, '--mac-backdrop'));
$bd = alphaOf(tokenValue($dark, '--mac-backdrop'));
check('светлая: затемнение 0,14–0,24 (было 0,34 — страница гасла)', $bl !== null && $bl >= 0.14 && $bl <= 0.24, (string)$bl);
check('тёмная: затемнение 0,28–0,42 (было 0,56 — почти чёрный фон)', $bd !== null && $bd >= 0.28 && $bd <= 0.42, (string)$bd);
foreach (array('html.mac-ui .modal-backdrop', 'html.mac-ui .offcanvas-backdrop') as $sel) {
    $ok = false;
    foreach (rules_for($rules, $sel) as $r) {
        if (isset($r['decl']['backdrop-filter'], $r['decl']['-webkit-backdrop-filter'])
            && strpos($r['decl']['backdrop-filter'], '--mac-backdrop-blur') !== false) { $ok = true; }
    }
    check("{$sel}: страница под окном размыта общим --mac-backdrop-blur (оба префикса)", $ok);
}
$ok = false;
foreach (rules_for($rules, 'html.mac-ui .app-dialog::backdrop') as $r) {
    if (isset($r['decl']['backdrop-filter']) && strpos($r['decl']['backdrop-filter'], '--mac-backdrop-blur') !== false) { $ok = true; }
}
check('вопросы и папки (<dialog>): то же размытие страницы', $ok);

echo "── Стекло листа: прозрачность в коридоре, где текст ещё читается\n";
$gl = alphaOf(tokenValue($light, '--mac-win-glass'));
$gd = alphaOf(tokenValue($dark, '--mac-win-glass'));
check('светлая: лист 0,6–0,74', $gl !== null && $gl >= 0.6 && $gl <= 0.74, (string)$gl);
check('тёмная: лист 0,45–0,62', $gd !== null && $gd >= 0.45 && $gd <= 0.62, (string)$gd);

echo "── Один материал у всех всплывающих поверхностей\n";
$surfaces = array(
    'html.mac-ui .modal-content::before' => 'лист окна (компьютер)',
    'html.mac-ui .modal-content::after'  => 'лист окна (телефон)',
    'html.mac-ui .app-dialog'            => 'вопросы, имя и значок папки',
    'html.mac-ui .quick-search-container' => 'быстрый поиск',
    'html.mac-ui .offcanvas'             => 'журнал действий',
    'html.mac-ui .dropdown-menu'         => 'выпадающие меню',
    'html.mac-ui .status-picker-list'    => 'список выбора статуса',
    'html.mac-ui .sb-menu'               => 'меню папок и статусов',
    'html.mac-ui .toast'                 => 'уведомления',
);
foreach ($surfaces as $sel => $what) {
    $ok = false;
    foreach (rules_for($rules, $sel) as $r) {
        if (isset($r['decl']['backdrop-filter'], $r['decl']['-webkit-backdrop-filter'])
            && strpos($r['decl']['backdrop-filter'], '--mac-win-blur') !== false
            && strpos($r['decl']['-webkit-backdrop-filter'], '--mac-win-blur') !== false) { $ok = true; }
    }
    check("{$what}: стекло --mac-win-blur, оба префикса ({$sel})", $ok);
}

echo "── «Меньше прозрачности» выключает стекло везде\n";
$rt = array();
foreach ($rules as $r) {
    if (strpos($r['media'], 'prefers-reduced-transparency') !== false
        && isset($r['decl']['backdrop-filter']) && strpos($r['decl']['backdrop-filter'], 'none') !== false) {
        foreach ($r['selectors'] as $s) { $rt[preg_replace('~\s+~', ' ', $s)] = true; }
    }
}
foreach ($surfaces as $sel => $what) {
    check("{$what} — в списке «меньше прозрачности»", isset($rt[$sel]));
}

/**
 * Сила селектора: array(id, класс/атрибут/псевдокласс, элемент/псевдоэлемент).
 * Аргументы :not()/:is()/:has() считаются как обычная часть селектора — для
 * правил этого проекта этого хватает (:where() в стилях проекта нет).
 */
function specificity($sel)
{
    $s = (string)preg_replace('~\[[^\]]*\]~', '[]', $sel);
    $c = preg_match_all('~::[\w-]+~', $s);
    $s = (string)preg_replace('~::[\w-]+~', ' ', $s);
    $s = (string)preg_replace('~:(?:not|is|has)\(~', ' (', $s);
    $a = preg_match_all('~#[\w-]+~', $s);
    $b = preg_match_all('~\.[\w-]+|\[\]|:[\w-]+~', $s);
    $c += preg_match_all('/(?:^|[\s>+~(])[a-zA-Z][\w-]*/', $s);
    return array($a, $b, $c);
}

/** Последняя составная часть селектора — то, к чему правило применяется. */
function last_compound($sel)
{
    $parts = preg_split('/\s*[\s>+~]\s*/', trim((string)preg_replace('~\([^)]*\)~', '()', $sel)));
    return (string)end($parts);
}

echo "── Чужое !important на фон, рамку и тень не перекрывает стекло\n";
/*
 * Найдено на проде 08.12.2026 сразу после выкладки стекла: core-theme.css
 * красит .dropdown-menu `background: #ffffff !important` (и рамку, и тень
 * тоже с !important), core-dark.css — `[data-bs-theme="dark"]
 * .dropdown-menu { background: var(--bg-primary) !important }`. Правило
 * стекла без !important проигрывало обоим: размытие у меню было (его никто
 * не перебивал), но под сплошной заливкой стекла не видно ни в одной теме.
 * Значит: каждое чужое !important на фон, рамку или тень всплывающей
 * поверхности перебито правилом стекла — тоже !important и с не меньшей
 * силой селектора (core-mac.css в бандле последний, при равной силе
 * выигрывает он).
 */
require_once $ROOT . '/includes/AssetBundles.php';
$targets = array(
    'html.mac-ui .dropdown-menu'          => '~\.(?:[\w-]+-)?dropdown-menu(?![\w-])~',
    'html.mac-ui .app-dialog'             => '~\.app-dialog(?![\w-])~',
    'html.mac-ui .quick-search-container' => '~\.quick-search-container(?![\w-])~',
    'html.mac-ui .offcanvas'              => '~\.offcanvas(?![\w-])~',
    'html.mac-ui .status-picker-list'     => '~\.status-picker-list(?![\w-])~',
    'html.mac-ui .sb-menu'                => '~\.sb-menu(?![\w-])~',
    'html.mac-ui .toast'                  => '~\.toast(?![\w-])~',
);
$needs = array(
    'background' => array('background'), 'background-color' => array('background'), 'background-image' => array('background'),
    'box-shadow' => array('box-shadow'),
    'border' => array('border', 'border-color'), 'border-color' => array('border', 'border-color'),
);
$foreignHits = 0;
foreach (AssetBundles::files('core.css') as $rel) {
    if (substr($rel, -12) === 'core-mac.css') { continue; }
    $fkf = array();
    foreach (css_parse((string)file_get_contents($ROOT . '/' . $rel), $fkf) as $fr) {
        foreach ($fr['decl'] as $prop => $val) {
            if (!isset($needs[$prop]) || stripos($val, '!important') === false) { continue; }
            foreach ($fr['selectors'] as $fs) {
                $lc = last_compound($fs);
                if (strpos($lc, '::') !== false) { continue; }
                foreach ($targets as $glassSel => $re) {
                    if (!preg_match($re, $lc)) { continue; }
                    $foreignHits++;
                    $won = false;
                    foreach (rules_for($rules, $glassSel) as $gr) {
                        if (!isset($gr['decl']['backdrop-filter']) || strpos($gr['decl']['backdrop-filter'], '--mac-win-blur') === false) { continue; }
                        foreach ($needs[$prop] as $own) {
                            if (isset($gr['decl'][$own]) && stripos($gr['decl'][$own], '!important') !== false
                                && specificity($glassSel) >= specificity($fs)) { $won = true; }
                        }
                    }
                    $short = basename($rel) . ': ' . preg_replace('~\s+~', ' ', $fs) . " { {$prop} … !important }";
                    check("стекло {$glassSel} сильнее, чем {$short}", $won);
                }
            }
        }
    }
}
check('проверка видит чужие !important (в core-theme и core-dark они есть)', $foreignHits >= 3, (string)$foreignHits);

echo "── «Меньше прозрачности» сильнее стекла с !important\n";
foreach ($surfaces as $sel => $what) {
    if (strpos($sel, '::') !== false) { continue; }
    $ok = false;
    foreach ($rules as $r) {
        if (strpos($r['media'], 'prefers-reduced-transparency') === false) { continue; }
        foreach ($r['selectors'] as $s) {
            if (preg_replace('~\s+~', ' ', $s) === $sel && isset($r['decl']['background'])
                && stripos($r['decl']['background'], '!important') !== false) { $ok = true; }
        }
    }
    check("{$what}: сплошной фон «меньше прозрачности» — !important", $ok);
}

echo "── Поля и кнопки окон — стеклянные, не сплошные\n";
$fieldRule = null;
$btnRule = null;
$glossRule = null;
foreach ($rules as $r) {
    foreach ($r['selectors'] as $s) {
        if (strpos($s, '.modal') !== false && strpos($s, '.form-control') !== false && strpos($s, ':focus') === false && strpos($s, ':disabled') === false && isset($r['decl']['background-color'])) { $fieldRule = $r; }
        if (strpos($s, '.modal') !== false && strpos($s, '.btn-secondary') !== false && strpos($s, ':hover') === false && isset($r['decl']['background-color'])) { $btnRule = $r; }
        if (strpos($s, '.modal') !== false && strpos($s, '.btn-primary') !== false && strpos($s, ':hover') === false && isset($r['decl']['background-image'])) { $glossRule = $r; }
    }
}
check('поле в окне — background-color: var(--mac-field) !important',
    $fieldRule !== null && strpos($fieldRule['decl']['background-color'], 'var(--mac-field)') !== false
    && strpos($fieldRule['decl']['background-color'], '!important') !== false);
check('поле в окне не перекрашивается сокращённым background (стрелка списка цела)',
    $fieldRule !== null && !isset($fieldRule['decl']['background']));
check('правило поля покрывает и выпадающий список, и многострочное поле',
    $fieldRule !== null && strpos(implode(',', $fieldRule['selectors']), '.form-select') !== false
    && strpos(implode(',', $fieldRule['selectors']), 'textarea') !== false);
check('вторичная кнопка в окне — полупрозрачная (--mac-btn-glass)',
    $btnRule !== null && strpos($btnRule['decl']['background-color'], 'var(--mac-btn-glass)') !== false);
// Поиск в списке статусов и «Очистить» лежали на стекле меню сплошными
// плашками (#fff в светлой, #141416 в тёмной) — стенд, 08.12.2026.
check('поле в выпадающем меню — то же стеклянное правило',
    $fieldRule !== null && strpos(implode(',', $fieldRule['selectors']), '.dropdown-menu') !== false);
check('вторичная кнопка в выпадающем меню — то же стеклянное правило',
    $btnRule !== null && strpos(implode(',', $btnRule['selectors']), '.dropdown-menu') !== false);
check('блик главной кнопки — background-image (цвет акцента не тронут)',
    $glossRule !== null && strpos($glossRule['decl']['background-image'], 'var(--mac-gloss)') !== false
    && !isset($glossRule['decl']['background']));

echo "── Блик главной кнопки не ложится на буквы\n";
// Первый вариант блика (светлая полоса до 32 % высоты) по замеру точек под
// скрытым текстом давал белой надписи на акценте 4,46:1 при норме 4,5 —
// «Найти», «ОК», «Применить перенос». Светлое в светлой теме — только в
// верхнем отступе кнопки, тёмное в тёмной (надпись там тёмная) — только в
// нижнем.
$gl = (string)tokenValue($light, '--mac-gloss');
$whiteEnd = preg_match('~rgba\(\s*255\s*,\s*255\s*,\s*255\s*,\s*0\s*\)\s+(\d+(?:\.\d+)?)(px|%)~', $gl, $m) ? array((float)$m[1], $m[2]) : null;
check('светлая: светлая полоса блика кончается в px, не ниже 8px (дальше буквы)',
    $whiteEnd !== null && $whiteEnd[1] === 'px' && $whiteEnd[0] <= 8, $gl);
$gd = (string)tokenValue($dark, '--mac-gloss');
check('тёмная: затемнение блика — только в нижних 8px (calc(100% - Npx))',
    preg_match('~rgba\(\s*0\s*,\s*0\s*,\s*0\s*,\s*0\s*\)\s+calc\(\s*100%\s*-\s*(\d+)px\s*\)~', $gd, $m2) === 1 && (int)$m2[1] <= 8, $gd);

echo "── Появление меню не дерётся с Popper\n";
$popAnim = null;
foreach (rules_for($rules, 'html.mac-ui .dropdown-menu.show') as $r) {
    if (isset($r['decl']['animation'])) { $popAnim = $r['decl']['animation']; }
}
check('у открытого меню есть анимация появления', $popAnim !== null);
$name = $popAnim !== null && preg_match('~\b(mac-[\w-]+)~', $popAnim, $m) ? $m[1] : '';
check("кадры «{$name}» существуют", $name !== '' && isset($kf[$name]));
check("кадры «{$name}» не трогают transform (его ставит Popper)",
    $name !== '' && isset($kf[$name]) && !preg_match('~(^|[;{\s])transform\s*:~', $kf[$name]));
foreach ($rules as $r) {
    if (strpos($r['media'], 'prefers-reduced-motion: no-preference') === false) {
        foreach ($r['selectors'] as $s) {
            if (isset($r['decl']['animation']) && ($s === 'html.mac-ui .dropdown-menu.show' || strpos($s, 'mac-glass-sweep') !== false)) {
                check("анимация «{$s}» — только при обычных настройках движения", false);
            }
        }
    }
}

echo "── Телефон: стекло шторки на ::after, ::before — ручка\n";
$mobAfter = false;
$mobOpacity = false;
$mobWait = false;
foreach ($rules as $r) {
    if (strpos($r['media'], 'max-width: 575.98px') === false) { continue; }
    foreach ($r['selectors'] as $s) {
        if ($s === 'html.mac-ui .modal-content::after' && isset($r['decl']['backdrop-filter'])
            && isset($r['decl']['z-index']) && trim($r['decl']['z-index']) === '-1') { $mobAfter = true; }
        if ($s === 'html.mac-ui .modal.fade:not(.show)' && isset($r['decl']['opacity']) && trim($r['decl']['opacity']) === '1') { $mobOpacity = true; }
        if ($s === 'html.mac-ui .modal.fade' && isset($r['decl']['transition'])
            && preg_match('~visibility\s+0s\s+linear\s+\.(\d+)s~', $r['decl']['transition'], $m) && (int)$m[1] >= 28) { $mobWait = true; }
    }
}
check('стекло шторки — ::after под содержимым (z-index: -1)', $mobAfter);
check('окно на телефоне не гаснет прозрачностью (размытие не отрезается)', $mobOpacity);
check('Bootstrap ждёт выезд шторки до конца (visibility с задержкой ≥ .28s)', $mobWait);
$handleBroken = false;
foreach ($rules as $r) {
    if (strpos($r['media'], 'prefers-reduced-transparency') === false) { continue; }
    if (in_array('html.mac-ui .modal-content::before', array_map('trim', $r['selectors']), true)
        && strpos($r['media'], 'min-width: 576px') === false) { $handleBroken = true; }
}
check('«меньше прозрачности» не красит ручку шторки цветом листа (правило ::before — только от 576px)', !$handleBroken);

echo "\n";
echo $failures === 0 ? "Все проверки пройдены ($passed).\n" : "Падений: $failures (пройдено $passed).\n";
exit($failures === 0 ? 0 : 1);
