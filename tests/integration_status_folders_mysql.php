<?php
/**
 * Папки статусов: хранение и защита от одновременной правки на РЕАЛЬНОМ MySQL
 * (includes/StatusFoldersStore.php).
 *
 * Зачем (06.12.2026). Папки общие для всех в панели: два человека могут
 * поправить их почти одновременно. Без версии второй молча затёр бы правку
 * первого. Здесь проверяется, что:
 *   - чтение без таблицы настроек не падает и не создаёт её (колонка рисуется
 *     на каждом заходе — DDL там не место);
 *   - запись с устаревшей версией не пишет ничего и отдаёт текущее состояние;
 *   - у каждой таблицы аккаунтов свои папки;
 *   - битая строка в базе даёт пустые папки, а не ошибку;
 *   - строки других настроек (trash_retention у того же __system__) целы.
 *
 * Без TEST_DB_* тест тихо скипается (exit 0). Запуск — как в шапке
 * tests/integration_undo_mysql.php, только имя файла другое.
 */

$host = getenv('TEST_DB_HOST');
if (!$host) {
    echo "SKIP: TEST_DB_HOST не задан — интеграционный тест пропущен\n";
    exit(0);
}
$dbUser = getenv('TEST_DB_USER') ?: 'root';
$dbPass = getenv('TEST_DB_PASS') ?: '';
$dbName = getenv('TEST_DB_NAME') ?: 'undodb';
$dbPort = (int)(getenv('TEST_DB_PORT') ?: 3306);

mysqli_report(MYSQLI_REPORT_OFF);
require_once __DIR__ . '/../includes/StatusFoldersStore.php';

$mysqli = new mysqli($host, $dbUser, $dbPass, $dbName, $dbPort);
if ($mysqli->connect_errno) {
    fwrite(STDERR, "FAIL: не удалось подключиться к MySQL: {$mysqli->connect_error}\n");
    exit(1);
}
$mysqli->set_charset('utf8mb4');

$failures = 0;
$passed   = 0;

function ok(string $name, bool $cond, string $detail = ''): void {
    global $failures, $passed;
    if ($cond) { $passed++; echo "  ✓ $name\n"; }
    else       { $failures++; fwrite(STDERR, "  ✗ $name" . ($detail !== '' ? " — $detail" : '') . "\n"); }
}

function scalar(mysqli $db, string $sql) {
    $res = $db->query($sql);
    $row = $res ? $res->fetch_row() : null;
    return $row ? $row[0] : null;
}

$mysqli->query('DROP TABLE IF EXISTS `user_settings`');

echo "── Чтение без таблицы настроек\n";
$state = StatusFoldersStore::load($mysqli, 'accounts');
ok('пустые папки, версия 0', $state === ['version' => 0, 'folders' => []], json_encode($state));
ok('таблица при чтении не создаётся', scalar($mysqli, "SHOW TABLES LIKE 'user_settings'") === null);

echo "── Первая запись\n";
$f1 = StatusFolders::normalize([['id' => 'farm', 'name' => 'Фермы', 'statuses' => ['farm_1', 'farm_2']]]);
$saved = StatusFoldersStore::save($mysqli, 'accounts', $f1, 0);
ok('версия стала 1', $saved['version'] === 1, json_encode($saved));
$back = StatusFoldersStore::load($mysqli, 'accounts');
ok('прочитано то же самое', $back === ['version' => 1, 'folders' => $f1], json_encode($back, JSON_UNESCAPED_UNICODE));
ok('кириллица в базе как есть',
    strpos((string)scalar($mysqli, "SELECT setting_value FROM user_settings WHERE setting_type = 'status_folders:accounts'"), 'Фермы') !== false);
ok('хозяин строки — __system__',
    scalar($mysqli, "SELECT username FROM user_settings WHERE setting_type = 'status_folders:accounts'") === '__system__');

echo "── Одновременная правка\n";
$f2 = StatusFolders::normalize([['id' => 'farm', 'name' => 'Фермы', 'statuses' => ['farm_1']]]);
$saved2 = StatusFoldersStore::save($mysqli, 'accounts', $f2, 1);
ok('правка со свежей версией прошла — версия 2', $saved2['version'] === 2);
$conflict = null;
try {
    StatusFoldersStore::save($mysqli, 'accounts', StatusFolders::normalize([['name' => 'Чужое', 'statuses' => []]]), 1);
} catch (StatusFoldersConflict $c) {
    $conflict = $c;
}
ok('правка с устаревшей версией — конфликт', $conflict !== null);
ok('в конфликте — текущее состояние', $conflict !== null && $conflict->state === ['version' => 2, 'folders' => $f2],
    $conflict ? json_encode($conflict->state, JSON_UNESCAPED_UNICODE) : '');
