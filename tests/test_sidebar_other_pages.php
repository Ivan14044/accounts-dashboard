<?php
/**
 * Тест: избранное и корзина в виде «как Почта на Маке» (шаг 3б, с 05.12.2026).
 *
 * Зачем: колонка со статусами и материал главной переехали на две страницы,
 * у которых своя шапка и свои скрипты. Колонка держится на шести местах
 * сразу: класс mac-ui на <html>, партиал колонки, кнопка шторки в шапке,
 * данные для колонки из контроллера, три скрипта и запуск из скрипта
 * страницы. Выпадет одно — колонка не появится, не откроется на телефоне,
 * покажет пустые статусы или щелчок по статусу ничего не сделает.
 * Поведение целиком проверяется на стенде в браузере; здесь — связи.
 *
 * Запуск:  php tests/test_sidebar_other_pages.php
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
    return (string)file_get_contents($ROOT . '/' . $rel);
}

function domOf(string $html): DOMXPath {
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    libxml_clear_errors();
    return new DOMXPath($doc);
}

/** Отрисовать партиал колонки как на странице $script. */
function renderSidebarAt(string $script, array $vars, array $get = []): string {
    global $ROOT;
    $_GET = $get;
    $_SERVER['SCRIPT_NAME'] = '/' . $script;
    extract($vars);
    ob_start();
    include $ROOT . '/templates/partials/dashboard/sidebar.php';
    return (string)ob_get_clean();
}

$pages = array(
    'favorites' => array('tpl' => 'templates/favorites.php', 'ctl' => 'favorites.php', 'js' => 'assets/js/favorites.js'),
    'trash'     => array('tpl' => 'templates/trash.php',     'ctl' => 'trash.php',     'js' => 'assets/js/trash.js'),
);

foreach ($pages as $key => $p) {
    echo "── {$p['tpl']}\n";
    $tpl = src($p['tpl']);
    // Разметка без PHP — для разбора DOM
    $plain = preg_replace('~<\?(php|=).*?\?>~s', '', $tpl);
    $x = domOf($plain);

    check('материал включён: class="mac-ui" на <html>', preg_match('/<html[^>]*class="mac-ui"/', $tpl) === 1);
    check('скрипт в <head> ставит data-theme-mode (ползунок темы в колонке)', strpos($tpl, "setAttribute('data-theme-mode'") !== false);
    check('колонка подключена', strpos($tpl, "partials/dashboard/sidebar.php") !== false);

    $btn = $x->query('//nav[contains(concat(" ", normalize-space(@class), " "), " page-nav ")]//button[@id="sbOpenBtn"]')->item(0);
    check('кнопка шторки в шапке страницы (nav.page-nav)', $btn !== null);
    if ($btn !== null) {
        check('обычная кнопка, управляет колонкой, закрыта по умолчанию',
            $btn->getAttribute('type') === 'button'
            && $btn->getAttribute('aria-controls') === 'macSidebar'
            && $btn->getAttribute('aria-expanded') === 'false');
        check('подписана для чтения с экрана и подсказкой',
            trim($btn->getAttribute('aria-label')) !== '' && trim($btn->getAttribute('title')) !== '');
        $cls = ' ' . $btn->getAttribute('class') . ' ';
        check('размер под палец — header-action-btn, свой класс sb-open',
            strpos($cls, ' header-action-btn ') !== false && strpos($cls, ' sb-open ') !== false);
        $first = null;
        foreach ($btn->parentNode->childNodes as $n) {
            if ($n instanceof DOMElement) { $first = $n; break; }
        }
        check('стоит первой в строке шапки (слева, как в «Почте»)', $first !== null && $first->getAttribute('id') === 'sbOpenBtn');
    }
    check('у шапки нет bg-white: фон даёт материал (bg-white в тёмной теме — !important)',
        $x->query('//nav[contains(@class,"page-nav")][contains(concat(" ", normalize-space(@class), " "), " bg-white ")]')->length === 0);

    // Скрипты: константы → список статусов (закреплённые) → колонка → скрипт страницы
    $order = array();
    foreach (array('assets/js/modules/constants.js', 'assets/js/modules/status-filter.js', 'assets/js/modules/sidebar.js', $p['js']) as $s) {
        $pos = strpos($tpl, 'src="' . $s);
        $order[] = $pos;
        check("подключён {$s}", $pos !== false);
    }
    $inc = !in_array(false, $order, true);
    for ($i = 1; $inc && $i < count($order); $i++) {
        if ($order[$i] <= $order[$i - 1]) { $inc = false; }
    }
    check('порядок: константы, список статусов, колонка, скрипт страницы', $inc);
    check('таблица для закреплённых — в DashboardConfig.currentTable', strpos($tpl, 'DashboardConfig.currentTable') !== false);

    check('числа через format_count(), без number_format()',
        strpos($tpl, 'number_format(') === false && strpos($tpl, 'format_count(') !== false);

    // Запуск — из самого шаблона: favorites.js подключён ещё на главной и в
    // карточке аккаунта, а на главной колонку запускает dashboard-main.js
    $initAt = strpos($tpl, 'DashboardSidebar.init()');
    check('шаблон запускает колонку после загрузки страницы',
        $initAt !== false && strpos($tpl, 'DOMContentLoaded') !== false
        && $initAt > (int)strpos($tpl, 'src="assets/js/modules/sidebar.js'));

    echo "── {$p['ctl']}\n";
    $ctl = src($p['ctl']);
    check('отдаёт колонке числа по статусам всей таблицы ($byStatus)', preg_match('/\$byStatus\s*=/', $ctl) === 1);
    check('отдаёт «Аккаунты» ($totals[\'all\'])', preg_match('/\$totals\s*=\s*(array\(|\[)\s*\'all\'/', $ctl) === 1);
    check('отдаёт список таблиц ($availableTables)', preg_match('/\$availableTables\s*=/', $ctl) === 1);
    check('отдаёт текущую таблицу ($currentTable)', preg_match('/\$currentTable\s*=/', $ctl) === 1);
}

