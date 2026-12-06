<?php
/**
 * Тест страниц без колонки: вход, страница аккаунта, история изменений
 * (а за ними журналы, дубли и связки) — в том же материале, что главная.
 *
 * Запуск:  php tests/test_solo_pages.php
 * Код выхода: 0 — все проверки прошли, 1 — есть падения.
 * Без сети и БД. Переменная TEST_ROOT позволяет прогнать тест по другому
 * дереву (например, по старому коммиту — убедиться, что он там падает).
 *
 * Что стережём — то, что ломается молча и на глаз заметно не сразу:
 *
 *  1. Страница несёт классы mac-ui и mac-solo. Без первого слой главной не
 *     действует вовсе, без второго от 1200px слева остаётся пустое место под
 *     колонку, которой на странице нет.
 *  2. Порядок стилей: телефонный слой core-touch.css — после стилей
 *     страницы, слой главной core-mac.css — самым последним (как в бандле
 *     core.css). Иначе либо страница перебьёт цели под палец, либо старые
 *     слои перебьют палитру.
 *  3. На странице нет готовых цветов мимо палитры: зелёного, холодных
 *     (бирюзовый, голубой, синий), фиолетового и розового — ни во
 *     встроенных стилях, ни в разметке, ни в цветах, которые ставят PHP и
 *     скрипт страницы. Тёплые (красный, оранжевый, янтарный) допустимы только
 *     через токены, поэтому общие файлы оформления проверяются строже: в них
 *     готовых цветов нет вообще.
 *  4. Нет классов Bootstrap, которые приносят светлую или тёмную подложку
 *     мимо темы (bg-white, text-white, btn-outline-light…): в другой теме
 *     это белая плитка на тёмном листе или невидимый текст.
 *  5. Страницы с вопросами подключают свои окна (modules/dialogs.js) до
 *     скрипта, который их зовёт, и стили этих окон (core-components.css).
 *  6. Переключатель темы на месте.
 */

