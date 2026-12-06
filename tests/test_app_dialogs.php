<?php
/**
 * Тест: свои окна вопросов вместо системных окошек браузера
 * (assets/js/modules/dialogs.js, с 06.12.2026).
 *
 * Зачем:
 *   Главная, избранное и корзина оформлены «как Почта на Маке», а вопросы
 *   «Вы уверены?» задавались серыми системными окошками браузера
 *   (confirm / alert / prompt) — они не красятся вообще и выглядели чужими.
 *   Теперь вопросы задаёт window.DashboardDialogs — окно в стиле страницы.
 *
 *   С 06.12.2026 так же спрашивают страница аккаунта, поиск дублей и
 *   системный журнал — у двух последних скрипт встроен в саму страницу.
 *
 *   Этот тест стережёт три вещи, которые легко сломать незаметно:
 *     1. в скриптах этих страниц не появился новый системный вызов;
 *     2. модуль подключён на всех трёх страницах — иначе кнопка, которая
 *        спрашивает подтверждение, молча перестанет работать;
 *     3. текст в окно попадает только как текст (textContent): в вопросе об
 *        отмене стоит описание действия из базы, разметкой оно стать не должно.
 *
 * Поведение (Esc, Enter, фокус, окно поверх открытого окна) проверяется на
 * стенде в браузере — здесь только то, что видно без него.
 *
 * Запуск:  php tests/test_app_dialogs.php
 * Код выхода: 0 — прошло, 1 — есть падения.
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

/** Содержимое файла или пустая строка, если файла нет (тест не должен падать фаталом). */
function read_file(string $root, string $rel): string {
    $path = $root . '/' . $rel;
    return is_file($path) ? (string)file_get_contents($path) : '';
}

/**
 * Убрать из JS комментарии и строки: слово «confirm(» в пояснении или в тексте
 * сообщения — не вызов. Упрощённый разбор, но для этих файлов достаточный:
 * проверено тем, что на старом дереве он находит ровно известные вызовы.
 */
function js_code_only(string $js): string {
    $out = '';
    $n = strlen($js);
    $i = 0;
    while ($i < $n) {
        $c = $js[$i];
        $d = $i + 1 < $n ? $js[$i + 1] : '';
        if ($c === '/' && $d === '/') {                  // до конца строки
            while ($i < $n && $js[$i] !== "\n") { $i++; }
            continue;
        }
        if ($c === '/' && $d === '*') {                  // блочный комментарий
            $end = strpos($js, '*/', $i + 2);
            $i = $end === false ? $n : $end + 2;
            continue;
        }
        if ($c === '/') {
            // Шаблон поиска (/"/g): кавычка внутри него — не начало строки. Без
            // этой ветки разбор «съезжал» на .replace(/"/g, ...) и переставал
            // видеть код после него (так прятался вызов в dashboard-upload.js).
            // Шаблон от деления отличаем по тому, что стоит перед косой чертой.
            $before = rtrim($out);
            $last = $before === '' ? '' : substr($before, -1);
            if ($last === '' || strpos('(,=:[!&|?{};+-*%<>~^', $last) !== false
                || preg_match('/\b(return|typeof|case|in|of|delete|void)$/', $before)) {
                $i++;
                $inClass = false;
                while ($i < $n && $js[$i] !== "\n") {
                    $ch = $js[$i];
                    if ($ch === '\\') { $i += 2; continue; }
                    if ($ch === '[') { $inClass = true; }
                    elseif ($ch === ']') { $inClass = false; }
                    elseif ($ch === '/' && !$inClass) { break; }
                    $i++;
                }
                $i++;
                $out .= '/x/';
                continue;
            }
        }
        if ($c === '"' || $c === "'" || $c === '`') {    // строка: оставляем пустые кавычки
            $q = $c;
            $i++;
            while ($i < $n && $js[$i] !== $q) {
                if ($js[$i] === '\\') { $i++; }
                $i++;
            }
            $i++;
            $out .= $q . $q;
            continue;
        }
        $out .= $c;
        $i++;
    }
    return $out;
}

/** Системные вызовы в коде: confirm( / alert( / prompt(, в том числе через window. */
function native_calls(string $js): array {
    $code = js_code_only($js);
    preg_match_all('/(?<![\w$.])(?:window\.)?(confirm|alert|prompt)\s*\(/', $code, $m);
    return $m[1];
}