echo "── Избранное: «Всего» считается заново, а не из запасной памяти\n";
// До 05.12.2026 «Всего» и число страниц брались из кэша статистики, который
// обновляется только при правках таблицы аккаунтов. Звёздочка таблицу не
// трогает: убрал звёздочку — 3 строки и «Всего: 4» (стенд, 05.12.2026); при
// длинном избранном последние страницы пропадали из переключателя.
$favCtl = src('favorites.php');
check('«Всего» в избранном — прямой подсчёт (getAccountsCount), не кэш статистики',
    preg_match('/\$filteredTotal\s*=\s*\$service->getAccountsCount\(\$filter\)/', $favCtl) === 1
    && preg_match('/\$filteredTotal\s*=\s*\$stats\[/', $favCtl) === 0);

echo "── Корзина: числа для колонки не роняют страницу\n";
$trashCtl = src('trash.php');
$at = strpos($trashCtl, '$sbStats = $service->getStatistics(');
$before = $at !== false ? substr($trashCtl, max(0, $at - 400), 400) : '';
$after = $at !== false ? substr($trashCtl, $at, 600) : '';
check('в корзине расчёт для колонки под своим try — сбой не ломает корзину',
    $at !== false && substr_count($before, 'try {') >= 1 && strpos($after, 'catch (Throwable') !== false);
check('фильтры самой корзины в расчёт колонки не идут (пустой фильтр, как главная без фильтра)',
    strpos($trashCtl, '$service->getStatistics($service->createFilterFromRequest([]))') !== false);

