<?php
/**
 * Тест: полоса действий над таблицей и плавающая панель выбранных
 * (вид «как Почта на Маке», шаг 2, с 05.12.2026).
 *
 * Зачем:
 *   - кнопки над таблицей перегруппированы обёртками .toolbar-capsule и
 *     .toolbar-history. Ниже 1200px обёртки обязаны «не существовать для
 *     раскладки» (display: contents) — иначе поедут телефон и планшет,
 *     которые раскладывают кнопки как прямых детей ряда;
 *   - у каждой кнопки свой id, на них висят обработчики и счётчик выбора
 *     (dashboard-selection.js включает/выключает их по id). Потерять или
 *     задвоить id = кнопка молча перестанет работать;
 *   - панель выбранных на широком экране плавает над таблицей и выезжает по
 *     классу body.has-selection — тот же класс, что двигает её на телефоне.
 *     Новой логики выбора нет, поэтому всё держится на этих правилах.
 *
 * Запуск:  php tests/test_toolbar_dock.php
 * Код выхода: 0 — прошло, 1 — есть падения.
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

$tpl = (string)file_get_contents($ROOT . '/templates/dashboard.php');

// Кусок шаблона с панелью действий: от <div class="toolbar"> до таблицы
$start = strpos($tpl, '<div class="toolbar">');
$end = strpos($tpl, "partials/table/table.php", (int)$start);
check('панель действий найдена в шаблоне', $start !== false && $end !== false);
$html = substr($tpl, (int)$start, (int)$end - (int)$start);
$html = preg_replace('~<\?php.*?\?>~s', '', $html); // PHP-комментарии и вставки
$doc = new DOMDocument();
libxml_use_internal_errors(true);
$doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
libxml_clear_errors();
$x = new DOMXPath($doc);

/** id прямых и вложенных кнопок контейнера, по порядку */
function idsIn(DOMXPath $x, string $containerXpath): array {
    $out = [];
    foreach ($x->query($containerXpath . '//*[@id]') as $el) {
        $out[] = $el->getAttribute('id');
    }
    return $out;
}

echo "── Кнопки на месте, каждая по одному разу\n";
$ids = ['addAccountBtn', 'validateAccountsBtn', 'transferAccountsBtn', 'findByListBtn', 'undoLastActionBtn',
    'actionJournalBtn', 'toolbarSelected', 'selectedCount', 'clearAllSelectedBtn', 'exportSelectedCsv',
    'exportSelectedTxt', 'deleteSelected', 'changeStatusSelected', 'bulkEditFieldBtn'];
foreach ($ids as $id) {
    $n = substr_count($tpl, 'id="' . $id . '"');
    check("#{$id} — ровно один", $n === 1, (string)$n);
}

echo "── Группы\n";
check('«Проверить · Перенос · Найти по списку» — в одной капсуле, в этом порядке',
    idsIn($x, '//div[contains(@class,"toolbar-capsule")]') === ['validateAccountsBtn', 'transferAccountsBtn', 'findByListBtn'],
    json_encode(idsIn($x, '//div[contains(@class,"toolbar-capsule")]')));
check('«Отменить» и «Журнал» — отдельной группой справа',
    idsIn($x, '//div[contains(@class,"toolbar-history")]') === ['undoLastActionBtn', 'actionJournalBtn']);
check('«Добавить» — главная кнопка вне капсулы',
    $x->query('//div[contains(@class,"toolbar-actions__main")]/button[@id="addAccountBtn"]')->length === 1);
check('обе группы — внутри ряда главных действий',
    $x->query('//div[contains(@class,"toolbar-actions__main")]/div[contains(@class,"toolbar-capsule")]')->length === 1
    && $x->query('//div[contains(@class,"toolbar-actions__main")]/div[contains(@class,"toolbar-history")]')->length === 1);
$noTitle = [];
foreach ($x->query('//div[contains(@class,"toolbar-actions__main")]//button') as $b) {
    if (trim($b->getAttribute('title')) === '') {
        $noTitle[] = $b->getAttribute('id');
    }
}
check('у кнопок ряда есть подсказка (на узком окне от них остаются значки)', !$noTitle, implode(', ', $noTitle));

