<?php
/**
 * Загрузка файла с аккаунтами пишет в журнал (account_history). Тест на
 * РЕАЛЬНОМ MySQL, полный путь: AccountsService::createAccountsBulk() →
 * AccountsRepository → ImportJournal → AuditLogger.
 *
 * Зачем. С появления этого кода (15.04.2026) и до 06.12.2026 загрузка файла не
 * оставляла в журнале НИЧЕГО — ни при создании аккаунтов, ни в режиме
 * «Обновить». Первая строка о каждом аккаунте
 * несла 4 значения, а в строку типов дописывалось 5 букв ('issss'):
 *   - PHP 7.x: bind_param() отвечал false с Warning, вставка не выполнялась,
 *     загрузка при этом проходила — пропажу никто не видел;
 *   - PHP 8.x: тот же вызов бросает ArgumentCountError (это Error, не
 *     Exception), стоявший рядом catch (Exception) его не ловил — загрузка
 *     падала бы целиком уже ПОСЛЕ того, как аккаунты записаны в базу.
 *
 * Исправить одну букву было мало — тест стережёт и то, что вылезло бы следом:
 *   1. секреты: в режиме «Обновить» в журнал шло значение каждого поля, а
 *      скрывались только password / email_password / token / cookies. Код
 *      двухфакторной защиты, first_cookie и full_cookies легли бы открытым
 *      текстом;
 *   2. другая таблица: номера и логины для журнала искались в `accounts`, какую
 *      бы таблицу ни загружали — строки журнала цеплялись к чужим аккаунтам;
 *   3. совпадение не по логину: аккаунт, найденный по номеру профиля или по
 *      логину в другом регистре, получал в журнале только общую строку, без
 *      полей;
 *   4. большой файл: вся история уходила ОДНОЙ командой, а у MySQL потолок —
 *      65 535 значений на команду. 5 000 новых аккаунтов — это 70 000 значений;
 *      запрос не готовился, и журнал молча оставался пустым;
 *   5. сбой журнала был не виден никому: ни в ответе, ни в системном журнале.
 *
 * Без TEST_DB_* тест тихо скипается (exit 0). Запуск — как в шапке
 * tests/integration_undo_mysql.php, только имя файла другое. Гонять на PHP 8.2:
 * PHP 7.3 к mysql:8.0 не подключается (caching_sha2_password).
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
$_SERVER['REMOTE_ADDR'] = '10.0.0.7';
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

/** Все строки запроса как список ассоциативных массивов. */
function rows(mysqli $db, string $sql): array {
    $res = $db->query($sql);
    $out = [];
    while ($res && ($row = $res->fetch_assoc())) {
        $out[] = $row;
    }
    return $out;
}

/**
 * Загрузка, которая не имеет права уронить тест: на PHP 8 старый код бросал
 * ArgumentCountError прямо из createAccountsBulk().
 *
 * @return array{0: array|null, 1: string} [результат или null, текст сбоя]
 */
function import(AccountsService $svc, array $data, string $mode): array {
    try {
        return [$svc->createAccountsBulk($data, $mode), ''];
    } catch (Throwable $e) {
        return [null, get_class($e) . ': ' . $e->getMessage()];
    }
}

$tables = ['accounts', 'accounts_2', 'account_history', 'account_history_off', 'user_actions'];
foreach ($tables as $t) {
    $mysqli->query("DROP TABLE IF EXISTS `$t`");
}