/**
 * Скрипты, встроенные в страницу PHP: содержимое всех <script> без src.
 * Вставки PHP (<?= ... ?>, <?php ... ?>) заменяются нулём — в скриптах они
 * стоят на месте значений, а их собственные кавычки сбили бы разбор строк.
 */
function inline_scripts(string $page): string {
    $page = (string)preg_replace('~<\?(?:php|=).*?\?>~s', '0', $page);
    preg_match_all('~<script\b(?![^>]*\bsrc=)[^>]*>(.*?)</script>~s', $page, $m);
    return implode("\n;\n", $m[1]);
}

/** Системные вопросы, повешенные прямо на разметку: onclick="return confirm(...)". */
function markup_calls(string $page): array {
    preg_match_all('~\bon[a-z]+="[^"]*\b(confirm|alert|prompt)\s*\(~', $page, $m);
    return $m[1];
}

echo "Свои окна вопросов вместо системных\n";

// ── 1. Сам модуль ───────────────────────────────────────────────────────────
$module = read_file($ROOT, 'assets/js/modules/dialogs.js');
check('модуль есть: assets/js/modules/dialogs.js', $module !== '');
check('модуль объявляет window.DashboardDialogs', strpos($module, 'window.DashboardDialogs') !== false);
foreach (array('confirm', 'alert', 'prompt') as $fn) {
    check("у модуля есть {$fn}()", (bool)preg_match('/\b' . $fn . '\s*:\s*/', $module));
}
check('окно открывается в верхнем слое браузера (showModal)', strpos($module, 'showModal(') !== false,
    'иначе оно окажется ПОД открытым окном панели и спор за фокус с ним не решить');
check('текст попадает в окно только как текст: innerHTML в модуле нет',
    $module !== '' && stripos(js_code_only($module), 'innerHTML') === false);
check('есть запасной путь для браузера без <dialog>',
    strpos($module, 'window.confirm(') !== false && strpos($module, 'window.prompt(') !== false && strpos($module, 'window.alert(') !== false);
check('клавиши не уходят из окна на страницу (горячие клавиши под окном молчат)',
    strpos($module, 'stopPropagation') !== false);

// ── 2. Подключение на трёх страницах ───────────────────────────────────────
$bundles = read_file($ROOT, 'includes/AssetBundles.php');
check('модуль в общей сборке главной', strpos($bundles, "'assets/js/modules/dialogs.js'") !== false);

// Страницы вне общей сборки подключают модуль сами — и раньше своего скрипта.
// view.php — страница аккаунта (вопрос «Создать копию?», с 06.12.2026).
foreach (array(
    'templates/trash.php'     => 'assets/js/trash.js',
    'templates/favorites.php' => 'assets/js/favorites.js',
    'view.php'                => 'assets/js/account-view.js',
) as $tpl => $user) {
    $html = read_file($ROOT, $tpl);
    $posDialogs = strpos($html, 'assets/js/modules/dialogs.js');
    $posUser    = strpos($html, $user);
    check("$tpl подключает модуль", $posDialogs !== false);
    check("$tpl: модуль стоит раньше $user", $posDialogs !== false && $posUser !== false && $posDialogs < $posUser);
}

// ── 3. Системных вызовов в скриптах этих страниц больше нет ────────────────
$scripts = array(
    'assets/js/trash.js',
    'assets/js/favorites.js',
    'assets/js/saved-filters.js',
    'assets/js/validation.js',
    'assets/js/modules/undo.js',
    'assets/js/modules/dashboard-modals.js',
    'assets/js/modules/dashboard-validate.js',
    'assets/js/modules/dashboard-upload.js',
    'assets/js/modules/dashboard-export.js',
    'assets/js/account-view.js',
);
foreach ($scripts as $rel) {
    $js = read_file($ROOT, $rel);
    $calls = native_calls($js);
    check("$rel: системных окошек нет", $js !== '' && count($calls) === 0,
        $js === '' ? 'файл не найден' : 'нашлось: ' . implode(', ', $calls));
}