echo "── Панель выбранных\n";
$bulk = array_values(array_filter(idsIn($x, '//div[contains(@class,"toolbar-actions__bulk")]')));
check('порядок: Статус, Поле, CSV, TXT, Удалить — самое частое первым, удаление последним',
    $bulk === ['changeStatusSelected', 'bulkEditFieldBtn', 'exportSelectedCsv', 'exportSelectedTxt', 'deleteSelected'],
    json_encode($bulk));
$seps = $x->query('//div[contains(@class,"toolbar-actions__bulk")]/*[contains(@class,"toolbar-bulk-sep")]');
check('два разделителя групп', $seps->length === 2, (string)$seps->length);
$sepsHidden = true;
foreach ($seps as $s) {
    $sepsHidden = $sepsHidden && $s->getAttribute('aria-hidden') === 'true';
}
check('разделители скрыты от чтения с экрана', $sepsHidden);
$row = $x->query('//div[contains(@class,"toolbar-row--selection")]')->item(0);
check('у панели есть имя для чтения с экрана', $row !== null && $row->getAttribute('role') === 'group'
    && trim($row->getAttribute('aria-label')) !== '');
$clear = $x->query('//*[@id="clearAllSelectedBtn"]')->item(0);
check('«Сбросить» подписан (на широком экране от него остаётся крестик)',
    $clear !== null && trim($clear->getAttribute('aria-label')) !== '');

echo "── Вид (core-mac.css)\n";
$css = (string)file_get_contents($ROOT . '/assets/css/core-mac.css');
$plain = preg_replace('~/\*.*?\*/~s', '', $css);
$wideAt = strpos($plain, '@media (min-width: 1200px)');
check('есть блок «от 1200px»', $wideAt !== false);
$outside = substr($plain, 0, (int)$wideAt);
$wide = substr($plain, (int)$wideAt);
check('ниже 1200px обёртки не участвуют в раскладке (display: contents)',
    preg_match('/html\.mac-ui \.toolbar-capsule,\s*html\.mac-ui \.toolbar-history\s*\{\s*display:\s*contents;/', $outside) === 1);
check('ниже 1200px разделителей нет', preg_match('/html\.mac-ui \.toolbar-bulk-sep\s*\{\s*display:\s*none;/', $outside) === 1);
check('панель выбранных плавает только на широком экране',
    strpos($outside, 'toolbar-row--selection') === false
    && preg_match('/html\.mac-ui \.toolbar-row--selection[^{]*\{[^}]*position:\s*fixed/s', $wide) === 1);
// Панель лежит внутри .toolbar. В core-base.css у .toolbar z-index: 5, то есть
// свой слой: всё внутри, даже fixed с z-index 1030, рисуется не выше 5. Блок
// фильтров стоит на 15 (core-plugins.css) — и панель уходила под него, как
// только фильтры оказывались внизу экрана (отметил строки, прокрутил наверх).
// На телефоне так было с 26.09.2026. Внутри .toolbar больше никто z-index не
// задаёт, поэтому снятие слоя меняет только саму панель.
check('панель не прячется под фильтрами: у .toolbar нет своего слоя (z-index: auto, на всех ширинах)',
    preg_match('/html\.mac-ui \.toolbar\s*\{\s*z-index:\s*auto;/', $outside) === 1);
check('выезжает по body.has-selection',
    preg_match('/html\.mac-ui body\.has-selection \.toolbar-row--selection\s*\{[^}]*visibility:\s*visible/s', $wide) === 1);
check('пока панель открыта, низ страницы не прячется под ней',
    preg_match('/html\.mac-ui body\.has-selection\s*\{[^}]*padding-bottom/s', $wide) === 1);
$reduceMotion = substr($plain, (int)strpos($plain, 'prefers-reduced-motion: reduce'));
check('«Уменьшить движение» выключает выезд панели', strpos($reduceMotion, '.toolbar-row--selection') !== false);
$reduceGlass = substr($plain, (int)strpos($plain, 'prefers-reduced-transparency: reduce'));
check('«Уменьшить прозрачность» делает панель сплошной',
    strpos(substr($reduceGlass, 0, (int)strpos($reduceGlass, '@media (prefers-reduced-motion')), '.toolbar-row--selection') !== false);

echo "\n";
if ($failures > 0) {
    echo "ПРОВАЛ: $failures (пройдено $passed)\n";
    exit(1);
}
echo "OK: $passed проверок\n";
exit(0);
