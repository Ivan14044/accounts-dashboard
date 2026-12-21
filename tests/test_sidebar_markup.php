<?php
/**
 * Тест: боковая колонка главной собрана целиком — разметка партиала,
 * подключение модуля и стилей, связи с остальными модулями.
 *
 * Зачем: колонка живёт в восьми местах (sidebar.php, dashboard.php,
 * sidebar.js, core-mac.css, dashboard-main.js, dashboard-refresh.js,
 * status-filter.js, манифест бандлов). Выпадет любое — колонка молча
 * перестанет фильтровать, покажет застывшие числа или исчезнет. Логику
 * стерегут tests/sidebar.test.cjs и tests/test_sidebar_model.php.
 *
 * Запуск:  php tests/test_sidebar_markup.php
 * Код выхода: 0 — прошло, 1 — есть падения.
 */

set_error_handler(static function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

$ROOT = dirname(__DIR__);
require_once $ROOT . '/includes/Utils.php';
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
    $path = $ROOT . '/' . $rel;
    if (!is_file($path)) {
        throw new RuntimeException("нет файла $rel");
    }
    return (string)file_get_contents($path);
}

/** Отрисовать партиал с заданными переменными и GET. */
function renderSidebar(array $vars, array $get = []): string {
    global $ROOT;
    $_GET = $get;
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    extract($vars);
    ob_start();
    include $ROOT . '/templates/partials/dashboard/sidebar.php';
    return (string)ob_get_clean();
}

function domOf(string $html): DOMXPath {
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
    libxml_clear_errors();
    return new DOMXPath($doc);
}

$data = [
    'byStatus' => ['sold' => 1585, 'active' => 101, '' => 7, '<b>x</b>' => 2, '1' => 3],
    'totals' => ['all' => 1698],
    'availableTables' => ['accounts', 'accounts_2'],
    'currentTable' => 'accounts_2',
];

echo "── Разметка\n";
$html = renderSidebar($data);
$x = domOf($html);
$statusBtns = $x->query('//button[contains(@class,"sb-status")]');
check('по строке на статус + «Без статуса»', $statusBtns->length === 5, (string)$statusBtns->length);
$counts = [];
foreach ($x->query('//*[contains(@class,"status-count")]') as $el) {
    $counts[$el->getAttribute('data-status')] = trim($el->textContent);
}
check('у каждого числа status-count и data-status — его обновляет DashboardStatusFilter.updateCounts',
    $counts === ['1' => '3', '<b>x</b>' => '2', 'active' => '101', 'sold' => "1\u{00A0}585", '__empty__' => '7'], json_encode($counts, JSON_UNESCAPED_UNICODE));
check('имя статуса экранировано', strpos($html, '<b>x</b>') === false && strpos($html, '&lt;b&gt;x&lt;/b&gt;') !== false);
check('«Аккаунты» показывает всего', trim($x->query('//*[@id="sbTotal"]')->item(0)->textContent) === "1\u{00A0}698");
check('ссылки разделов несут таблицу', $x->query('//a[@href="favorites.php?table=accounts_2"]')->length === 1
    && $x->query('//a[@href="trash.php?table=accounts_2"]')->length === 1);
check('выбор таблицы: все таблицы, текущая отмечена', $x->query('//ul[contains(@class,"sb-tables-menu")]//a')->length === 2
    && $x->query('//ul[contains(@class,"sb-tables-menu")]//a[@aria-current="true"][@href="?table=accounts_2"]')->length === 1);
check('булавка не в порядке Tab (с клавиатуры закрепляют в списке фильтра)',
    $x->query('//button[contains(@class,"sb-pin")][not(@tabindex="-1")]')->length === 0);
check('у «Без статуса» нет булавки (пустой статус не закрепить)',
    $x->query('//li[contains(@class,"sb-row--empty")]//button[contains(@class,"sb-pin")]')->length === 0);
check('переключатель темы: три режима', $x->query('//div[contains(@class,"sb-seg")]/button[@data-theme-mode]')->length === 3);
check('цвет точки — токен --st-*', preg_match_all('/style="--c: var\(--st-[a-z]+\)"/', $html) === 5);

echo "── Подсветка по адресу (до JS)\n";
$x = domOf(renderSidebar($data));
check('без фильтра — «Аккаунты»', $x->query('//*[@id="sbAll"][@aria-current="page"]')->length === 1
    && $x->query('//button[contains(@class,"sb-status")][@aria-current]')->length === 0);