// Набор колонок — как на проде в части секретов: full_cookies там настоящая
// колонка (~33 КБ на аккаунт), в общий список скрываемых полей она не входит.
$accountsDdl = "CREATE TABLE %s (
    id INT AUTO_INCREMENT PRIMARY KEY,
    login VARCHAR(255) NOT NULL DEFAULT '',
    status VARCHAR(100) NOT NULL DEFAULT '',
    password VARCHAR(255) NULL,
    email VARCHAR(255) NULL,
    email_password VARCHAR(255) NULL,
    token TEXT NULL,
    cookies TEXT NULL,
    first_cookie TEXT NULL,
    full_cookies MEDIUMTEXT NULL,
    two_fa VARCHAR(255) NULL,
    geo VARCHAR(50) NULL,
    id_soc_account VARCHAR(255) NULL,
    notes TEXT NULL,
    f1 VARCHAR(50) NULL, f2 VARCHAR(50) NULL, f3 VARCHAR(50) NULL, f4 VARCHAR(50) NULL,
    f5 VARCHAR(50) NULL, f6 VARCHAR(50) NULL, f7 VARCHAR(50) NULL, f8 VARCHAR(50) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at TIMESTAMP NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
$mysqli->query(sprintf($accountsDdl, 'accounts'));
$mysqli->query(sprintf($accountsDdl, 'accounts_2'));

require_once __DIR__ . '/../includes/AccountsService.php';
require_once __DIR__ . '/../includes/UndoService.php';

// Описание колонок кэшируется в файле на час; другие интеграционные тесты
// держат в той же базе таблицу accounts другой формы.
ColumnMetadata::clearCache($mysqli);

echo "Журнал загрузки файла (MySQL " . $mysqli->server_info . ", PHP " . PHP_VERSION . "):\n";

$svc = new AccountsService('accounts');
AuditLogger::getInstance(); // создаёт account_history и user_actions

// ─────────────────────────────────────────────────────────────────────────
echo "\n1. Создание аккаунтов\n";

$newRows = [
    ['login' => 'imp_user1', 'status' => 'new',  'password' => 'PW-SECRET-1', 'email' => 'a1@example.test',
     'cookies' => 'COOKIE-SECRET-1', 'two_fa' => '2FA-SECRET-1', 'geo' => 'US'],
    ['login' => 'imp_user2', 'status' => 'new',  'password' => 'PW-SECRET-2', 'id_soc_account' => '100000000000002'],
    ['login' => 'imp_user3', 'status' => 'warm', 'token' => 'TOKEN-SECRET-3'],
];
list($result, $crash) = import($svc, $newRows, 'skip');

ok('загрузка не упала', $result !== null, $crash);
ok('создано 3 аккаунта', $result !== null && $result['created'] === 3, json_encode($result, JSON_UNESCAPED_UNICODE));

$ids = [];
foreach (rows($mysqli, "SELECT id, login FROM accounts") as $r) {
    $ids[$r['login']] = (int)$r['id'];
}

$created = rows($mysqli, "SELECT * FROM account_history WHERE field_name = 'account_created' ORDER BY account_id");
ok('на каждый созданный аккаунт — одна строка «создан»', count($created) === 3, 'строк: ' . count($created));

$labelsOk = count($created) === 3;
$metaOk   = count($created) === 3;
foreach ($created as $r) {
    $login = array_search((int)$r['account_id'], $ids, true);
    if ($login === false || $r['new_value'] !== 'Импорт: ' . $login) {
        $labelsOk = false;
    }
    if ($r['old_value'] !== null || $r['changed_by'] !== 'tester' || $r['ip_address'] !== '10.0.0.7'
        || $r['table_name'] !== 'accounts' || $r['action_id'] !== null) {
        $metaOk = false;
    }
}
ok('строка «создан» привязана к своему аккаунту и называет его логин', $labelsOk, json_encode($created, JSON_UNESCAPED_UNICODE));
ok('у строки «создан»: автор, адрес, таблица; старого значения и номера действия нет', $metaOk, json_encode($created, JSON_UNESCAPED_UNICODE));

$keyOk = !empty($ids);
foreach ($ids as $login => $id) {
    $status = $login === 'imp_user3' ? 'warm' : 'new';
    $l = scalar($mysqli, "SELECT new_value FROM account_history WHERE account_id = $id AND field_name = 'login'");
    $s = scalar($mysqli, "SELECT new_value FROM account_history WHERE account_id = $id AND field_name = 'status'");
    if ($l !== $login || $s !== $status) {
        $keyOk = false;
    }
}
ok('у каждого созданного записаны логин и статус', $keyOk);

