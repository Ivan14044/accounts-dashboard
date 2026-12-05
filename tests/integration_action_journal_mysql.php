<?php
/**
 * Журнал действий: список операций и отмена НЕ последней — тест на РЕАЛЬНОМ MySQL.
 * Путь: AccountsService::applyStatusPlan() → AuditLogger → UndoService::listActions()
 * и UndoService::undoAction() по id из середины списка.
 *
 * Что стережёт:
 *   - список: новые сверху, листание через before, has_more честный;
 *   - в список попадает только текущая таблица и только свой вход в базу;
 *   - имя входа в базу в строках списка не уходит в браузер;
 *   - отмена операции, после которой были другие: возвращаются только
 *     строки, которые с тех пор никто не трогал; строки, изменённые более
 *     поздней операцией, пропускаются и считаются в skipped_conflict;
 *   - более поздняя операция после этого цела и сама остаётся отменяемой;
 *   - после отмены строка в списке помечена «отменено», кнопки у неё нет,
 *     сама отмена появилась сверху и не отменяется;
 *   - повторная отмена того же — отказ.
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

function statuses(mysqli $db, int $from, int $to): string {
    return (string)scalar($db, "SELECT GROUP_CONCAT(DISTINCT status ORDER BY status) FROM accounts WHERE id BETWEEN $from AND $to");
}

$mysqli->query("DROP TABLE IF EXISTS accounts");
$mysqli->query("DROP TABLE IF EXISTS account_history");
$mysqli->query("DROP TABLE IF EXISTS user_actions");
$mysqli->query("CREATE TABLE accounts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    login VARCHAR(255) NOT NULL DEFAULT '',
    status VARCHAR(100) NOT NULL DEFAULT '',
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at TIMESTAMP NULL DEFAULT NULL,
    INDEX idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$values = [];
for ($i = 1; $i <= 300; $i++) {
    $values[] = "('user$i', 'new')";
}
$mysqli->query("INSERT INTO accounts (login, status) VALUES " . implode(',', $values));

require_once __DIR__ . '/../includes/AccountsService.php';
require_once __DIR__ . '/../includes/UndoService.php';

echo "Журнал действий (MySQL " . $mysqli->server_info . "):\n";

$svc = new AccountsService('accounts');
AuditLogger::getInstance(); // миграция журнала

// Три операции подряд: A (1..100 → sold), B (51..100 → used), C (101..150 → vip)
$a = $svc->applyStatusPlan($svc->planStatusChangeByIds(range(1, 100), 'sold'), 'sold');
$b = $svc->applyStatusPlan($svc->planStatusChangeByIds(range(51, 100), 'used'), 'used');
$c = $svc->applyStatusPlan($svc->planStatusChangeByIds(range(101, 150), 'vip'), 'vip');
$idA = (int)$a['action_id'];
$idB = (int)$b['action_id'];
$idC = (int)$c['action_id'];
ok('три операции — три действия', $idA > 0 && $idB > $idA && $idC > $idB, "A=$idA B=$idB C=$idC");

// Чужое: другой вход в базу и другая таблица — в список не попадают
$mysqli->query("INSERT INTO user_actions (username, action_type, table_name, description, affected_count)
                VALUES ('other@host', 'update_status', 'accounts', 'чужое', 5),
                       ('tester', 'update_status', 'accounts_b', 'другая таблица', 7)");

$undo = new UndoService();

echo "── список\n";
$page = $undo->listActions('tester', 'accounts', 2);
$ids = array_map(function ($r) { return $r['id']; }, $page['actions']);
ok('первая страница — два самых новых, новые сверху', $ids === [$idC, $idB], json_encode($ids));
ok('есть ещё (has_more)', $page['has_more'] === true);
$page2 = $undo->listActions('tester', 'accounts', 2, $idB);
$ids2 = array_map(function ($r) { return $r['id']; }, $page2['actions']);
ok('вторая страница — остальное', $ids2 === [$idA], json_encode($ids2));
ok('больше нет (has_more = false)', $page2['has_more'] === false);
$all = $undo->listActions('tester', 'accounts', 50);
$descs = array_map(function ($r) { return $r['description']; }, $all['actions']);
ok('чужой вход в базу в список не попал', !in_array('чужое', $descs, true));
ok('другая таблица в список не попала', !in_array('другая таблица', $descs, true));
ok('имени входа в строках нет', !array_key_exists('username', $all['actions'][0]));
ok('у всех трёх есть кнопка «Отменить»', count(array_filter($all['actions'], function ($r) { return $r['can_undo']; })) === 3);
$now = $undo->databaseNow();
ok('время базы отдаётся в формате Y-m-d H:i:s', is_string($now) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $now) === 1, (string)$now);

echo "── отмена операции из середины (после неё были другие)\n";
$report = $undo->undoAction($idA, 'tester');
ok('вернулись 50 строк, которые после A никто не трогал', $report['reverted'] === 50, "reverted={$report['reverted']}");
ok('50 строк, изменённых операцией B, пропущены как конфликт', $report['skipped_conflict'] === 50, "skipped_conflict={$report['skipped_conflict']}");
ok('1..50 снова «new»', statuses($mysqli, 1, 50) === 'new', statuses($mysqli, 1, 50));
ok('51..100 остались «used» — правка B цела', statuses($mysqli, 51, 100) === 'used', statuses($mysqli, 51, 100));
ok('101..150 остались «vip» — операция C цела', statuses($mysqli, 101, 150) === 'vip', statuses($mysqli, 101, 150));

$after = $undo->listActions('tester', 'accounts', 50);
$byId = [];
foreach ($after['actions'] as $r) {
    $byId[$r['id']] = $r;
}
$top = $after['actions'][0];
ok('сверху появилась сама отмена', $top['action_type'] === 'undo' && $top['id'] > $idC, json_encode($top, JSON_UNESCAPED_UNICODE));
ok('отмену саму отменить нельзя', $top['can_undo'] === false);
ok('A помечена «отменено»', isset($byId[$idA]) && $byId[$idA]['undone'] === true && $byId[$idA]['can_undo'] === false);
ok('у A есть ссылка на свою отмену', isset($byId[$idA]) && $byId[$idA]['undo_action_id'] === $top['id']);
ok('B и C по-прежнему можно отменить', $byId[$idB]['can_undo'] === true && $byId[$idC]['can_undo'] === true);

$threw = false;
try {
    $undo->undoAction($idA, 'tester');
} catch (Throwable $e) {
    $threw = true;
}
ok('повторная отмена A — отказ', $threw);

echo "── после этого отменяется и B\n";
$reportB = $undo->undoAction($idB, 'tester');
ok('B вернула свои 50 строк', $reportB['reverted'] === 50, "reverted={$reportB['reverted']}");
ok('51..100 вернулись в «sold» (состояние после A, как и было до B)', statuses($mysqli, 51, 100) === 'sold', statuses($mysqli, 51, 100));

echo "\n";
if ($failures > 0) {
    fwrite(STDERR, "ПРОВАЛ: $failures (пройдено $passed)\n");
    exit(1);
}
echo "OK: $passed проверок\n";
exit(0);
