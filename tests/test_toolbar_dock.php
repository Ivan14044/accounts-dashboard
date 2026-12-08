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

/**
 * Разобрать CSS в плоский список правил с их условием @media (копия
 * css_rules() из tests/test_mac_breakages.php — тесты самодостаточны).
 * Вложенные @media склеиваются через « and », @keyframes пропускаются.
 *
 * @return array<int, array{media: string, selectors: string[], decl: array<string,string>}>
 */
function css_rules(string $css): array {
    $css = (string)preg_replace('~/\*.*?\*/~s', '', $css);
    $rules = [];
    $stack = [];
    $buf = '';
    $len = strlen($css);
    for ($i = 0; $i < $len; $i++) {
        $ch = $css[$i];
        if ($ch === '{') {
            $head = trim($buf);
            $buf = '';
            if ($head !== '' && $head[0] === '@') {
                if (preg_match('~^@media\s+(.*)$~is', $head, $m)) {
                    $stack[] = ['kind' => 'media', 'cond' => trim($m[1])];
                } elseif (preg_match('~^@(-webkit-)?keyframes|^@font-face~i', $head)) {
                    $depth = 1;
                    for ($i++; $i < $len && $depth > 0; $i++) {
                        if ($css[$i] === '{') $depth++;
                        elseif ($css[$i] === '}') $depth--;
                    }
                    $i--;
                } else {
                    $stack[] = ['kind' => 'other', 'cond' => ''];
                }
                continue;
            }
            $end = strpos($css, '}', $i);
            if ($end === false) break;
            $body = substr($css, $i + 1, $end - $i - 1);
            $i = $end;
            $decl = [];
            foreach (explode(';', $body) as $d) {
                $p = strpos($d, ':');
                if ($p === false) continue;
                $decl[strtolower(trim(substr($d, 0, $p)))] = trim(substr($d, $p + 1));
            }
            $media = [];
            foreach ($stack as $s) {
                if ($s['kind'] === 'media') $media[] = $s['cond'];
            }
            $rules[] = [
                'media'     => implode(' and ', $media),
                'selectors' => array_map('trim', explode(',', $head)),
                'decl'      => $decl,
            ];
        } elseif ($ch === '}') {
            array_pop($stack);
            $buf = '';
        } else {
            $buf .= $ch;
        }
    }
    return $rules;
}

/** Правила, где среди селекторов есть ровно такой. */
function rules_with(array $rules, string $selector): array {
    return array_values(array_filter($rules, static function ($r) use ($selector) {
        return in_array($selector, $r['selectors'], true);
    }));
}

/** Значение свойства из последнего правила с этим селектором, чьё условие подходит. */
function last_decl(array $rules, string $selector, string $prop, callable $mediaOk): string {
    $v = '';
    foreach (rules_with($rules, $selector) as $r) {
        if ($mediaOk($r['media']) && isset($r['decl'][$prop])) $v = $r['decl'][$prop];
    }
    return $v;
}

$phone = static function ($m) { return strpos($m, 'max-width: 767.98px') !== false && strpos($m, 'prefers-') === false; };
$wideOnly = static function ($m) { return strpos($m, 'min-width: 1200px') !== false && strpos($m, 'prefers-') === false; };

// Списки фильтров лежат в #filtersBody с contain: layout — это свой слой,
// и панель (fixed, 1035 на телефоне, 1030 от 1200px) рисуется поверх них при
// любом z-index списка. Стенд 08.12.2026, 390×844: «Статус» закрыт на 168px.
// Поэтому панель уходит сама — класс is-yielding (selection-dock.js).
echo "── Панель уступает место раскрытому списку\n";
$touchRules = css_rules((string)file_get_contents($ROOT . '/assets/css/core-touch.css'));
$macRules = css_rules($css);

$phoneAway = 'body.has-selection .toolbar-row--selection.is-yielding';
$phoneHome = '.toolbar-row--selection';
check('телефон: уходит вниз тем же движением, что без выбора',
    last_decl($touchRules, $phoneAway, 'transform', $phone) !== ''
    && last_decl($touchRules, $phoneAway, 'transform', $phone) === last_decl($touchRules, $phoneHome, 'transform', $phone)
    && last_decl($touchRules, $phoneAway, 'transition', $phone) === last_decl($touchRules, $phoneHome, 'transition', $phone),
    last_decl($touchRules, $phoneAway, 'transform', $phone) . ' / ' . last_decl($touchRules, $phoneHome, 'transform', $phone));
check('телефон: ушедшая панель недоступна щелчку и чтению с экрана (visibility: hidden)',
    last_decl($touchRules, $phoneAway, 'visibility', $phone) === 'hidden');