$total = (int)scalar($mysqli, "SELECT COUNT(*) FROM account_history");
ok('при создании — ровно три строки журнала на аккаунт', $total === 9, "строк: $total");

$leak = (int)scalar($mysqli, "SELECT COUNT(*) FROM account_history WHERE new_value LIKE '%SECRET%' OR old_value LIKE '%SECRET%'");
ok('секретов в журнале нет', $leak === 0, "строк с секретом: $leak");

$actions = (int)scalar($mysqli, "SELECT COUNT(*) FROM user_actions");
ok('в список действий загрузка не попала (отменять её нечем)', $actions === 0, "действий: $actions");

ok('служебные сведения для журнала наружу не уходят', $result !== null && !array_key_exists('journal', $result));
ok('отметки о сбое журнала нет', $result !== null && empty($result['journal_failed']));

// ─────────────────────────────────────────────────────────────────────────
echo "\n2. Режим «Обновить»\n";

$mark = (int)scalar($mysqli, "SELECT COALESCE(MAX(id), 0) FROM account_history");

$updateRows = [
    // тот же логин другим регистром: совпадение по логину, но не буква в букву
    ['login' => 'IMP_USER1', 'status' => 'updated_st', 'geo' => 'DE', 'notes' => 'заметка',
     'password' => 'PW-SECRET-NEW', 'email_password' => 'EP-SECRET-NEW', 'token' => 'TOKEN-SECRET-NEW',
     'cookies' => 'COOKIE-SECRET-NEW', 'first_cookie' => 'FIRST-SECRET-NEW',
     'full_cookies' => 'FULL-SECRET-NEW', 'two_fa' => '2FA-SECRET-NEW',
     'email' => ''],
    // другой логин, тот же номер профиля: совпадение НЕ по логину
    ['login' => 'renamed_login', 'id_soc_account' => '100000000000002', 'status' => 'updated_st'],
    // такого аккаунта ещё нет — в режиме «Обновить» он создаётся
    ['login' => 'imp_user4', 'status' => 'new'],
];
list($result, $crash) = import($svc, $updateRows, 'update');

ok('загрузка не упала', $result !== null, $crash);
ok('обновлено 2, создано 1', $result !== null && $result['updated'] === 2 && $result['created'] === 1,
    json_encode($result, JSON_UNESCAPED_UNICODE));

$events = [];
foreach (rows($mysqli, "SELECT account_id, new_value, old_value, changed_by, table_name, action_id FROM account_history WHERE id > $mark AND field_name = 'bulk_update'") as $r) {
    $events[(int)$r['account_id']] = $r;
}
ok('на каждый обновлённый аккаунт — одна строка «обновлён»',
    count($events) === 2 && isset($events[$ids['imp_user1']], $events[$ids['imp_user2']]),
    json_encode($events, JSON_UNESCAPED_UNICODE));
ok('строка «обновлён» называет логин аккаунта в базе, а не из файла',
    isset($events[$ids['imp_user1']], $events[$ids['imp_user2']])
    && $events[$ids['imp_user1']]['new_value'] === 'Импорт (обновление): imp_user1'
    && $events[$ids['imp_user2']]['new_value'] === 'Импорт (обновление): imp_user2',
    json_encode($events, JSON_UNESCAPED_UNICODE));
ok('у строки «обновлён»: автор и таблица',
    isset($events[$ids['imp_user1']])
    && $events[$ids['imp_user1']]['changed_by'] === 'tester'
    && $events[$ids['imp_user1']]['table_name'] === 'accounts'
    && $events[$ids['imp_user1']]['action_id'] === null);

