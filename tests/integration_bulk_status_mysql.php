<?php
/**
 * Массовая смена статуса «с расчётом»: тест на РЕАЛЬНОМ MySQL.
 * Путь: AccountsService::planStatusChangeBy*() → applyStatusPlan() →
 * AuditLogger → UndoService.
 *
 * Что стережёт:
 *   - большая операция (больше 1000 строк) — ОДНО действие в списке действий,
 *     то есть одна отмена. Раньше окно резало выбор на запросы по 1000, и
 *     каждый становился отдельным действием;
 *   - строки, которые уже стоят в целевом статусе, не трогаются: у них не
 *     сдвигается дата правки и они не попадают в число «изменено»;
 *   - 'Sold' → 'sold' — это изменение (коллация базы склеила бы их);
 *   - строки в корзине и несуществующие id считаются отдельно и не меняются;
 *   - «по фильтру» меняется ровно то, что посчитано, а отпечаток ловит
 *     строку, попавшую под фильтр между показом числа и применением;
 *   - сбой журнала — статус НЕ меняется, в журнале не остаётся обрывков;
 *   - сбой самого UPDATE — журнал этой операции вычищается целиком.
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

// 1..1200 — new, 1201..1300 — sold (уже в цели), 1301..1400 — Sold (регистр!),
// 1401..1500 — used. id 5 и 6 лежат в корзине.
$values = [];
for ($i = 1; $i <= 1500; $i++) {
    $st = $i <= 1200 ? 'new' : ($i <= 1300 ? 'sold' : ($i <= 1400 ? 'Sold' : 'used'));
    $values[] = "('user$i', '$st', '2026-01-01 00:00:00')";
}
$mysqli->query("INSERT INTO accounts (login, status, updated_at) VALUES " . implode(',', $values));
$mysqli->query("UPDATE accounts SET deleted_at = '2026-02-01 00:00:00', updated_at = '2026-01-01 00:00:00' WHERE id IN (5, 6)");

require_once __DIR__ . '/../includes/AccountsService.php';
require_once __DIR__ . '/../includes/UndoService.php';

echo "Смена статуса с расчётом (MySQL " . $mysqli->server_info . "):\n";

$svc = new AccountsService('accounts');
AuditLogger::getInstance(); // миграция журнала

// ── 1. Выбранные, больше 1000 строк, одним действием ─────────────────────
echo "── выбранные: 1500 строк + несуществующий id\n";
$ids = range(1, 1500);
$ids[] = 99999;
$plan = $svc->planStatusChangeByIds($ids, 'sold');
ok('запрошено 1501', $plan['requested'] === 1501, "requested={$plan['requested']}");
ok('не найдено 3 (двое в корзине, один не существует)', $plan['missing'] === 3, "missing={$plan['missing']}");
ok('уже в «sold» ровно 100 (регистр «Sold» не считается)', $plan['already'] === 100, "already={$plan['already']}");
ok('изменятся 1398', $plan['change'] === 1398, "change={$plan['change']}");

$actionsBefore = (int)scalar($mysqli, "SELECT COUNT(*) FROM user_actions");
$res = $svc->applyStatusPlan($plan, 'sold');
$actionsAfter = (int)scalar($mysqli, "SELECT COUNT(*) FROM user_actions");
ok('изменено ровно 1398', $res['changed'] === 1398, "changed={$res['changed']}");
ok('ОДНО действие на всю пачку (одна отмена)', $actionsAfter - $actionsBefore === 1, 'действий: ' . ($actionsAfter - $actionsBefore));
$actionId = (int)$res['action_id'];
ok('id действия вернулся', $actionId > 0);
$hist = (int)scalar($mysqli, "SELECT COUNT(*) FROM account_history WHERE action_id = $actionId");
ok('в истории по строке на каждый изменённый', $hist === 1398, "строк: $hist");
$aff = (int)scalar($mysqli, "SELECT affected_count FROM user_actions WHERE id = $actionId");
ok('в списке действий число совпадает', $aff === 1398, "affected_count=$aff");
$desc = (string)scalar($mysqli, "SELECT description FROM user_actions WHERE id = $actionId");
ok('подпись действия говорит, откуда ушли строки', strpos($desc, '«new» 1198') !== false && strpos($desc, '1398 акк.') !== false, $desc);
$touched = (int)scalar($mysqli, "SELECT COUNT(*) FROM accounts WHERE id BETWEEN 1201 AND 1300 AND updated_at <> '2026-01-01 00:00:00'");
ok('уже стоявшим в «sold» дату правки не сдвинули', $touched === 0, "сдвинуто: $touched");
$trash = (string)scalar($mysqli, "SELECT GROUP_CONCAT(status ORDER BY id) FROM accounts WHERE id IN (5, 6)");
ok('строки в корзине не тронуты', $trash === 'new,new', $trash);
$sold = (int)scalar($mysqli, "SELECT COUNT(*) FROM accounts WHERE BINARY status = 'sold'");
ok('все 1498 живых теперь ровно «sold»', $sold === 1498, "sold=$sold");

// Отмена штатным механизмом: одним действием возвращается всё
$undo = new UndoService();
$last = $undo->getLastUndoableAction('tester');
ok('последнее действие — эта пачка', $last && (int)$last['id'] === $actionId);
$undo->undoAction($actionId, 'tester');
$back = (string)scalar($mysqli, "SELECT CONCAT(
    SUM(BINARY status = 'new'), '/', SUM(BINARY status = 'Sold'), '/', SUM(BINARY status = 'used'), '/', SUM(BINARY status = 'sold'))
    FROM accounts");
ok('одна отмена вернула всё: new 1200, Sold 100, used 100, sold 100', $back === '1200/100/100/100', $back);

// ── 2. По фильтру + отпечаток ────────────────────────────────────────────
echo "── по фильтру\n";
$filter = $svc->createFilterFromRequest(['status' => ['new']]);
$planA = $svc->planStatusChangeByFilter($filter, 'archived');
ok('по фильтру «new» — 1198 живых (корзина не в счёт)', $planA['change'] === 1198 && $planA['missing'] === 0, "change={$planA['change']}");
$fromNew = isset($planA['from'][0]) ? $planA['from'][0] : null;
ok('разбивка: все из «new»', $fromNew && $fromNew['status'] === 'new' && $fromNew['count'] === 1198);

// Пока окно открыто, кто-то перевёл ещё одну строку в «new»
$mysqli->query("UPDATE accounts SET status = 'new' WHERE id = 1450");
$planB = $svc->planStatusChangeByFilter($svc->createFilterFromRequest(['status' => ['new']]), 'archived');
ok('новая строка под фильтром — отпечаток изменился', $planA['fingerprint'] !== $planB['fingerprint']);
ok('и число стало 1199', $planB['change'] === 1199, "change={$planB['change']}");

$res = $svc->applyStatusPlan($planB, 'archived', true);
ok('изменено 1199', $res['changed'] === 1199, "changed={$res['changed']}");
$hist = (int)scalar($mysqli, "SELECT COUNT(*) FROM account_history WHERE action_id = " . (int)$res['action_id']);
ok('в истории 1199 строк', $hist === 1199, "строк: $hist");
$desc = (string)scalar($mysqli, "SELECT description FROM user_actions WHERE id = " . (int)$res['action_id']);
ok('подпись: «по фильтру»', strpos($desc, 'по фильтру') !== false, $desc);

$threw = false;
try {
    $svc->planStatusChangeByFilter($svc->createFilterFromRequest([]), 'x');
} catch (InvalidArgumentException $e) {
    $threw = true;
}
ok('фильтр без условий — отказ', $threw);

// ── 3. Менять нечего ─────────────────────────────────────────────────────
echo "── менять нечего\n";
$before = (int)scalar($mysqli, "SELECT COUNT(*) FROM user_actions");
$plan = $svc->planStatusChangeByIds(range(1201, 1300), 'sold');
$res = $svc->applyStatusPlan($plan, 'sold');
ok('ничего не изменено', $res['changed'] === 0 && $res['action_id'] === null);
ok('пустое действие в списке не появилось', (int)scalar($mysqli, "SELECT COUNT(*) FROM user_actions") === $before);

// ── 4. Журнал не записался — статус не меняется ──────────────────────────
echo "── сбой журнала\n";
$plan = $svc->planStatusChangeByIds(range(1201, 1300), 'broken_journal');
$actionsBefore = (int)scalar($mysqli, "SELECT COUNT(*) FROM user_actions");
$mysqli->query("RENAME TABLE account_history TO account_history_off");
$threw = false;
try {
    $svc->applyStatusPlan($plan, 'broken_journal');
} catch (RuntimeException $e) {
    $threw = true;
}
$mysqli->query("RENAME TABLE account_history_off TO account_history");
ok('сбой журнала — исключение, а не молчаливый успех', $threw);
ok('статус не изменился ни у одной строки', (int)scalar($mysqli, "SELECT COUNT(*) FROM accounts WHERE status = 'broken_journal'") === 0);
ok('операция не осталась в списке действий', (int)scalar($mysqli, "SELECT COUNT(*) FROM user_actions") === $actionsBefore);

// ── 5. Упал сам UPDATE — журнал этой операции вычищен ────────────────────
// Строгого режима у панели нет (Database ставит свой sql_mode), поэтому сбой
// делаем триггером: строка 1100 лежит в третьей части по 500 — заодно видно,
// что первые две части откатываются вместе с ней.
echo "── сбой UPDATE на третьей части\n";
$mysqli->query("DROP TRIGGER IF EXISTS boom");
$okTrigger = $mysqli->query("CREATE TRIGGER boom BEFORE UPDATE ON accounts FOR EACH ROW
    IF NEW.status = 'boom' AND OLD.id = 1100 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'boom'; END IF");
ok('триггер для имитации сбоя создан', (bool)$okTrigger, $mysqli->error);
$plan = $svc->planStatusChangeByIds(range(1, 1200), 'boom');
ok('изменить собирались 1198', $plan['change'] === 1198, "change={$plan['change']}");
$actionsBefore = (int)scalar($mysqli, "SELECT COUNT(*) FROM user_actions");
$threw = false;
try {
    $svc->applyStatusPlan($plan, 'boom');
} catch (Throwable $e) {
    $threw = true;
}
$mysqli->query("DROP TRIGGER IF EXISTS boom");
ok('сбой UPDATE — исключение', $threw);
ok('статус не изменился ни у одной строки (первые части откатились)', (int)scalar($mysqli, "SELECT COUNT(*) FROM accounts WHERE status = 'boom'") === 0);
ok('в истории не осталось «изменений», которых не было', (int)scalar($mysqli, "SELECT COUNT(*) FROM account_history WHERE new_value = 'boom'") === 0);
ok('операция не осталась в списке действий', (int)scalar($mysqli, "SELECT COUNT(*) FROM user_actions") === $actionsBefore);

echo "\n";
if ($failures > 0) {
    fwrite(STDERR, "ПРОВАЛ: $failures (пройдено $passed)\n");
    exit(1);
}
echo "OK: $passed проверок\n";
exit(0);