// Страницы, у которых скрипт встроен в саму страницу. У дублей вопрос висел
// прямо на кнопке (onclick="return confirm(...)"), у системного журнала было
// три вызова: вопрос об очистке и два сообщения об ошибке.
foreach (array(
    'admin_duplicates.php' => true,   // true — страница сама задаёт вопрос
    'log.php'              => true,
    'admin_logs.php'       => false,
    'bundles.php'          => false,
    'export_logs.php'      => false,
    'history.php'          => false,
    'view.php'             => false,
) as $rel => $asks) {
    $page  = read_file($ROOT, $rel);
    $calls = array_merge(native_calls(inline_scripts($page)), markup_calls($page));
    check("$rel: системных окошек нет ни во встроенном скрипте, ни на кнопках", $page !== '' && count($calls) === 0,
        $page === '' ? 'файл не найден' : 'нашлось: ' . implode(', ', $calls));
    if ($asks) {
        $posDialogs = strpos($page, 'assets/js/modules/dialogs.js');
        $posUse     = strpos($page, 'window.DashboardDialogs');
        check("$rel: модуль своих окон подключён раньше скрипта, который спрашивает",
            $posDialogs !== false && $posUse !== false && $posDialogs < $posUse);
        check("$rel: если окно показать нельзя — действие не выполняется молча",
            (bool)preg_match('~typeof dialogs\.confirm !== \'function\'~', $page));
    }
}

// Контроль самого разбора: вызов в коде ловится, слово в строке и в комментарии — нет.
check('контроль разбора: настоящий вызов ловится',
    native_calls("if (!confirm('x')) return; window.alert(1);") === array('confirm', 'alert'));
check('контроль разбора: кавычка в шаблоне поиска не прячет вызов после него',
    native_calls("var a = s.replace(/\"/g, '&quot;'); if (confirm('x')) { go(); }") === array('confirm'));
check('контроль разбора: слово в строке и в комментарии — не вызов',
    native_calls("// confirm('x')\nvar s = 'alert(1)'; /* prompt( */ dialogs.confirm({});") === array());
check('контроль разбора: вызов во встроенном скрипте страницы ловится, вставка PHP его не прячет',
    native_calls(inline_scripts('<script src="a.js"></script><script>var t = <?= json_encode("it\'s") ?>; if (confirm("x")) { go(); }</script>')) === array('confirm'));
check('контроль разбора: вопрос на кнопке ловится',
    markup_calls('<button onclick="return confirm(\'Удалить?\')">x</button>') === array('confirm'));

// ── 4. Необратимое в корзине: два шага, оба «опасные» ───────────────────────
// Раньше удаление навсегда спрашивалось двумя системными вопросами подряд.
// Второй шаг терять нельзя: он ловит машинальное «да» на первом.
$trash = read_file($ROOT, 'assets/js/trash.js');
$trashCode = js_code_only($trash);
check('корзина: удаление навсегда спрашивается дважды в четырёх местах',
    substr_count($trashCode, 'await askTwice(') >= 4,
    'выбранные, один аккаунт, вся корзина, старше N дней; нашлось ' . substr_count($trashCode, 'await askTwice('));
$helper = '';
if (preg_match('/async function askTwice\(.*?\n    \}/s', $trashCode, $mm)) { $helper = $mm[0]; }
check('корзина: оба шага — «опасные» окна (красная кнопка, фокус на «Отмена»)',
    substr_count($helper, 'danger: true') === 2, 'в askTwice() должно быть danger: true у обоих вопросов');
check('корзина: второй вопрос задаётся только после «да» на первом',
    (bool)preg_match('/if \(!\(await ask\([^;]*\)\)\) return false;\s*return ask\(/s', $helper));

// ── 5. Оформление ──────────────────────────────────────────────────────────
$css = read_file($ROOT, 'assets/css/core-components.css');
$blockStart = strpos($css, '.app-dialog');
check('стили окна есть в core-components.css', $blockStart !== false);
check('у окна своё затемнение страницы (::backdrop)', strpos($css, '.app-dialog::backdrop') !== false);
if ($blockStart !== false) {
    $block = substr($css, $blockStart, 6000);
    check('лист окна — цвет палитры (--mac-win)', strpos($block, 'var(--mac-win') !== false);
    check('затемнение — цвет палитры (--mac-backdrop)', strpos($block, 'var(--mac-backdrop') !== false);
    check('на телефоне окно — шторка снизу, как остальные окна',
        (bool)preg_match('/@media\s*\(max-width:\s*575(\.98)?px\)[^@]*\.app-dialog\s*\{[^}]*margin:\s*auto 0 0/s', $block));
    check('движение окна — только если человек не просил его убрать',
        strpos($block, 'prefers-reduced-motion: no-preference') !== false);
}

echo "\nИтого: прошло $passed, упало $failures\n";
exit($failures > 0 ? 1 : 0);