$x = domOf(renderSidebar($data, ['status' => ['sold']]));
check('status[]=sold — подсвечен sold', $x->query('//button[@data-status="sold"][@aria-current="true"]')->length === 1
    && $x->query('//*[@id="sbAll"][@aria-current]')->length === 0);
$x = domOf(renderSidebar($data, ['empty_status' => '1']));
check('empty_status — подсвечен «Без статуса»', $x->query('//button[@data-status=""][@aria-current="true"]')->length === 1);
$x = domOf(renderSidebar($data, ['status' => [['x']]]));
check('мусор в адресе не роняет колонку', $x->query('//*[@id="sbAll"]')->length === 1);

echo "── Папки статусов (с 06.12.2026)\n";
$fData = $data;
$fData['byStatus']['tiny'] = 1;
$fData['statusFolders'] = ['version' => 3, 'folders' => [
    ['id' => 'f1', 'name' => 'Фермы </script><i>', 'statuses' => ['sold', 'active', 'gone']],
    ['id' => 'f2', 'name' => 'Пустая', 'statuses' => ['нет_такого']],
]];
/** Дети #sbStatuses по порядку: «folder:<id>» или «row:<статус>». */
function topOrder(DOMXPath $x): array {
    $out = [];
    foreach ($x->query('//ul[@id="sbStatuses"]/li') as $li) {
        $out[] = $li->hasAttribute('data-folder') ? 'folder:' . $li->getAttribute('data-folder') : 'row:' . $li->getAttribute('data-status');
    }
    return $out;
}
$_COOKIE = [];
$html = renderSidebar($fData);
$x = domOf($html);
check('порядок: папки владельца → статусы вне папок → «Мелкие» → «Без статуса»',
    topOrder($x) === ['folder:f1', 'folder:f2', 'row:1', 'folder:__small__', 'row:'], json_encode(topOrder($x), JSON_UNESCAPED_UNICODE));
$inF1 = [];
foreach ($x->query('//li[@data-folder="f1"]//li[contains(@class,"sb-row")]') as $li) { $inF1[] = $li->getAttribute('data-status'); }
check('в папке — её статусы по алфавиту (опустевший «gone» строки не получил)', $inF1 === ['active', 'sold'], json_encode($inF1));
check('число папки — сумма её статусов',
    trim($x->query('//button[@data-folder="f1"]//*[contains(@class,"sb-fold-count")]')->item(0)->textContent) === "1\u{00A0}686");
check('имя папки экранировано', strpos($html, '</script><i>') === false && strpos($html, 'Фермы &lt;/script&gt;&lt;i&gt;') !== false);
check('у всех статусов по-прежнему своя строка с числом (updateCounts находит их и в папках)',
    $x->query('//ul[@id="sbStatuses"]//button[contains(@class,"sb-status")]')->length === 6);
check('свёрнуто по умолчанию: aria-expanded=false и тело скрыто',
    $x->query('//button[@data-folder="f1"][@aria-expanded="false"]')->length === 1
    && $x->query('//ul[@id="sbFold-f1"][@hidden]')->length === 1
    && $x->query('//button[@data-folder="f1"][@aria-controls="sbFold-f1"]')->length === 1);
check('строка папки — в общей остановке Tab (не булавка)', $x->query('//button[contains(@class,"sb-fold")][@tabindex]')->length === 0);
$small = [];
foreach ($x->query('//li[@data-folder="__small__"]//li[contains(@class,"sb-row")]') as $li) { $small[] = $li->getAttribute('data-status'); }
check('«Мелкие»: статусы с 1–2 аккаунтами', $small === ['<b>x</b>', 'tiny'], json_encode($small, JSON_UNESCAPED_UNICODE));
check('у пустой папки — подсказка вместо строк', $x->query('//ul[@id="sbFold-f2"]/li[contains(@class,"sb-fold-empty")]')->length === 1);
$json = $x->query('//script[@id="sbFoldersData"][@type="application/json"]')->item(0);
$decoded = $json ? json_decode($json->textContent, true) : null;
check('данные папок для браузера — те же, что пришли', is_array($decoded) && $decoded['version'] === 3
    && $decoded['folders'][0]['name'] === 'Фермы </script><i>' && $decoded['folders'][1]['statuses'] === ['нет_такого'],
    $json ? $json->textContent : 'нет');
