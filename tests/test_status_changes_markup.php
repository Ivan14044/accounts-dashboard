<?php
/**
 * Тест: «Что изменилось с прошлого захода» собрано целиком — страница отдаёт
 * числа по статусам, разметка строки на месте, модуль подключён, запущен и
 * получает числа после каждого обновления счётчиков.
 *
 * Зачем: модуль живёт в шести местах (config-script.php, dashboard.php,
 * status-changes.js, dashboard-refresh.js, dashboard-main.js, манифест
 * бандлов). Выпадет любое — функция молча выключится или начнёт врать: без
 * чисел со страницы скрытые карточки считались бы нулём, без вызова из
 * обновления значки застыли бы на числах первой загрузки. Логику стережёт
 * tests/status-changes.test.cjs.
 *
 * Запуск:  php tests/test_status_changes_markup.php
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

function src(string $rel): string {
    global $ROOT;
    $path = $ROOT . '/' . $rel;
    if (!is_file($path)) {
        throw new RuntimeException("нет файла $rel");
    }
    return (string)file_get_contents($path);
}

echo "── Числа со страницы\n";
// Рендерим партиал как есть: статусы с числовыми именами ('1', '2') не
// должны превратить объект в JSON-массив — тогда имена статусов потерялись бы.
$csrfToken = 't';
$currentTable = 'accounts_2';
$byStatus = ['0' => 3, '1' => 5, 'sold' => 7, '' => 2];
$totals = ['all' => 17];
ob_start();
include $ROOT . '/templates/partials/dashboard/config-script.php';
$html = (string)ob_get_clean();
$json = preg_match('~__DASHBOARD_CONFIG__ = (\{.*\});~s', $html, $m) ? json_decode($m[1], true) : null;
$raw = isset($m[1]) ? $m[1] : '';
check('конфиг страницы разбирается', is_array($json));
check('statusCounts — объект с именами статусов', strpos($raw, '"statusCounts":{') !== false
    && is_array($json) && isset($json['statusCounts']) && $json['statusCounts'] === ['0' => 3, '1' => 5, 'sold' => 7, '' => 2],
    $raw);
check('totalAll — «Всего аккаунтов»', is_array($json) && isset($json['totalAll']) && $json['totalAll'] === 17);

unset($byStatus, $totals);
ob_start();
include $ROOT . '/templates/partials/dashboard/config-script.php';
$html = (string)ob_get_clean();
check('без чисел страница не падает и отдаёт пустой объект', strpos($html, '"statusCounts":{}') !== false, $html);

echo "── Разметка и модуль\n";
$template = src('templates/dashboard.php');
$module   = src('assets/js/modules/status-changes.js');
// С 06.12.2026 строки «С прошлого просмотра … изменились N статусов» и кнопки
// «Отметить просмотренным» нет — владелец: «они просто занимают лишнее
// пространство». Значки «+12 / −3» у статусов (колонка, карточки) остались.
foreach (['statusChanges', 'statusChangesText', 'statusChangesSeen'] as $id) {
    check("в шаблоне нет #{$id}", strpos($template, 'id="' . $id . '"') === false);
    check("модуль не ищет #{$id}", strpos($module, "'" . $id . "'") === false);
}
check('в шаблоне нет «Отметить просмотренным»', strpos($template, 'Отметить просмотренным') === false);
check('значки по-прежнему уходят в колонку (событие dashboard:status-changes)',
    strpos($module, "'dashboard:status-changes'") !== false);
check('модуль без innerHTML', strpos($module, 'innerHTML') === false);
check('модуль берёт числа со страницы, а не с экрана', strpos($module, 'cfg.statusCounts') !== false);

echo "── Вид (поломки, найденные на стенде 05.12.2026)\n";
$css = src('assets/css/core-components.css');
// Значок под числом поднимал число, и числа в ряду карточек стояли на разной высоте
check('значок встаёт в строку с числом (.stat-value-row)',
    strpos($module, "'stat-value-row'") !== false
    && preg_match('/^\.stat-value-row\s*\{[^}]*display\s*:\s*flex/m', $css) === 1);
check('строку с числом прижимает к низу карточки она сама, а не число',
    strpos($css, '.stats-grid .stat-card[data-status] .stat-value-row { margin-top: auto; }') !== false);
check('стилей убранной строки нет', strpos($css, '.status-changes') === false);
// Число всех аккаунтов при колонке (от 1200px) уже стоит в заголовке «где я»
// (#viewCaption), карточка его повторяла. Ниже 1200px заголовок числа не
// показывает — там карточка остаётся единственным местом с общим числом.
$mac = src('assets/css/core-mac.css');
check('«Всего аккаунтов» прячется там же, где карточки статусов (колонка от 1200px)',
    preg_match('~#statsRow \.stat-card\[data-card\^="status:"\]\s*\{ display: none !important; \}\s*'
        . '(?:/\*.*?\*/\s*)?html\.mac-ui #statsRow \.stat-card\[data-card="total"\]\s*\{ display: none !important; \}~s', $mac) === 1);

echo "── Подключение\n";
require_once $ROOT . '/includes/AssetBundles.php';
$sync = AssetBundles::all()['dashboard.sync.js'];
check('модуль в бандле dashboard.sync.js', in_array('assets/js/modules/status-changes.js', $sync, true));
check('модуль запускается из dashboard-main.js',
    strpos(src('assets/js/modules/dashboard-main.js'), 'window.DashboardStatusChanges.init()') !== false);
$refresh = src('assets/js/modules/dashboard-refresh.js');
$apply = substr($refresh, (int)strpos($refresh, 'function applyStatsToDom'), 3000);
check('после обновления счётчиков модуль получает новые числа',
    strpos($apply, 'DashboardStatusChanges.update(data.byStatus') !== false);

echo "\n";
if ($failures > 0) {
    echo "ПРОВАЛ: $failures (пройдено $passed)\n";
    exit(1);
}
echo "OK: $passed проверок\n";
exit(0);
