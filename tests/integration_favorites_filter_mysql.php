<?php
/**
 * «Только избранные»: подсчёт и удаление «всем по фильтру» на РЕАЛЬНОМ MySQL.
 *
 * Зачем (воспроизведено на стенде 05.12.2026). Условие фильтра избранного —
 * подзапрос со своим WHERE (FilterBuilder::favoritesExistsClause). Подсчёт
 * строк (getAccountsCount) и удаление/восстановление по фильтру снимали
 * ведущее «WHERE» заменой КАЖДОГО «WHERE » на пусто — и вырезали его же
 * внутри подзапроса. MySQL отвечал синтаксической ошибкой:
 *   - на главной с галочкой «Только избранные» обновление таблицы
 *     (refresh.php?light=1 — им идёт каждое обновление с 15.11.2026)
 *     отдавало 500 «Failed to refresh data»;
 *   - «Удалить все по фильтру» с той же галочкой падало с той же ошибкой.
 * Теперь ведущее слово снимает FilterBuilder::whereBody(), подзапрос цел.
 * Чистую функцию стережёт tests/test_where_body.php, этот тест — сам SQL.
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

$_SESSION = ['username' => 'tester'];
mysqli_report(MYSQLI_REPORT_OFF);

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

function dropAll(mysqli $db): void {
    foreach (array('account_favorites', 'account_history', 'user_actions', 'accounts') as $t) {
        $db->query("DROP TABLE IF EXISTS `$t`");
    }
}

dropAll($mysqli);
$mysqli->query("CREATE TABLE accounts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    login VARCHAR(255) NOT NULL DEFAULT '',
    status VARCHAR(100) NOT NULL DEFAULT '',
    updated_at TIMESTAMP NULL DEFAULT NULL,
    deleted_at TIMESTAMP NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$mysqli->query("CREATE TABLE account_favorites (
    user_id VARCHAR(255) NOT NULL,
    account_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$values = array();
for ($i = 1; $i <= 10; $i++) {
    $values[] = "('user$i', 'new')";
}
$mysqli->query("INSERT INTO accounts (login, status) VALUES " . implode(',', $values));
// Избранное tester — 2, 4, 6; у другого пользователя — 3 (его трогать нельзя)
$mysqli->query("INSERT INTO account_favorites (user_id, account_id) VALUES
    ('tester', 2), ('tester', 4), ('tester', 6), ('other', 3)");

require_once __DIR__ . '/../includes/AccountsService.php';

echo "«Только избранные» (MySQL " . $mysqli->server_info . "):\n";

$svc = new AccountsService('accounts');
AuditLogger::getInstance(); // миграция журнала — до операций

$filter = $svc->createFilterFromRequest(array('favorites_only' => '1'));

$count = null;
$countError = '';
try {
    $count = $svc->getAccountsCount($filter);
} catch (Throwable $e) {
    $countError = $e->getMessage();
}
ok('подсчёт строк с фильтром избранного не падает', $countError === '', $countError);
ok('подсчёт видит ровно избранное этого пользователя (3)', $count === 3, 'получили: ' . var_export($count, true));

$deleted = null;
$deleteError = '';
try {
    $deleted = $svc->deleteAccountsByFilter($svc->createFilterFromRequest(array('favorites_only' => '1')));
} catch (Throwable $e) {
    $deleteError = $e->getMessage();
}
ok('«удалить все по фильтру» с избранным не падает', $deleteError === '', $deleteError);
ok('в корзину ушли ровно 3 аккаунта', $deleted === 3, 'получили: ' . var_export($deleted, true));

$inTrash = array();
$res = $mysqli->query("SELECT id FROM accounts WHERE deleted_at IS NOT NULL ORDER BY id");
while ($res && ($row = $res->fetch_row())) {
    $inTrash[] = (int)$row[0];
}
ok('в корзине именно 2, 4, 6 — чужое избранное (3) не тронуто', $inTrash === array(2, 4, 6), 'в корзине: ' . implode(',', $inTrash));

$actionId = (int)scalar($mysqli, "SELECT MAX(id) FROM user_actions WHERE action_type = 'delete'");
$logged = (int)scalar($mysqli, "SELECT COUNT(*) FROM account_history WHERE action_id = $actionId AND field_name = 'deleted_at'");
ok('журнал записал столько же строк, сколько реально удалено', $logged === 3, "строк: $logged");

dropAll($mysqli);

echo "\n$passed passed, $failures failed\n";
exit($failures > 0 ? 1 : 0);