$fields1 = [];
foreach (rows($mysqli, "SELECT field_name, new_value, old_value FROM account_history WHERE id > $mark AND account_id = {$ids['imp_user1']} AND field_name <> 'bulk_update'") as $r) {
    $fields1[$r['field_name']] = $r['new_value'];
}
ok('обычные поля записаны со значением',
    isset($fields1['status'], $fields1['geo'], $fields1['notes'])
    && $fields1['status'] === 'updated_st' && $fields1['geo'] === 'DE' && $fields1['notes'] === 'заметка',
    json_encode($fields1, JSON_UNESCAPED_UNICODE));

$hidden = ['password', 'email_password', 'token', 'cookies', 'first_cookie', 'full_cookies', 'two_fa'];
$hiddenOk = true;
$hiddenDetail = '';
foreach ($hidden as $f) {
    if (!isset($fields1[$f]) || $fields1[$f] !== '[СКРЫТО]') {
        $hiddenOk = false;
        $hiddenDetail .= $f . '=' . (isset($fields1[$f]) ? $fields1[$f] : '(нет строки)') . '; ';
    }
}
ok('секретные поля записаны как [СКРЫТО] — включая код 2FA, first_cookie и full_cookies', $hiddenOk, $hiddenDetail);
ok('пустое поле файла в журнал не попало (оно и в базе не менялось)', !array_key_exists('email', $fields1));
ok('логин полем не записан — он ключ поиска, а не изменение', !array_key_exists('login', $fields1));
ok('лишних полей нет', count($fields1) === 10, 'полей: ' . count($fields1) . ' — ' . implode(',', array_keys($fields1)));

$fields2 = [];
foreach (rows($mysqli, "SELECT field_name, new_value FROM account_history WHERE id > $mark AND account_id = {$ids['imp_user2']} AND field_name <> 'bulk_update'") as $r) {
    $fields2[$r['field_name']] = $r['new_value'];
}
ok('аккаунт, найденный по номеру профиля, тоже получил строки по полям',
    isset($fields2['status'], $fields2['id_soc_account'])
    && $fields2['status'] === 'updated_st' && $fields2['id_soc_account'] === '100000000000002' && count($fields2) === 2,
    json_encode($fields2, JSON_UNESCAPED_UNICODE));
ok('его логин в базе не изменился', scalar($mysqli, "SELECT login FROM accounts WHERE id = {$ids['imp_user2']}") === 'imp_user2');

$id4 = (int)scalar($mysqli, "SELECT id FROM accounts WHERE login = 'imp_user4'");
$new4 = (int)scalar($mysqli, "SELECT COUNT(*) FROM account_history WHERE id > $mark AND account_id = $id4 AND field_name = 'account_created' AND new_value = 'Импорт: imp_user4'");
ok('созданный в том же файле аккаунт записан как созданный', $id4 > 0 && $new4 === 1);

$leak = (int)scalar($mysqli, "SELECT COUNT(*) FROM account_history WHERE new_value LIKE '%SECRET%' OR old_value LIKE '%SECRET%'");
ok('секретов в журнале по-прежнему нет', $leak === 0, "строк с секретом: $leak");

// ─────────────────────────────────────────────────────────────────────────
echo "\n3. Другая таблица\n";

// В accounts_2 новые аккаунты получат номера 1 и 2 — те же, что у imp_user1 и
// imp_user2 в accounts. Журнал обязан взять логины из СВОЕЙ таблицы.
$svc2 = new AccountsService('accounts_2');
$mark = (int)scalar($mysqli, "SELECT COALESCE(MAX(id), 0) FROM account_history");

list($result, $crash) = import($svc2, [
    ['login' => 'second_a', 'status' => 'fresh'],
    ['login' => 'second_b', 'status' => 'fresh'],
], 'skip');
ok('загрузка во вторую таблицу не упала', $result !== null && $result['created'] === 2, $crash);

$idB = (int)scalar($mysqli, "SELECT id FROM accounts_2 WHERE login = 'second_b'");
$second = rows($mysqli, "SELECT account_id, new_value, table_name FROM account_history WHERE id > $mark AND field_name = 'account_created' ORDER BY account_id");
ok('строки «создан» несут логины и имя второй таблицы',
    count($second) === 2
    && $second[0]['new_value'] === 'Импорт: second_a' && $second[1]['new_value'] === 'Импорт: second_b'
    && $second[0]['table_name'] === 'accounts_2' && $second[1]['table_name'] === 'accounts_2',
    json_encode($second, JSON_UNESCAPED_UNICODE));