check('в данных нет живого «</script>»', substr_count($html, '</script>') === 1);
check('заготовка папки для браузера', $x->query('//template[@id="sbFolderTpl"]')->length === 1
    && strpos($html, 'id="sbFolderTpl"') !== false && preg_match('~<template id="sbFolderTpl">\s*<li class="sb-folder"~', $html) === 1);
check('кнопка «Папки» у заголовка статусов', $x->query('//button[@id="sbFoldersBtn"][@aria-haspopup="menu"]')->length === 1);

$_COOKIE = ['sbOpen_accounts_2' => 'f1,__small__,<x>', 'sbSmall' => '1'];
$x = domOf(renderSidebar($fData));
check('раскрытые по cookie — раскрыты сразу',
    $x->query('//button[@data-folder="f1"][@aria-expanded="true"]')->length === 1 && $x->query('//ul[@id="sbFold-f1"][@hidden]')->length === 0
    && $x->query('//button[@data-folder="__small__"][@aria-expanded="true"]')->length === 1
    && $x->query('//button[@data-folder="f2"][@aria-expanded="false"]')->length === 1);
$_COOKIE = ['sbSmall' => '0'];
$x = domOf(renderSidebar($fData));
check('«Мелкие» выключены cookie — их статусы в общем списке',
    topOrder($x) === ['folder:f1', 'folder:f2', 'row:1', 'row:<b>x</b>', 'row:tiny', 'row:'], json_encode(topOrder($x), JSON_UNESCAPED_UNICODE));
$_COOKIE = [];
$x = domOf(renderSidebar($fData, ['status' => ['sold', 'active']]));
check('выбраны все статусы папки — подсвечена папка', $x->query('//button[@data-folder="f1"][@aria-current="true"]')->length === 1);
$x = domOf(renderSidebar($fData, ['status' => ['sold']]));
check('выбран один статус свёрнутой папки — на папке метка «внутри выбранное»',
    $x->query('//button[@data-folder="f1"][@aria-current]')->length === 0
    && $x->query('//button[@data-folder="f1"][contains(@class,"has-current")]')->length === 1);
$x = domOf(renderSidebar(['byStatus' => ['a' => 1], 'statusFolders' => 'мусор']));
check('мусор вместо папок — колонка без папок', $x->query('//ul[@id="sbStatuses"]//li[@data-folder]')->length === 0
    && $x->query('//li[@data-status="a"]')->length === 1);
$tpl = src('templates/dashboard.php');
check('заголовок «где я» знает про папки', strpos($tpl, 'SidebarModel::titleGroups(') !== false);

// Папки в окнах (с 06.12.2026): списки статусов раскладывает по <optgroup>
// status-picker.js при запуске главной; своя карточка берёт статусы из папки
check('выпадающие списки статусов раскладываются по папкам при запуске главной',
    strpos(src('assets/js/modules/dashboard-main.js'), 'DashboardStatusPicker.initSelects()') !== false
    && strpos(src('assets/js/modules/status-picker.js'), 'initSelects: initSelects') !== false);
check('в окне своей карточки — «Взять статусы из папки» (скрыта, пока папок нет)',
    (bool)preg_match('~<div class="cc-folder" id="customCardFolderRow" hidden>.*?<select[^>]*id="customCardFolder"~s', $tpl)
    && (bool)preg_match('~id="customCardFolderRow".*?id="customCardStatusSearch"~s', $tpl));
$cc = src('assets/js/modules/custom-cards.js');
check('карточка на папку: счёт и щелчок по текущим статусам папки',
    strpos($cc, 'filters.status_folder = {') !== false && strpos($cc, 'cardStatusList(filters)') !== false
    && strpos(src('assets/js/modules/touch-gestures.js'), 'DashboardStatusFolders.cardStatuses(filters)') !== false);