echo "── Корзина другой таблицы: действия уходят в ту же таблицу\n";
// До 05.12.2026 на странице корзины никто не ставил DashboardConfig.currentTable,
// а сервер берёт таблицу только из ?table= в адресе запроса. В корзине
// accounts_2 «Восстановить» вернуло запись accounts с тем же номером, а
// нужная осталась в корзине (стенд, 05.12.2026); «Удалить навсегда» и
// «Очистить корзину» шли туда же, а заход в корзину запускал автоочистку
// чужой таблицы — без предупреждения, которое показывается до неё.
$trashTpl = src('templates/trash.php');
check('шаблон корзины называет свою таблицу (DashboardConfig.currentTable = …)',
    preg_match('/window\.DashboardConfig\.currentTable\s*=\s*<\?=\s*json_encode\(/', $trashTpl) === 1);
$trashJs = src('assets/js/trash.js');
preg_match_all("/(?<!function )postJson\(\s*([^,]+),/", $trashJs, $pm);
$bare = array();
foreach ($pm[1] as $arg) {
    if (strpos($arg, 'getTableAwareUrl(') === false) { $bare[] = trim($arg); }
}
check('все запросы корзины на изменение — с таблицей (getTableAwareUrl)', count($pm[1]) >= 5 && !$bare, implode(', ', $bare));
// Сервер тоже обязан слушать ?table=. «Удалить навсегда» по отмеченным строкам
// писало в SQL голое `accounts`: в корзине accounts_2 запрос уходил с
// ?table=accounts_2 и всё равно БЕЗВОЗВРАТНО стёр запись accounts с тем же
// номером, а нужная осталась (стенд, 05.12.2026).
// Переходы внутри страниц тоже держат таблицу. Поиск (форма GET заменяет
// весь адрес), «Сбросить фильтры» и «На главную» вели в accounts: из корзины
// accounts_2 одно нажатие «Применить» открывало корзину accounts, и следующее
// «Восстановить»/«Удалить навсегда» шло уже по ней (стенд, 05.12.2026).
foreach (array('templates/favorites.php', 'templates/trash.php') as $tplRel) {
    $tpl = src($tplRel);
    check("{$tplRel}: нет ссылок на страницы панели без таблицы",
        preg_match('/href="(index|favorites|trash)\.php"/', $tpl) === 0);
    $forms = preg_match_all('/<form method="get"[^>]*>/', $tpl);
    $hidden = preg_match_all('/<input type="hidden" name="table" value="<\?= e\(\$pageTable\) \?>">/', $tpl);
    check("{$tplRel}: у каждой формы поиска есть скрытое поле таблицы ({$hidden} из {$forms})",
        $forms > 0 && $hidden === $forms);
}
foreach (array('delete_permanent.php', 'restore.php', 'purge_old.php', 'trash.php') as $ep) {
    $code = src($ep);
    check("{$ep}: в SQL нет голого имени таблицы accounts",
        preg_match('/\b(FROM|UPDATE|INTO|JOIN)\s+`?accounts`?(\s|$|")/', $code) === 0);
}

echo "── Колонка на чужой странице\n";
$data = array(
    'byStatus' => array('sold' => 1585, 'ban' => 12, '' => 7),
    'totals' => array('all' => 1604),
    'availableTables' => array('accounts', 'accounts_2'),
    'currentTable' => 'accounts_2',
);
foreach (array('favorites.php' => 'favorites', 'trash.php' => 'trash', 'index.php' => 'index') as $script => $pageKey) {
    $x = domOf('<body>' . renderSidebarAt($script, $data, array('status' => array('sold'), 'empty_status' => '1')) . '</body>');
    $aside = $x->query('//aside[@id="macSidebar"]')->item(0);
    check("{$script}: колонка знает, на какой она странице (data-page=\"{$pageKey}\")",
        $aside !== null && $aside->getAttribute('data-page') === $pageKey);
    if ($pageKey === 'index') {
        check('index.php: фильтр по статусу в адресе подсвечивает статус',
            $x->query('//button[@data-status="sold"][@aria-current="true"]')->length === 1);
        continue;
    }
    // В корзине status[] — фильтр самой корзины, а не выбор в колонке
    check("{$script}: статус в адресе НЕ подсвечен — колонка ведёт на главную",
        $x->query('//button[contains(@class,"sb-status")][@aria-current]')->length === 0);
    check("{$script}: «Аккаунты» не выбраны", $x->query('//*[@id="sbAll"][@aria-current]')->length === 0);
    $self = $x->query('//a[contains(@class,"sb-item")][@aria-current="page"]');
    check("{$script}: выбран свой раздел", $self->length === 1
        && strpos($self->item(0)->getAttribute('href'), $script) === 0);
    check("{$script}: «Аккаунты» ведут на главную своей таблицы",
        $x->query('//*[@id="sbAll"][@href="index.php?table=accounts_2"]')->length === 1);
}