$wideAway = 'html.mac-ui body.has-selection .toolbar-row--selection.is-yielding';
$wideHome = 'html.mac-ui .toolbar-row--selection';
foreach (['opacity', 'visibility', 'transform', 'transition'] as $prop) {
    $away = last_decl($macRules, $wideAway, $prop, $wideOnly);
    $home = last_decl($macRules, $wideHome, $prop, $wideOnly);
    check("от 1200px: {$prop} как у панели без выбора", $away !== '' && $away === $home, "{$away} / {$home}");
}
check('«Уменьшить движение»: от 1200px ушедшая панель исчезает без выезда',
    (bool)array_filter(rules_with($macRules, $wideAway), static function ($r) {
        return strpos($r['media'], 'prefers-reduced-motion: reduce') !== false
            && strpos($r['media'], 'min-width: 1200px') !== false
            && ($r['decl']['transition'] ?? '') === 'none';
    }));

// Сдвиг translate(-50%) центрирует «таблетку» от 1200px. Правило
// «Уменьшить движение» стояло без условия на ширину и сдвигало панель влево
// на полширины и на телефоне, и на планшете (стенд 08.12.2026, «меньше
// движения» включено: 390×844 — панель от −179 до 195px, половина за краем;
// 1024×768 — ряд кнопок от −414px).
$bad = [];
foreach ($macRules as $r) {
    if (!isset($r['decl']['transform'])) continue;
    foreach ($r['selectors'] as $sel) {
        if (preg_match('/\.toolbar-row--selection(\.is-yielding)?$/', $sel)
            && strpos($r['media'], 'min-width: 1200px') === false) {
            $bad[] = $sel . ' @media(' . $r['media'] . ')';
        }
    }
}
check('сдвиг панели в core-mac.css — только от 1200px (на телефоне и планшете её место задают другие слои)',
    !$bad, implode('; ', $bad));

echo "── Кнопка «Наверх» уступает раскрытому списку\n";
// Стенд 08.12.2026, 390×844: «Status RK», раскрытый у низа экрана, — круглая
// кнопка «Наверх» лежала на последней строке и закрывала её число. Класс
// is-yielding ставит тот же selection-dock.js; правило живёт рядом с
// .scroll-to-top.show во встроенных стилях главной.
preg_match_all('~<style[^>]*>(.*?)</style>~s', $tpl, $styleBlocks);
$tplRules = css_rules(implode("\n", $styleBlocks[1]));
$anyMedia = static function ($m) { return strpos($m, 'prefers-') === false; };
$btnShow = last_decl($tplRules, '.scroll-to-top.show', 'opacity', $anyMedia);
check('у кнопки «Наверх» есть видимое состояние .show (иначе проверка ниже ни о чём)', $btnShow === '1', $btnShow);
check('ушедшая кнопка прозрачна и не ловит нажатия',
    last_decl($tplRules, '.scroll-to-top.show.is-yielding', 'opacity', $anyMedia) === '0'
    && last_decl($tplRules, '.scroll-to-top.show.is-yielding', 'visibility', $anyMedia) === 'hidden'
    && last_decl($tplRules, '.scroll-to-top.show.is-yielding', 'pointer-events', $anyMedia) === 'none');
$dockJs = (string)file_get_contents($ROOT . '/assets/js/modules/selection-dock.js');
check('selection-dock.js следит и за кнопкой #scrollToTop', strpos($dockJs, "'#scrollToTop'") !== false);

echo "── Модуль подключён\n";
require_once $ROOT . '/includes/AssetBundles.php';
$sync = AssetBundles::files('dashboard.sync.js');
$posDock = array_search('assets/js/modules/selection-dock.js', $sync, true);
$posSel = array_search('assets/js/modules/dashboard-selection.js', $sync, true);
$posMain = array_search('assets/js/modules/dashboard-main.js', $sync, true);
check('selection-dock.js в бандле главной, до dashboard-main.js',
    $posDock !== false && $posMain !== false && $posDock < $posMain, var_export($posDock, true));
check('…и после dashboard-selection.js (рядом с хозяином панели)',
    $posDock !== false && $posSel !== false && $posDock > $posSel);
$mainJs = (string)file_get_contents($ROOT . '/assets/js/modules/dashboard-main.js');
check('dashboard-main.js запускает DashboardSelectionDock.init()',
    strpos($mainJs, 'window.DashboardSelectionDock.init()') !== false);

echo "\n";
if ($failures > 0) {
    echo "ПРОВАЛ: $failures (пройдено $passed)\n";
    exit(1);
}
echo "OK: $passed проверок\n";
exit(0);