echo "── Значок и цвет папки (с 06.12.2026)\n";
require_once $ROOT . '/includes/StatusFolders.php';
$_COOKIE = [];
$lData = $data;
$lData['statusFolders'] = ['version' => 4, 'folders' => [
    ['id' => 'p', 'name' => 'Телефоны', 'statuses' => ['sold'], 'icon' => 'phone', 'color' => 'red'],
    ['id' => 'q', 'name' => 'Обычная', 'statuses' => ['active']],
    ['id' => 'r', 'name' => 'Кривая', 'statuses' => [], 'icon' => '"><script>', 'color' => 'green'],
]];
$html = renderSidebar($lData);
$x = domOf($html);
$useOf = function (string $fid) use ($x) {
    $u = $x->query('//ul[@id="sbStatuses"]/li[@data-folder="' . $fid . '"]/button//*[contains(@class,"sb-fold-i")]/*[local-name()="use"]')->item(0);
    return $u ? $u->getAttribute('href') : null;
};
check('папка со значком — его знак', $useOf('p') === '#sb-fi-phone', (string)$useOf('p'));
check('папка с цветом — метка цвета на папке (её читает core-mac.css)',
    $x->query('//ul[@id="sbStatuses"]/li[@data-folder="p"][@data-fcolor="red"]')->length === 1);
check('обычная папка — прежний знак и без метки цвета', $useOf('q') === '#sb-i-folder'
    && $x->query('//li[@data-folder="q"][@data-fcolor]')->length === 0);
check('кривые значок и цвет — обычная папка, в разметку не попали', $useOf('r') === '#sb-i-folder'
    && $x->query('//li[@data-folder="r"][@data-fcolor]')->length === 0 && strpos($html, '"><script>') === false);
check('у «Мелких» — свой знак, без цвета', $useOf('__small__') === null || $useOf('__small__') === '#sb-i-small');
$missing = [];
foreach (array_keys(StatusFolders::ICONS) as $k) {
    $href = StatusFolders::iconHref($k);
    if ($x->query('//symbol[@id="' . substr($href, 1) . '"]')->length !== 1) { $missing[] = $k; }
}
check('у каждого значка из списка есть рисунок в колонке', $missing === [], implode(', ', $missing));
$json = $x->query('//script[@id="sbFoldersData"]')->item(0);
$decoded = $json ? json_decode($json->textContent, true) : null;
$iconsJs = is_array($decoded) && isset($decoded['icons']) ? $decoded['icons'] : null;
$colorsJs = is_array($decoded) && isset($decoded['colors']) ? $decoded['colors'] : null;
$pairs = function (array $map) { $o = []; foreach ($map as $k => $v) { $o[] = [$k, $v]; } return $o; };
check('списки значков и цветов для окна — с сервера, один источник', $iconsJs === $pairs(StatusFolders::ICONS)
    && $colorsJs === $pairs(StatusFolders::COLORS));
check('оформление папки — в данных для браузера', $decoded['folders'][0]['icon'] === 'phone' && $decoded['folders'][0]['color'] === 'red'
    && !isset($decoded['folders'][2]['icon']) && !isset($decoded['folders'][2]['color']));
$mac = src('assets/css/core-mac.css');
$noRule = [];
foreach (array_keys(StatusFolders::COLORS) as $k) {
    $rule = preg_match('~\[data-fcolor="' . $k . '"\]\s*\{\s*--fc:\s*var\(--st-' . $k . '\)~', $mac) === 1;
    $tokens = preg_match_all('~--st-' . $k . ':\s*#[0-9a-f]{6};~i', $mac);
    if (!$rule || $tokens < 2) { $noRule[] = $k; }
}
check('у каждого цвета — правило в core-mac.css и цвет палитры в светлой и тёмной теме', $noRule === [], implode(', ', $noRule));
check('цвета папок — только из палитры, без готовых значений',
    preg_match_all('~\[data-fcolor="[a-z]+"\]\s*\{\s*--fc:\s*+(?!var\(--st-)~', $mac) === 0);
$sf = src('assets/js/modules/sidebar-folders.js');
check('в меню папки — «Значок и цвет…»', strpos($sf, "'Значок и цвет…'") !== false);
check('окно оформления — радиокнопки: стрелки и Tab работают сами',
    substr_count($sf, "type = 'radio'") >= 1 && strpos($sf, 'setLook(') !== false);

echo "── Длинные названия и выбор нескольких (с 07.12.2026)\n";
// Жалоба владельца 07.12.2026: «статусы иногда обрезаются, не полностью
// отображаются». На проде из 187 статусов многоточием обрезались 6 видимых
// (замер в его Хроме): «Trend_x_farm_new_soft_error» (27 знаков), папка
// «Регистрация телефоны» рядом со значком «+81», статус в папке рядом с «+16».
// Теперь длинное имя переносится на вторую строку — после «_», «-», «.», «/».
require_once $ROOT . '/includes/SidebarModel.php';
check('места переноса — после «_», «-», «.», «/» (<wbr>)',
    SidebarModel::nameHtml('Trend_x_farm-new.soft/err') === 'Trend_<wbr>x_<wbr>farm-<wbr>new.<wbr>soft/<wbr>err',
    SidebarModel::nameHtml('Trend_x_farm-new.soft/err'));