echo "── Вид (core-mac.css)\n";
$css = preg_replace('~/\*.*?\*/~s', '', src('assets/css/core-mac.css'));
check('шапка страниц — стекло, как шапка главной',
    preg_match('/html\.mac-ui \.page-nav[^{]*\{[^}]*backdrop-filter: var\(--mac-blur\)/s', $css) === 1);
$wideAt = strpos($css, '@media (min-width: 1200px)');
$wide = $wideAt !== false ? substr($css, $wideAt) : '';
check('от 1200px из шапки убрано то, что есть в колонке: значок, тема, «Назад»',
    preg_match('/html\.mac-ui \.page-nav \.navbar-brand/', $wide) === 1
    && preg_match('/html\.mac-ui \.page-nav #themeToggle/', $wide) === 1
    && preg_match('/html\.mac-ui \.page-nav \.page-nav-back/', $wide) === 1);
check('от 1200px разделы под шапкой скрыты — они в колонке',
    preg_match('/html\.mac-ui \.workspace-subnav \{[^}]*display: none/', $wide) === 1);

echo "── Обновление списка (list-refresh.js)\n";
$lr = src('assets/js/list-refresh.js');
check('после восстановления/удаления числа в колонке берутся из нового ответа',
    strpos($lr, 'DashboardSidebar') !== false && strpos($lr, 'syncCountsFrom') !== false);
$sb = src('assets/js/modules/sidebar.js');
check('колонка умеет взять числа из ответа (syncCountsFrom)',
    preg_match('/window\.DashboardSidebar = \{[^}]*syncCountsFrom/s', $sb) === 1);

echo "── Плавная смена страниц (с 05.12.2026)\n";
// Переход между страницами плавный, только если правило объявили ОБЕ
// стороны. Объявляют его три страницы с колонкой — и только они: вход,
// журналы и карточка аккаунта открываются мгновенно, как раньше. Колонка
// стоит на месте (своё имя перехода), иначе она мигала бы вместе со страницей.
foreach (array('templates/dashboard.php', 'templates/favorites.php', 'templates/trash.php') as $tplRel) {
    $tpl = src($tplRel);
    check("{$tplRel}: страница объявляет плавную смену",
        preg_match('~@view-transition\s*\{\s*navigation:\s*auto~', $tpl) === 1);
    check("{$tplRel}: при «уменьшить движение» смена мгновенная",
        preg_match('~prefers-reduced-motion:\s*reduce\)\s*\{\s*@view-transition\s*\{\s*navigation:\s*none~', $tpl) === 1);
}
check('правило не стоит в общем файле стилей (иначе плавно открывались бы все страницы)',
    strpos(src('assets/css/core-mac.css'), '@view-transition') === false);
check('у колонки своё имя перехода — она не мигает при смене страницы',
    preg_match('~html\.mac-ui \.sb\s*\{[^}]*view-transition-name:\s*mac-sidebar~', src('assets/css/core-mac.css')) === 1);

echo "\n";
if ($failures > 0) {
    echo "ПРОВАЛ: $failures (пройдено $passed)\n";
    exit(1);
}
echo "OK: $passed проверок\n";
exit(0);