$mark = (int)scalar($mysqli, "SELECT COALESCE(MAX(id), 0) FROM account_history");
list($result, $crash) = import($svc2, [['login' => 'second_b', 'status' => 'moved']], 'update');
$upd = rows($mysqli, "SELECT account_id, field_name, new_value, table_name FROM account_history WHERE id > $mark ORDER BY id");
ok('обновление во второй таблице записано про её аккаунт',
    $result !== null && $result['updated'] === 1 && count($upd) === 2
    && (int)$upd[0]['account_id'] === $idB && $upd[0]['field_name'] === 'bulk_update'
    && $upd[0]['new_value'] === 'Импорт (обновление): second_b' && $upd[0]['table_name'] === 'accounts_2'
    && $upd[1]['field_name'] === 'status' && $upd[1]['new_value'] === 'moved' && $upd[1]['table_name'] === 'accounts_2',
    $crash . ' ' . json_encode($upd, JSON_UNESCAPED_UNICODE));

// ─────────────────────────────────────────────────────────────────────────
echo "\n4. Большой файл\n";

// 5 000 новых аккаунтов. Старым способом это одна команда на 70 000 значений
// при потолке MySQL 65 535 — она не готовилась вовсе.
$big = [];
for ($i = 1; $i <= 5000; $i++) {
    $big[] = ['login' => 'bulk_' . $i, 'status' => 'bulk_new'];
}
$mark = (int)scalar($mysqli, "SELECT COALESCE(MAX(id), 0) FROM account_history");
$t0 = microtime(true);
list($result, $crash) = import($svc, $big, 'skip');
$spent = microtime(true) - $t0;
$rowsBig = (int)scalar($mysqli, "SELECT COUNT(*) FROM account_history WHERE id > $mark");
$accBig  = (int)scalar($mysqli, "SELECT COUNT(DISTINCT account_id) FROM account_history WHERE id > $mark AND field_name = 'account_created'");
ok('5 000 аккаунтов созданы', $result !== null && $result['created'] === 5000, $crash);
ok('в журнале все 15 000 строк — по три на каждый из 5 000', $rowsBig === 15000 && $accBig === 5000,
    "строк: $rowsBig, аккаунтов: $accBig");
echo sprintf("    (создание 5 000 с журналом: %.1f с)\n", $spent);

// 1 500 аккаунтов × 12 заполненных полей = 19 500 строк, 97 500 значений.
$bigUpdate = [];
for ($i = 1; $i <= 1500; $i++) {
    $row = ['login' => 'bulk_' . $i, 'status' => 'bulk_upd', 'geo' => 'PL', 'notes' => 'n' . $i, 'password' => 'PW-SECRET-' . $i];
    for ($f = 1; $f <= 8; $f++) {
        $row['f' . $f] = 'v' . $f;
    }
    $bigUpdate[] = $row;
}
$mark = (int)scalar($mysqli, "SELECT COALESCE(MAX(id), 0) FROM account_history");
list($result, $crash) = import($svc, $bigUpdate, 'update');
$rowsUpd = (int)scalar($mysqli, "SELECT COUNT(*) FROM account_history WHERE id > $mark");
$evUpd   = (int)scalar($mysqli, "SELECT COUNT(DISTINCT account_id) FROM account_history WHERE id > $mark AND field_name = 'bulk_update'");
ok('1 500 аккаунтов обновлены', $result !== null && $result['updated'] === 1500, $crash);
ok('в журнале все 19 500 строк — общая и по одной на каждое из 12 полей', $rowsUpd === 19500 && $evUpd === 1500,
    "строк: $rowsUpd, аккаунтов: $evUpd");