check('имя сперва экранируется, потом получает переносы', SidebarModel::nameHtml('<b>_x') === '&lt;b&gt;_<wbr>x');
check('подряд и на конце — без лишних переносов', SidebarModel::nameHtml('a__b_') === 'a__<wbr>b_'
    && SidebarModel::nameHtml('') === '' && SidebarModel::nameHtml('Без статуса') === 'Без статуса');
$lng = [
    'byStatus' => ['Trend_x_farm_new_soft_error' => 5, 'ok' => 2, 'tail' => 9],
    'statusFolders' => ['version' => 1, 'folders' => [['id' => 'f', 'name' => 'Регистрация_телефоны', 'statuses' => ['ok']]]],
];
$_COOKIE = [];
$html = renderSidebar($lng);
$x = domOf($html);
check('в строке статуса имя с местами переноса',
    strpos($html, '<span class="sb-name">Trend_<wbr>x_<wbr>farm_<wbr>new_<wbr>soft_<wbr>error</span>') !== false);
check('в строке папки — тоже', strpos($html, 'Регистрация_<wbr>телефоны') !== false);
$nm = $x->query('//button[@data-status="Trend_x_farm_new_soft_error"]//*[contains(@class,"sb-name")]')->item(0);
check('текст имени прежний (его читают поиск и заголовок «где я»)', $nm && $nm->textContent === 'Trend_x_farm_new_soft_error');
$btns = $x->query('//ul[@id="sbStatuses"]//button[contains(@class,"sb-status")]');
$marks = $x->query('//ul[@id="sbStatuses"]//button[contains(@class,"sb-status")]/span[contains(@class,"sb-mark")][@aria-hidden="true"][@title]/span[contains(@class,"sb-dot")]');
check('у каждого статуса кружок слева — зона .sb-mark с подсказкой вокруг точки', $btns->length === 3 && $marks->length === 3,
    $marks->length . ' из ' . $btns->length);
check('пока ничего не выбрано — строки «Выбрано» не видно, метки has-pick нет',
    $x->query('//*[@id="sbPicked"][@hidden]')->length === 1 && $x->query('//aside[contains(@class,"has-pick")]')->length === 0);
$x = domOf(renderSidebar($data, ['status' => ['sold', 'active']]));
$pk = $x->query('//*[@id="sbPicked"][not(@hidden)]')->item(0);
check('выбрано два — внизу «Выбрано 2 статуса», число аккаунтов и «Сбросить» (рисует сервер, без прыжка)',
    $pk !== null && strpos($pk->textContent, 'Выбрано 2 статуса') !== false && strpos($pk->textContent, "1\u{00A0}686 аккаунтов") !== false
    && $x->query('//*[@id="sbPicked"]//button[@id="sbPickedClear"]')->length === 1, $pk ? trim(preg_replace('~\s+~u', ' ', $pk->textContent)) : 'нет');
check('выбраны статусы — у колонки метка has-pick (кружки-галочки видны до JS)',
    $x->query('//aside[@id="macSidebar"][contains(concat(" ", @class, " ")," has-pick ")]')->length === 1);
$x = domOf(renderSidebar($data, ['status' => ['sold']]));
check('выбран один — строки «Выбрано» нет (подсказку решает браузер)', $x->query('//*[@id="sbPicked"][@hidden]')->length === 1
    && $x->query('//aside[contains(@class,"has-pick")]')->length === 1);
$x = domOf(renderSidebar($data, ['status' => ['sold'], 'empty_status' => '1']));
$pk = $x->query('//*[@id="sbPicked"][not(@hidden)]')->item(0);
check('«Без статуса» считается выбранным', $pk !== null && strpos($pk->textContent, 'Выбрано 2 статуса') !== false
    && strpos($pk->textContent, "1\u{00A0}592 аккаунта") !== false, $pk ? trim(preg_replace('~\s+~u', ' ', $pk->textContent)) : 'нет');