// Warning/Notice тоже считаем провалом: на проде error_reporting=E_ALL.
set_error_handler(static function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

$failures = 0;
$passed   = 0;
$ROOT     = getenv('TEST_ROOT') ? rtrim((string)getenv('TEST_ROOT'), '/') : dirname(__DIR__);

/**
 * @param string $name
 * @param bool   $ok
 * @param string $msg сообщение при провале
 */
function check($name, $ok, $msg = '')
{
    global $failures, $passed;
    if ($ok) {
        $passed++;
        echo "  [OK]   $name\n";
    } else {
        $failures++;
        echo "  [FAIL] $name" . ($msg !== '' ? " — $msg" : '') . "\n";
    }
}

/** @return string содержимое файла проекта; нет файла — пустая строка */
function src($rel)
{
    global $ROOT;
    $path = $ROOT . '/' . $rel;
    return is_file($path) ? (string)file_get_contents($path) : '';
}

/**
 * Цвет из текста CSS → [оттенок 0–360, насыщенность 0–1, светлота 0–1] (HSL).
 * Понимает #rgb, #rrggbb, rgb()/rgba(). Непонятное — null.
 *
 * @param string $c
 * @return array|null
 */
function colorHsl($c)
{
    $c = strtolower(trim($c));
    if (preg_match('~^#([0-9a-f]{3})$~', $c, $m)) {
        $r = hexdec($m[1][0] . $m[1][0]);
        $g = hexdec($m[1][1] . $m[1][1]);
        $b = hexdec($m[1][2] . $m[1][2]);
    } elseif (preg_match('~^#([0-9a-f]{6})~', $c, $m)) {
        $r = hexdec(substr($m[1], 0, 2));
        $g = hexdec(substr($m[1], 2, 2));
        $b = hexdec(substr($m[1], 4, 2));
    } elseif (preg_match('~^rgba?\(\s*([\d.]+)[\s,]+([\d.]+)[\s,]+([\d.]+)~', $c, $m)) {
        $r = (float)$m[1];
        $g = (float)$m[2];
        $b = (float)$m[3];
    } else {
        return null;
    }
    $r /= 255;
    $g /= 255;
    $b /= 255;
    $max = max($r, $g, $b);
    $min = min($r, $g, $b);
    $l   = ($max + $min) / 2;
    $d   = $max - $min;
    if ($d < 0.00001) {
        return array(0.0, 0.0, $l);
    }
    $s = $d / (1 - abs(2 * $l - 1));
    if ($max === $r) {
        $h = fmod((($g - $b) / $d), 6);
    } elseif ($max === $g) {
        $h = (($b - $r) / $d) + 2;
    } else {
        $h = (($r - $g) / $d) + 4;
    }
    $h *= 60;
    if ($h < 0) {
        $h += 360;
    }
    return array($h, $s, $l);
}

/**
 * Цвет мимо палитры: зелёный, холодный, фиолетовый или розовый заметной
 * насыщенности. Оттенок 75–345° — всё, кроме красного, оранжевого и янтарного.
 * Розовый Bootstrap (#d63384) — 330°, его красный (#dc3545) — 354°.
 *
 * @param string $c
 * @return bool
 */
function isOffPalette($c)
{
    $hsl = colorHsl($c);
    if ($hsl === null) {
        return false;
    }
    return $hsl[0] >= 75 && $hsl[0] <= 345 && $hsl[1] >= 0.25 && $hsl[2] > 0.08 && $hsl[2] < 0.96;
}

/**
 * Все цвета, записанные в тексте готовым значением. Номера вида «#12» и
 * якоря «#top» цветами не считаются: берём только #rgb/#rrggbb из шестнадцатеричных
 * цифр, за которыми не идёт буква или цифра.
 *
 * @param string $text
 * @return string[]
 */
function literalColors($text)
{
    $text = preg_replace('~url\("data:[^"]*"\)~', 'url()', $text);
    preg_match_all('~#[0-9a-fA-F]{6}(?![0-9a-zA-Z])|#[0-9a-fA-F]{3}(?![0-9a-zA-Z])|rgba?\(\s*\d[^)]*\)~', $text, $m);
    return array_values(array_unique($m[0]));
}

/** CSS без комментариев. */
function cssCode($css)
{
    return (string)preg_replace('~/\*.*?\*/~s', '', $css);
}

// ── Страницы без колонки ────────────────────────────────────────────────────
// solo   — подключает общий каркас assets/css/solo-pages.css (вход обходится
//          без него: у него своя разметка и нет Bootstrap);
// asks   — скрипт страницы, который задаёт вопросы своими окнами (должен
//          стоять после modules/dialogs.js);
// extra  — файлы оформления и скрипты, которые красят эту страницу.
$pages = array(
    'login.php'   => array('solo' => false, 'asks' => null, 'extra' => array()),
    'view.php'    => array('solo' => true,  'asks' => 'assets/js/account-view.js', 'extra' => array('assets/css/account-view.css', 'assets/js/account-view.js')),
    'history.php' => array('solo' => true,  'asks' => null, 'extra' => array()),
);

echo "── 0. Контроль самой проверки цветов\n";
check('синий, зелёный, розовый и фиолетовый ловятся',
    isOffPalette('#0d6efd') && isOffPalette('#198754') && isOffPalette('#d63384') && isOffPalette('#7c3aed') && isOffPalette('rgba(59, 130, 246, .14)'));
check('красный, оранжевый, янтарный и серые — нет',
    !isOffPalette('#dc3545') && !isOffPalette('#a65f36') && !isOffPalette('#d29a1c') && !isOffPalette('#1d1d1f') && !isOffPalette('#f5f5f7'));
check('номер аккаунта «#12» и якорь не считаются цветом',
    literalColors('<a href="#top">#12</a> id #123456789 color:#abc; x:#a65f36;') === array('#abc', '#a65f36'));

echo "── 1. Общие файлы оформления\n";
$solo = src('assets/css/solo-pages.css');
check('assets/css/solo-pages.css существует', $solo !== '');
check('в solo-pages.css нет готовых цветов — только токены', literalColors(cssCode($solo)) === array(),
    implode(', ', literalColors(cssCode($solo))));
check('шапка-стекло, лист и «было → стало» описаны в solo-pages.css',
    strpos($solo, '.solo-nav {') !== false && strpos($solo, '.solo-sheet {') !== false
    && strpos($solo, '.solo-old {') !== false && strpos($solo, '.solo-new {') !== false);
check('у стекла шапки есть вид без прозрачности (prefers-reduced-transparency)',
    (bool)preg_match('~@media \(prefers-reduced-transparency: reduce\)\s*\{[^}]*\.solo-nav~s', $solo));

$mac = cssCode(src('assets/css/core-mac.css'));
$wideAt = strpos($mac, '@media (min-width: 1200px)');
$soloAt = strpos($mac, 'html.mac-ui.mac-solo body { padding-left: 0; }');
$padAt  = strpos($mac, 'html.mac-ui body { padding-left: calc(var(--side-w) + 10px); }');
check('core-mac.css: на страницах без колонки место под колонку снято (в блоке от 1200px, после общего правила)',
    $wideAt !== false && $soloAt !== false && $padAt !== false && $soloAt > $padAt && $padAt > $wideAt);

require_once $ROOT . '/includes/AssetBundles.php';
check('solo-pages.css не входит в бандл главной (ей он не нужен)',
    !in_array('assets/css/solo-pages.css', AssetBundles::files('core.css'), true));

foreach ($pages as $page => $cfg) {
    echo "── $page\n";
    $html = src($page);
    check("$page существует", $html !== '');
    if ($html === '') {
        continue;
    }
    $headEnd = strpos($html, '</head>');
    $head    = $headEnd === false ? '' : substr($html, 0, $headEnd);

    // 1. Классы слоя
    $htmlTag = preg_match('~<html\b[^>]*>~', $html, $m) ? $m[0] : '';
    check("$page: <html> несёт классы mac-ui и mac-solo",
        (bool)preg_match('~class="[^"]*\bmac-ui\b[^"]*"~', $htmlTag) && (bool)preg_match('~class="[^"]*\bmac-solo\b[^"]*"~', $htmlTag),
        $htmlTag);

    // 2. Порядок стилей
    preg_match_all('~<link\b[^>]*href="([^"?]+\.css)[^"]*"[^>]*>~', $head, $links, PREG_OFFSET_CAPTURE);
    $hrefs = array();
    $pos   = array();
    foreach ($links[1] as $l) {
        $hrefs[]      = $l[0];
        $pos[$l[0]]   = $l[1];
    }
    $last = $hrefs ? $hrefs[count($hrefs) - 1] : '';
    check("$page: core-mac.css — последний файл стилей", $last === 'assets/css/core-mac.css', 'последний: ' . $last);
    $touchAt = isset($pos['assets/css/core-touch.css']) ? $pos['assets/css/core-touch.css'] : false;
    $macAt   = isset($pos['assets/css/core-mac.css']) ? $pos['assets/css/core-mac.css'] : false;
    $styleAt = strrpos($head, '</style>');
    check("$page: core-touch.css — после стилей страницы и перед core-mac.css",
        $touchAt !== false && $macAt !== false && $touchAt < $macAt && ($styleAt === false || $styleAt < $touchAt));
    if ($cfg['solo']) {
        $soloLink = isset($pos['assets/css/solo-pages.css']) ? $pos['assets/css/solo-pages.css'] : false;
        check("$page: каркас solo-pages.css подключён до стилей страницы и телефонного слоя",
            $soloLink !== false && $touchAt !== false && $soloLink < $touchAt && ($styleAt === false || $soloLink < $styleAt));
        check("$page: шапка — общее стекло (.solo-nav) со значком «Кольцо»",
            strpos($html, 'class="solo-nav"') !== false && strpos($html, 'SidebarModel::brandMarkSvg(') !== false);
    }

    // 3. Готовые цвета мимо палитры — в самой странице и в её файлах
    $bad = array();
    foreach (literalColors($html) as $c) {
        if (isOffPalette($c)) {
            $bad[] = $c;
        }
    }
    check("$page: нет зелёного, холодных, фиолетового и розового готовым цветом", $bad === array(), implode(', ', $bad));
    foreach ($cfg['extra'] as $rel) {
        $text = src($rel);
        $code = substr($rel, -4) === '.css' ? cssCode($text) : $text;
        if (substr($rel, -4) === '.css') {
            check("$rel: готовых цветов нет — только токены", $text !== '' && literalColors($code) === array(),
                implode(', ', literalColors($code)));
        } else {
            $badJs = array();
            foreach (literalColors($code) as $c) {
                if (isOffPalette($c)) {
                    $badJs[] = $c;
                }
            }
            check("$rel: скрипт не ставит цвета мимо палитры", $text !== '' && $badJs === array(), implode(', ', $badJs));
            check("$rel: скрипт не собирает плашки цветными классами Bootstrap (bg-success, bg-danger, text-white…)",
                !preg_match('~\b(bg-success|bg-danger|bg-primary|bg-info|bg-warning|text-white|btn-close-white)\b~', $code));
        }
    }

    // 4. Подложки мимо темы
    $body = $headEnd === false ? $html : substr($html, $headEnd);
    preg_match_all('~\b(bg-white|bg-dark|bg-primary|bg-success|bg-info|text-white|text-dark|btn-outline-light|btn-dark|table-dark|navbar-dark|navbar-light)\b~', $body, $cls);
    check("$page: нет классов Bootstrap со своей светлой или тёмной подложкой", $cls[0] === array(),
        implode(', ', array_unique($cls[0])));

    // 5. Свои окна вопросов
    if ($cfg['asks'] !== null) {
        $dlgAt  = strpos($html, 'assets/js/modules/dialogs.js');
        $userAt = strpos($html, $cfg['asks']);
        check("$page: modules/dialogs.js подключён раньше {$cfg['asks']}",
            $dlgAt !== false && $userAt !== false && $dlgAt < $userAt);
        check("$page: стили своих окон подключены (core-components.css)",
            isset($pos['assets/css/core-components.css']));
        $js = src($cfg['asks']);
        check("{$cfg['asks']}: вопрос задаётся через DashboardDialogs",
            strpos($js, 'DashboardDialogs.confirm') !== false);
    }

    // 6. Переключатель темы
    check("$page: переключатель темы на месте",
        strpos($html, 'id="themeToggle"') !== false && strpos($html, 'assets/js/theme-toggle.js') !== false);
}

echo "\n";
if ($failures > 0) {
    echo "ПРОВАЛ: $failures из " . ($failures + $passed) . " проверок\n";
    exit(1);
}
echo "OK: $passed проверок\n";
exit(0);