$leak = (int)scalar($mysqli, "SELECT COUNT(*) FROM account_history WHERE new_value LIKE '%SECRET%' OR old_value LIKE '%SECRET%'");
ok('секретов в журнале нет и на большом файле', $leak === 0, "строк с секретом: $leak");

// ─────────────────────────────────────────────────────────────────────────
echo "\n5. «Отменить последнее» и список действий\n";

// Действие ДО загрузки — его и должна отменять кнопка после загрузки.
$affected = $svc->updateStatus([$ids['imp_user1'], $ids['imp_user2'], $ids['imp_user3']], 'sold');
ok('смена статуса перед загрузкой затронула 3 аккаунта', $affected === 3, "affected=$affected");

list($result, $crash) = import($svc, [
    ['login' => 'after_action_1', 'status' => 'new'],
    ['login' => 'imp_user3', 'status' => 'by_import'],
], 'update');
ok('загрузка после действия прошла', $result !== null && $result['created'] === 1 && $result['updated'] === 1, $crash);

$undo = new UndoService();
$last = $undo->getLastUndoableAction('tester');
ok('последнее отменяемое действие — та самая смена статуса, а не загрузка',
    $last && $last['action_type'] === 'update_status' && (int)$last['affected_count'] === 3,
    json_encode($last, JSON_UNESCAPED_UNICODE));

$listed = $undo->listActions('tester', 'accounts');
ok('в списке действий одна запись — загрузки там нет',
    count($listed['actions']) === 1 && $listed['actions'][0]['action_type'] === 'update_status',
    json_encode($listed, JSON_UNESCAPED_UNICODE));

$report = $last ? $undo->undoAction((int)$last['id'], 'tester') : [];
ok('отмена вернула два аккаунта, а изменённый загрузкой не тронула',
    isset($report['reverted'], $report['skipped_conflict']) && $report['reverted'] === 2 && $report['skipped_conflict'] === 1,
    json_encode($report, JSON_UNESCAPED_UNICODE));
ok('статусы после отмены: два прежних и один от загрузки',
    scalar($mysqli, "SELECT status FROM accounts WHERE id = {$ids['imp_user1']}") === 'updated_st'
    && scalar($mysqli, "SELECT status FROM accounts WHERE id = {$ids['imp_user2']}") === 'updated_st'
    && scalar($mysqli, "SELECT status FROM accounts WHERE id = {$ids['imp_user3']}") === 'by_import');

// ─────────────────────────────────────────────────────────────────────────
echo "\n6. Сбой журнала\n";

// Журнал «пропал» уже после запуска — так выглядит любая беда с ним на живой
// базе. Аккаунты к этому моменту записаны, поэтому загрузку ронять нельзя; но
// и молчать нельзя — именно молчание прятало пустой журнал с 15.04.2026.
$mysqli->query("RENAME TABLE account_history TO account_history_off");
list($result, $crash) = import($svc, [
    ['login' => 'no_journal_1', 'status' => 'new'],
    ['login' => 'imp_user1', 'status' => 'no_journal_upd'],
], 'update');
$mysqli->query("RENAME TABLE account_history_off TO account_history");

ok('загрузка при сломанном журнале не упала', $result !== null, $crash);
ok('аккаунты при этом созданы и обновлены',
    $result !== null && $result['created'] === 1 && $result['updated'] === 1
    && (int)scalar($mysqli, "SELECT COUNT(*) FROM accounts WHERE login = 'no_journal_1'") === 1
    && scalar($mysqli, "SELECT status FROM accounts WHERE id = {$ids['imp_user1']}") === 'no_journal_upd',
    json_encode($result, JSON_UNESCAPED_UNICODE));
ok('в ответе стоит отметка «журнал не записан»', $result !== null && !empty($result['journal_failed']));

foreach ($tables as $t) {
    $mysqli->query("DROP TABLE IF EXISTS `$t`");
}
ColumnMetadata::clearCache($mysqli);

echo "\n$passed passed, $failures failed\n";
exit($failures > 0 ? 1 : 0);