$macCss = preg_replace('~/\*.*?\*/~s', '', src('assets/css/core-mac.css'));
check('имена статусов и папок не обрезаются многоточием', preg_match('~html\.mac-ui \.sb-name \{[^}]*(ellipsis|nowrap)~', $macCss) === 0);
check('строка статуса растёт под вторую строку имени (min-height, не height)',
    preg_match('~html\.mac-ui \.sb-status \{[^}]*min-height:~', $macCss) === 1
    && preg_match('~html\.mac-ui \.sb-status \{[^}]*(?<![-\w])height:~', $macCss) === 0);
// Выбранный статус и папка — без выпуклой «капли» с тенью (владелец
// 07.12.2026: фон выбранного статуса «вызывающий»); капля остаётся у разделов
check('выбранный статус и папка — тихий оттенок, без тени-капли',
    preg_match('~html\.mac-ui \.sb-status\[aria-current\],\s*html\.mac-ui \.sb-fold\[aria-current\] \{[^}]*background: var\(--mac-accent-soft\);[^}]*box-shadow: none;~', $macCss) === 1);
check('разделы (Аккаунты, Избранное, Корзина) — прежняя капля с тенью',
    preg_match('~html\.mac-ui \.sb-item\[aria-current\] \{[^}]*box-shadow: inset~', $macCss) === 1);

echo "── Без данных партиал не падает\n";
$html = renderSidebar([]);
$x = domOf($html);
check('пустая колонка рисуется', $x->query('//aside[@id="macSidebar"]')->length === 1
    && $x->query('//button[contains(@class,"sb-status")]')->length === 0);
check('одна таблица — без выпадающего списка', $x->query('//*[contains(@class,"sb-tables-menu")]')->length === 0);

echo "── Подключение\n";
$template = src('templates/dashboard.php');
check('колонка подключена в главной', strpos($template, "partials/dashboard/sidebar.php") !== false);
check('материал включён на главной (html.mac-ui)', preg_match('/<html[^>]*class="mac-ui"/', $template) === 1);
// Избранное и корзина переехали 05.12.2026 — их стережёт
// tests/test_sidebar_other_pages.php. Вход и страница аккаунта получили
// материал 06.12.2026, но БЕЗ колонки (ей нужны запросы статистики главной):
// у них рядом с mac-ui обязан стоять mac-solo, иначе от 1200px страница
// сдвинется вправо на ширину колонки, которой нет. Подробно —
// tests/test_solo_pages.php.
foreach (['login.php', 'view.php'] as $other) {
    $otherSrc = src($other);
    check("на {$other} материал без колонки (mac-ui только вместе с mac-solo)",
        preg_match('/<html[^>]*class="mac-ui mac-solo"/', $otherSrc) === 1
        && strpos($otherSrc, 'partials/dashboard/sidebar.php') === false);
}
check('скрипт в <head> ставит data-theme-mode до отрисовки', strpos($template, "setAttribute('data-theme-mode'") !== false);
check('заголовок «где я» рисует сервер тем же правилом, что JS', strpos($template, 'SidebarModel::viewTitle(') !== false
    && strpos($template, 'id="viewTitle"') !== false && strpos($template, 'id="viewCaption"') !== false);
check('старые «Аккаунты / Рабочее пространство» остаются для узкого экрана',
    substr_count($template, 'class="wt-default"') === 2 && substr_count($template, 'class="wt-view"') === 2);

require_once $ROOT . '/includes/AssetBundles.php';
$bundles = AssetBundles::all();
$css = $bundles['core.css'];
check('core-mac.css — последним в core.css (перебивает тёмную тему и телефонный слой)', end($css) === 'assets/css/core-mac.css');
$sync = $bundles['dashboard.sync.js'];
$pos = function ($f) use ($sync) { $i = array_search($f, $sync, true); return $i === false ? -1 : $i; };
$side = $pos('assets/js/modules/sidebar.js');
check('sidebar.js в бандле', $side >= 0);
check('sidebar.js после status-filter.js и status-changes.js, до dashboard-main.js',
    $side > $pos('assets/js/modules/status-filter.js') && $side > $pos('assets/js/modules/status-changes.js')
    && $side < $pos('assets/js/modules/dashboard-main.js'));
$main = src('assets/js/modules/dashboard-main.js');
check('колонка запускается из dashboard-main.js после «что изменилось»',
    strpos($main, 'window.DashboardSidebar.init()') !== false
    && strpos($main, 'window.DashboardSidebar.init()') > strpos($main, 'window.DashboardStatusChanges.init()'));