ok('после конфликта в базе прежнее', StatusFoldersStore::load($mysqli, 'accounts') === ['version' => 2, 'folders' => $f2]);
$conflict0 = null;
try {
    StatusFoldersStore::save($mysqli, 'accounts', [], 0);
} catch (StatusFoldersConflict $c) {
    $conflict0 = $c;
}
ok('«папок ещё не было» при уже сохранённых — тоже конфликт', $conflict0 !== null);
ok('транзакция не висит: следующая запись проходит', StatusFoldersStore::save($mysqli, 'accounts', [], 2)['version'] === 3);
ok('пустой список папок сохраняется (все удалены)', StatusFoldersStore::load($mysqli, 'accounts') === ['version' => 3, 'folders' => []]);

echo "── Таблицы раздельно\n";
StatusFoldersStore::save($mysqli, 'accounts_2', StatusFolders::normalize([['id' => 'x', 'name' => 'X', 'statuses' => ['a']]]), 0);
ok('у accounts_2 свои папки', count(StatusFoldersStore::load($mysqli, 'accounts_2')['folders']) === 1);
ok('accounts не задета', StatusFoldersStore::load($mysqli, 'accounts')['version'] === 3);

echo "── Соседи и битые данные\n";
$mysqli->query("INSERT INTO user_settings (username, setting_type, setting_value) VALUES ('__system__', 'trash_retention', '{\"enabled\":true,\"days\":30}')");
StatusFoldersStore::save($mysqli, 'accounts', [], 3);
ok('настройки корзины у того же __system__ не тронуты',
    scalar($mysqli, "SELECT setting_value FROM user_settings WHERE setting_type = 'trash_retention'") === '{"enabled":true,"days":30}');
$mysqli->query("UPDATE user_settings SET setting_value = '{oops' WHERE setting_type = 'status_folders:accounts_2'");
ok('битая строка — пустые папки без ошибки', StatusFoldersStore::load($mysqli, 'accounts_2') === ['version' => 0, 'folders' => []]);
$mysqli->query("UPDATE user_settings SET setting_value = 'null' WHERE setting_type = 'status_folders:accounts_2'");
$conflictBroken = null;
try {
    StatusFoldersStore::save($mysqli, 'accounts_2', [], 5);
} catch (StatusFoldersConflict $c) {
    $conflictBroken = $c;
}
ok('по битой строке пишется только с версией 0', $conflictBroken !== null
    && StatusFoldersStore::save($mysqli, 'accounts_2', [], 0)['version'] === 1);

echo "── Значок и цвет папки (с 06.12.2026)\n";
$looked = StatusFolders::normalize([
    ['id' => 'tel', 'name' => 'Регистрация телефоны', 'statuses' => ['a', 'b'], 'icon' => 'phone', 'color' => 'rose'],
    ['id' => 'pl', 'name' => 'Обычная', 'statuses' => ['c']],
]);
$v = StatusFoldersStore::load($mysqli, 'accounts')['version'];
StatusFoldersStore::save($mysqli, 'accounts', $looked, $v);
$back = StatusFoldersStore::load($mysqli, 'accounts');
ok('значок и цвет пережили запись в базу и чтение', $back['folders'] === $looked
    && $back['folders'][0]['icon'] === 'phone' && $back['folders'][0]['color'] === 'rose', json_encode($back, JSON_UNESCAPED_UNICODE));
ok('у обычной папки в базе нет лишних ключей',
    strpos((string)scalar($mysqli, "SELECT setting_value FROM user_settings WHERE setting_type = 'status_folders:accounts'"), '"id":"pl","name":"Обычная","statuses":["c"]}') !== false);

echo "── Без подключения\n";
ok('load без базы — пусто, не исключение', StatusFoldersStore::load(null, 'accounts') === ['version' => 0, 'folders' => []]);

$mysqli->query('DROP TABLE IF EXISTS `user_settings`');
echo "\n" . ($failures === 0 ? "OK" : "FAIL") . ": {$passed} прошло, {$failures} упало\n";
exit($failures === 0 ? 0 : 1);
