<?php
/**
 * Сортировка по колонкам дат на РЕАЛЬНОМ MySQL: AccountsService::getAccounts()
 * с sort=created_at / updated_at / deleted_at.
 *
 * Зачем: ошибка «Incorrect TIMESTAMP value: ''» возникает только в самой базе
 * (MySQL 8, строгий режим) — чистый тест tests/test_order_by_dates.php видит
 * лишь текст ORDER BY. Здесь проверяется, что запрос выполняется, порядок
 * верный, пустые даты встают туда же, куда пустые строки у текста, и
 * сортировка по NOT NULL дате идёт по индексу, а не перебором таблицы.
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

$mysqli->query("DROP TABLE IF EXISTS accounts");
$mysqli->query("CREATE TABLE accounts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    login VARCHAR(255) NOT NULL DEFAULT '',
    status VARCHAR(100) NOT NULL DEFAULT '',
    created_at TIMESTAMP NULL DEFAULT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at TIMESTAMP NULL DEFAULT NULL,
    INDEX idx_updated_at (updated_at),
    INDEX idx_deleted_at (deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// 1: создан раньше всех, обновлён позже всех; 2: дата создания пустая; 3: посередине
$mysqli->query("INSERT INTO accounts (id, login, status, created_at, updated_at) VALUES
    (1, 'a', 'new', '2026-01-01 00:00:00', '2026-03-03 00:00:00'),
    (2, 'b', 'new', NULL,                  '2026-01-01 00:00:00'),
    (3, 'c', 'new', '2026-02-02 00:00:00', '2026-02-02 00:00:00')");
// фон, чтобы оптимизатору было что выбирать
$values = [];
for ($i = 10; $i < 3000; $i++) {
    $values[] = sprintf("(%d, 'bg%d', 'old', '2025-01-01 00:00:00', '2025-%02d-01 00:00:00')", $i, $i, 1 + $i % 12);
}
$mysqli->query("INSERT INTO accounts (id, login, status, created_at, updated_at) VALUES " . implode(',', $values));
$mysqli->query("ANALYZE TABLE accounts");

require_once __DIR__ . '/../includes/AccountsService.php';
ColumnMetadata::clearCache();

echo "Сортировка по датам (MySQL " . $mysqli->server_info . ", sql_mode: "
    . $mysqli->query("SELECT @@sql_mode")->fetch_row()[0] . "):\n";

$svc = new AccountsService('accounts');
$filter = function () use ($svc) {
    return $svc->createFilterFromRequest(['status' => ['new']]);
};

function ids(array $rows): array {
    return array_map(function ($r) { return (int)$r['id']; }, $rows);
}

foreach ([
    ['updated_at', 'DESC', [1, 3, 2]],
    ['updated_at', 'ASC',  [2, 3, 1]],
    ['created_at', 'ASC',  [1, 3, 2]],   // пустая дата — в конце, как пустая строка у текста
    ['created_at', 'DESC', [2, 3, 1]],   // и в начале при обратном порядке
] as $case) {
    list($col, $dir, $want) = $case;
    $err = null;
    $got = null;
    try {
        $got = ids($svc->getAccounts($filter(), $col, $dir, 50, 0));
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
    ok("{$col} {$dir}: запрос выполняется", $err === null, (string)$err);
    ok("{$col} {$dir}: порядок " . implode(',', $want), $got === $want, json_encode($got));
}

echo "── «Обновлено» по убыванию — по индексу, без перебора таблицы\n";
$orderBy = $svc->buildOrderBy('updated_at', 'DESC');
$res = $mysqli->query("EXPLAIN SELECT id FROM accounts WHERE deleted_at IS NULL ORDER BY $orderBy LIMIT 50");
$plan = $res ? $res->fetch_assoc() : null;
ok('без filesort', $plan !== null && strpos((string)$plan['Extra'], 'filesort') === false,
    $plan !== null ? json_encode($plan) : $mysqli->error);

$mysqli->query("DROP TABLE IF EXISTS accounts");
ColumnMetadata::clearCache();

echo "\n";
if ($failures > 0) {
    fwrite(STDERR, "ПРОВАЛ: $failures (пройдено $passed)\n");
    exit(1);
}
echo "OK: $passed проверок\n";
exit(0);