$refresh = src('assets/js/modules/dashboard-refresh.js');
$apply = substr($refresh, (int)strpos($refresh, 'function applyStatsToDom'), 4000);
check('после обновления счётчиков колонка получает числа', strpos($apply, 'DashboardSidebar.update(data.byStatus') !== false);

echo "── Связи с соседними модулями\n";
$filter = src('assets/js/modules/status-filter.js');
foreach (['selectOnlyStatus', 'selectOnlyStatuses', 'selectStatuses', 'clearStatuses', 'togglePinStatus', 'pinnedStatuses', 'statusesInUrl'] as $fn) {
    check("DashboardStatusFilter.{$fn} отдаётся наружу", preg_match('/window\.DashboardStatusFilter = \{[^}]*\b' . $fn . '\b/s', $filter) === 1);
}
check('список фильтра сообщает о смене закреплённых', substr_count($filter, 'notifyQuick()') >= 3);
check('«что изменилось» сообщает колонке', strpos(src('assets/js/modules/status-changes.js'), "'dashboard:status-changes'") !== false);
$theme = src('assets/js/theme-toggle.js');
check('тема ставит data-theme-mode и сообщает колонке',
    strpos($theme, "setAttribute('data-theme-mode'") !== false && strpos($theme, "'dashboard:theme-change'") !== false);
$module = src('assets/js/modules/sidebar.js');
check('модуль без innerHTML (имена статусов — из базы)', strpos($module, 'innerHTML') === false);
check('после обновления таблицы колонка переписывает заголовок «где я»',
    strpos($module, "getElementById('viewTitle')") !== false && strpos($module, "getElementById('viewCaption')") !== false);

echo "── Вид (core-mac.css)\n";
$mac = src('assets/css/core-mac.css');
check('колонка скрыта по умолчанию', preg_match('/html\.mac-ui \.sb \{ display: none; \}/', $mac) === 1);
check('колонка видна только от 1200px', preg_match('/@media \(min-width: 1200px\) \{\s*html\.mac-ui \.sb \{ display: flex; \}/', $mac) === 1);
check('поле поиска без белой подложки общих полей',
    preg_match('/\.sb-search input \{[^}]*background: transparent !important/s', $mac) === 1);
check('одно кольцо включает лупу, общий :focus-visible не обводит текст повторно',
    preg_match('/\.sb-search:focus-within\s*\{[^}]*outline:\s*2px solid var\(--mac-accent\)/', $mac) === 1
    && preg_match('/\.sb-search input:focus-visible\s*\{[^}]*outline:\s*none !important/', $mac) === 1);
check('наведение на строку без булавки не скрывает число',
    strpos($mac, '.sb-row:hover .sb-status .sb-count') === false
    && strpos($mac, '.sb-row:not(.sb-row--empty):hover .sb-status .sb-count') !== false);
check('уважает «уменьшить прозрачность»', strpos($mac, 'prefers-reduced-transparency: reduce') !== false);
check('заголовок «где я» — только на широком экране',
    preg_match('/html\.mac-ui \.wt-view \{ display: none; \}/', $mac) === 1
    && preg_match('/@media \(min-width: 1200px\) \{.*html\.mac-ui [^{]*\.wt-view \{[^}]*display: inline/s', $mac) === 1);
// Окно «Предложить раскладку» на телефоне — шторка во всю ширину, как все
// окна вопросов (core-components.css). Своя ширина без медиазапроса
// перебивала её: окно вставало у левого края и не доходило до правого
// на 24px (замер на стенде 06.12.2026, 375px).
$sbSuggestWidthOk = preg_match('/@media \(min-width: 576px\) \{\s*html\.mac-ui \.sb-suggest \{ width:/', $mac) === 1;
$sbSuggestBare = preg_match('/^html\.mac-ui \.sb-suggest \{[^}]*\bwidth:/m', $mac) === 1;
check('окно «Предложить раскладку»: своя ширина только от 576px, на телефоне — шторка', $sbSuggestWidthOk && !$sbSuggestBare);
check('нет синих и фиолетовых оттенков Tailwind из старой палитры',
    !preg_match('/#(2563eb|3b82f6|1d4ed8|6366f1|4f46e5|8b5cf6|7c3aed)/i', $mac));

echo "\n";
if ($failures > 0) {
    echo "ПРОВАЛ: $failures (пройдено $passed)\n";
    exit(1);
}
echo "OK: $passed проверок\n";
exit(0);
