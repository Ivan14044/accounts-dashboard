<?php
/**
 * Тест: окно «Найти по списку» собрано целиком — разметка, скрипт,
 * подключение и маршрут сервера ссылаются друг на друга, и окно ничего не
 * меняет в данных.
 *
 * Зачем: окно живёт в пяти файлах (шаблон, модуль, манифест бандлов,
 * dashboard-main.js, api/routes/accounts.php). Переименуй id в шаблоне —
 * модуль молча выключится (init() выходит, если элементов нет). Логику
 * разбора и сопоставления стережёт tests/test_pasted_list_matcher.php, поиск
 * в базе — tests/integration_find_by_list_mysql.php.
 *
 * Запуск:  php tests/test_find_by_list_markup.php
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

$template = src('templates/dashboard.php');
$module   = src('assets/js/modules/find-by-list.js');
$main     = src('assets/js/modules/dashboard-main.js');
$routes   = src('api/routes/accounts.php');

require_once $ROOT . '/includes/AssetBundles.php';
$sync = AssetBundles::all()['dashboard.sync.js'];

echo "── Разметка и скрипт\n";
foreach (['findByListModal', 'findByListText', 'findByListResult', 'findByListSubmit', 'findByListSelect'] as $id) {
    check("в шаблоне есть #{$id}", substr_count($template, 'id="' . $id . '"') === 1);
    check("модуль ищет #{$id}", strpos($module, "getElementById('" . $id . "')") !== false);
}
// Главная кнопка у окна одна и есть сразу: «Найти», а после поиска с
// найденными — «Отметить найденные» (до 06.12.2026 главной не было вовсе)
check('«Найти» — главная кнопка до первого поиска',
    preg_match('~class="btn btn-primary" id="findByListSubmit"~', $template) === 1);
check('после поиска главной становится «Отметить найденные»',
    preg_match("~function syncPrimary\(\)[^}]*toggle\('btn-primary', !selecting\)[^}]*toggle\('btn-outline-secondary', selecting\)~s", $module) === 1
    && substr_count($module, 'syncPrimary();') >= 3);
// «Найти» на время поиска disabled — фокус падал на <body>, Esc переставал
// закрывать окно (так было и до 06.12.2026)
check('после поиска фокус возвращается в окно',
    preg_match('~finally\s*\{[^}]*keepFocus\(\);~', $module) === 1);
check('кнопка открывает окно', preg_match('/id="findByListBtn"[^>]*data-bs-target="#findByListModal"/s', $template) === 1);
check('у окна есть заголовок для чтения с экрана', strpos($template, 'aria-labelledby="findByListTitle"') !== false
    && strpos($template, 'id="findByListTitle"') !== false);
check('итог объявляется читалке экрана', preg_match('/id="findByListResult"[^>]*aria-live="polite"/', $template) === 1);

echo "── Подключение\n";
$pos = array_search('assets/js/modules/find-by-list.js', $sync, true);
$posSel = array_search('assets/js/modules/dashboard-selection.js', $sync, true);
check('модуль в бандле dashboard.sync.js', $pos !== false);
check('модуль после dashboard-selection.js', $pos !== false && $posSel !== false && $pos > $posSel);
check('модуль запускается из dashboard-main.js', strpos($main, 'window.DashboardFindByList.init()') !== false);
check('маршрут на сервере есть', strpos($routes, "\$router->post('/accounts/find-by-list'") !== false);
check('модуль ходит именно на него', strpos($module, "'/api/accounts/find-by-list'") !== false);

echo "── Окно только ищет и отмечает\n";
$route = substr($routes, (int)strpos($routes, "'/accounts/find-by-list'"), 2500);
check('сервер проверяет CSRF', strpos($route, 'Validator::validateCsrfToken') !== false);
check('сервер только ищет (findByPastedList, без записи)', strpos($route, 'findByPastedList(') !== false
    && !preg_match('/update|delete|insert|applyStatusPlan/i', $route));
check('окно не зовёт меняющие данные адреса',
    !preg_match('/status_update\.php|delete\.php|bulk_update_field\.php|mass_transfer\.php/', $module));
check('«Отметить найденные» заменяет отметку, а не добавляет', strpos($module, 'set.clear()') !== false
    && strpos($module, 'setSelectedAllFiltered(false)') !== false);
check('тексты строк — через textContent, без innerHTML', strpos($module, 'innerHTML') === false);
check('тосты только через window.Toast', !preg_match('/(?<![.\w])Toast\.(success|error|warning|info)\(/', $module));

echo "\n";
if ($failures > 0) {
    echo "ПРОВАЛ: $failures (пройдено $passed)\n";
    exit(1);
}
echo "OK: $passed проверок\n";
exit(0);
