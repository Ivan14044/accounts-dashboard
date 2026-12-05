<?php
/**
 * «Найти по списку» на РЕАЛЬНОМ MySQL: AccountsService::findByPastedList() →
 * AccountsRepository::fetchRowsForListMatch() → PastedListMatcher.
 *
 * Что стережёт (то, чего не видно без базы):
 *   - регистр: база сравнивает без учёта регистра, и сопоставление в PHP
 *     обязано совпасть с ней — иначе база найдёт, а окно скажет «не найдено»;
 *   - почта ищется по индексу на префикс (email(255)) — и находится;
 *   - больше 500 значений — запросы частями, ничего не теряется;
 *   - корзина считается отдельно и не отмечается;
 *   - значения с пробелом, табуляцией, переводом строки, неразрывным
 *     пробелом или BOM В НАЧАЛЕ находятся
 *     (на проде 05.12.2026 минимум 26 логинов « 100…»; точный IN их не видит);
 *   - таблица без колонок email/id_soc_account не роняет поиск;
 *   - поиск ничего не меняет (дата правки строк не сдвигается).
 *
 * Тест создаёт свою узкую `accounts` и `accounts_slim`, а ColumnMetadata
 * кэширует список колонок в файл во временном каталоге — общий для всех
 * процессов. В CI интеграционные тесты идут подряд в одной базе, и
 * оставленный кэш «в accounts 7 колонок» ронял следующий тест
 * (integration_id_chunks_mysql: «Invalid field name»). Поэтому кэш
 * чистится в начале и в конце.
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
$mysqli->query("DROP TABLE IF EXISTS accounts_slim");
$mysqli->query("CREATE TABLE accounts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    login VARCHAR(255) NOT NULL DEFAULT '',
    email VARCHAR(255) NULL,
    id_soc_account VARCHAR(255) NULL,
    status VARCHAR(100) NOT NULL DEFAULT '',
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at TIMESTAMP NULL DEFAULT NULL,
    INDEX idx_login (login(255)),
    INDEX idx_email (email(255)),
    INDEX idx_id_soc_account (id_soc_account)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// 1..1200: login u<i>, почта у чётных, номер профиля 6150000000<i:04>
$values = [];
for ($i = 1; $i <= 1200; $i++) {
    $email = $i % 2 === 0 ? "'Mail$i@Example.TEST'" : 'NULL';
    $values[] = sprintf("('u%d', %s, '615000000%04d', 'new', '2026-01-01 00:00:00')", $i, $email, $i);
}
$mysqli->query("INSERT INTO accounts (login, email, id_soc_account, status, updated_at) VALUES " . implode(',', $values));
// 7 и 8 — в корзине; 9 и 10 — один логин на двоих
$mysqli->query("UPDATE accounts SET deleted_at = '2026-02-01 00:00:00', updated_at = '2026-01-01 00:00:00' WHERE id IN (7, 8)");
$mysqli->query("UPDATE accounts SET login = 'twin', updated_at = '2026-01-01 00:00:00' WHERE id IN (9, 10)");
// 1201..1207: «грязные» значения — пробел(ы), табуляция, перевод строки,
// неразрывный пробел или метка BOM впереди
$nbsp = "\u{00A0}";
$stmt = $mysqli->prepare("INSERT INTO accounts (id, login, email, id_soc_account, status, updated_at) VALUES (?, ?, ?, ?, 'new', '2026-01-01 00:00:00')");
foreach ([
    [1201, ' 100077788899', null, null],
    [1202, 'dirty2', ' Space.Mail@Example.TEST', null],
    [1203, 'dirty3', null, ' 61500000077777'],
    [1204, $nbsp . 'nbsp_login', null, null],
    [1205, '  two_spaces', null, null],
    [1206, "\r\ncrlf_login", "\tTab.Mail@Example.TEST", null],
    [1207, "\u{FEFF}bom_login", null, null],
] as $r) {
    $stmt->bind_param('isss', $r[0], $r[1], $r[2], $r[3]);
    $stmt->execute();
}
$stmt->close();

require_once __DIR__ . '/../includes/AccountsService.php';
ColumnMetadata::clearCache();

echo "Найти по списку (MySQL " . $mysqli->server_info . "):\n";
$svc = new AccountsService('accounts');

echo "── разные виды строк\n";
$text = implode("\n", [
    'U1|pass|https://x',                                      // 1: логин, другой регистр
    'mail2@example.test:pw',                                  // 2: почта, другой регистр
    'https://www.facebook.com/profile.php?id=6150000000003',  // 3: номер профиля из ссылки
    'u7|pw',                                                  // 4: в корзине
    'nobody|pw',                                              // 5: нет
    'twin|pw',                                                // 6: два аккаунта
    '11',                                                     // 7: номер строки панели
]);
$r = $svc->findByPastedList($text);
ok('отмечаются 1, 2, 3, 9, 10, 11', $r['ids'] === [1, 2, 3, 9, 10, 11], json_encode($r['ids']));
ok('регистр не мешает (U1 и Mail2@… нашлись)', in_array(1, $r['ids'], true) && in_array(2, $r['ids'], true));
ok('корзина отдельно: строка 4', $r['in_trash'] === [4], json_encode($r['in_trash']));
ok('не найдена строка 5', $r['not_found'] === [5], json_encode($r['not_found']));
ok('строка 6 нашла двоих', $r['ambiguous'] === [['n' => 6, 'count' => 2]], json_encode($r['ambiguous']));
ok('итог по строкам: 7 строк, найдено по 5', $r['searched_lines'] === 7 && $r['found_lines'] === 5,
    json_encode(['searched' => $r['searched_lines'], 'found' => $r['found_lines']]));

echo "── пробел и прочее невидимое в начале значения в базе\n";
$r = $svc->findByPastedList(implode("\n", [
    '100077788899|pw',                                   // 1: логин « 100077788899»
    'space.mail@example.test:pw',                        // 2: почта «␣Space.Mail@…»
    'https://facebook.com/profile.php?id=61500000077777', // 3: номер профиля « 6150…»
    'nbsp_login',                                        // 4: логин «\u00A0nbsp_login»
    'two_spaces',                                        // 5: логин «  two_spaces»
    'crlf_login',                                        // 6: логин «\r\ncrlf_login»
    'tab.mail@example.test',                             // 7: почта «\tTab.Mail@…» (того же 1206)
    'bom_login',                                         // 8: логин «\u{FEFF}bom_login»
]));
ok('все восемь строк нашли свои аккаунты', $r['ids'] === [1201, 1202, 1203, 1204, 1205, 1206, 1207]
    && $r['not_found'] === [] && $r['found_lines'] === 8,
    json_encode(['ids' => $r['ids'], 'nf' => $r['not_found']]));

echo "── больше 500 значений — частями\n";
$lines = [];
for ($i = 1; $i <= 1200; $i++) {
    $lines[] = "u$i|pw|c_user=615000000" . sprintf('%04d', $i);
}
$r = $svc->findByPastedList(implode("\n", $lines));
// 1200 строк: 7 и 8 в корзине; у 9 и 10 логин twin, но номер профиля свой — найдены
ok('найдено 1198 живых', count($r['ids']) === 1198, (string)count($r['ids']));
ok('в корзине 2 строки (7 и 8)', $r['in_trash'] === [7, 8], json_encode($r['in_trash']));
ok('ненайденных нет', $r['not_found'] === [], json_encode(array_slice($r['not_found'], 0, 5)));

echo "── поиск ничего не меняет\n";
$touched = (int)scalar($mysqli, "SELECT COUNT(*) FROM accounts WHERE updated_at <> '2026-01-01 00:00:00'");
ok('дата правки ни у одной строки не сдвинулась', $touched === 0, "сдвинуто: $touched");

echo "── таблица без почты и номера профиля\n";
$mysqli->query("CREATE TABLE accounts_slim (
    id INT AUTO_INCREMENT PRIMARY KEY,
    login VARCHAR(255) NOT NULL DEFAULT '',
    status VARCHAR(100) NOT NULL DEFAULT '',
    deleted_at TIMESTAMP NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$mysqli->query("INSERT INTO accounts_slim (login, status) VALUES ('slim1', 'new'), ('slim2', 'new')");
$threw = null;
try {
    $r = (new AccountsService('accounts_slim'))->findByPastedList("slim2|x\nmail2@example.test");
} catch (Throwable $e) {
    $threw = $e->getMessage();
}
ok('поиск не падает', $threw === null, (string)$threw);
ok('по логину нашёлся slim2, почту искать негде — не найдено', $threw === null && $r['ids'] === [2] && $r['not_found'] === [2],
    $threw === null ? json_encode(['ids' => $r['ids'], 'nf' => $r['not_found']]) : '');

$mysqli->query("DROP TABLE IF EXISTS accounts_slim");
$mysqli->query("DROP TABLE IF EXISTS accounts");
ColumnMetadata::clearCache();

echo "\n";
if ($failures > 0) {
    fwrite(STDERR, "ПРОВАЛ: $failures (пройдено $passed)\n");
    exit(1);
}
echo "OK: $passed проверок\n";
exit(0);
