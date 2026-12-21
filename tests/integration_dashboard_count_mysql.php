<?php
// Проверка счётчика таблицы при внешних записях, не проходящих через сессию.
if (!getenv('TEST_DB_HOST')) { exit("SKIP: TEST_DB_HOST\n"); }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
class DashboardCountConnection extends mysqli {
    public $checks = 0;
    #[\ReturnTypeWillChange]
    public function prepare($query) {
        if (strpos($query, ' AS recent') !== false) $this->checks++;
        return parent::prepare($query);
    }
}
$mysqli = new DashboardCountConnection(getenv('TEST_DB_HOST'), getenv('TEST_DB_USER') ?: 'root',
    getenv('TEST_DB_PASS') ?: '', getenv('TEST_DB_NAME') ?: 'dashboard_test',
    (int)(getenv('TEST_DB_PORT') ?: 3306));
$mysqli->set_charset('utf8mb4');
require_once __DIR__ . '/../includes/AccountsService.php';
$_SESSION = [];
$tbl = 'accounts_perf_' . bin2hex(random_bytes(5));
function verifyCount($service, $params, $expected, $fallback = false) {
    $filter = $service->createFilterFromRequest($params);
    $total = $service->getDashboardCount($filter);
    if (!$total && $filter->canFallbackToLikeSearch()) {
        $filter->fallbackToLikeSearch();
        $total = $service->getDashboardCount($filter);
    }
    if ($filter->isLikeFallbackApplied() !== $fallback || $total !== $expected ||
        $service->getAccountsCount($filter) !== $expected) {
        throw new RuntimeException('Неверное число записей: ' . $total . ', ожидалось ' . $expected);
    }
}
$mysqli->query("CREATE TABLE $tbl (id INT UNSIGNED PRIMARY KEY, login varchar(120), email varchar(255),
    extra_info_2 TEXT, cookies TEXT, status varchar(50), deleted_at DATETIME NULL,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_updated_at(updated_at)) ENGINE=InnoDB");
try {
    $service = new AccountsService($tbl);
    $mysqli->query("INSERT INTO $tbl (id,login,email,cookies,status,updated_at) VALUES
        (1,'one','a@example.org','2026','A',NOW()-INTERVAL 3 DAY),
        (2,'two',NULL,'2026','B',NOW()-INTERVAL 4 DAY),(3,'three',NULL,NULL,'B',NOW())");
    $q = ['q'=>'2026'];
    $mail = ['has_email'=>1];
    for ($n=0;$n<2;$n++) {
        verifyCount($service, $q, 2, true);
        verifyCount($service, $q+['exact'=>'1'], 0);
        verifyCount($service, $q+['status'=>['A']], 1, true);
        verifyCount($service, $mail, 1);
        verifyCount($service, ['q'=>'missing'], 0);
    }
    if ($mysqli->checks === 0) {
        throw new RuntimeException('Повторные запросы не проверили сохранённый счётчик');
    }
    $mysqli->query("UPDATE $tbl SET deleted_at=NOW() WHERE id=1");
    verifyCount($service, $q, 1, true);
    verifyCount($service, $mail, 0);
    $mysqli->query("UPDATE $tbl SET deleted_at=NULL, status='B' WHERE id=1");
    verifyCount($service, $q+['status'=>['A']], 0, true);
    verifyCount($service, $mail, 1);
    $mysqli->query("DELETE FROM $tbl WHERE id=2");
    verifyCount($service, $q, 1, true);
    $mysqli->query("UPDATE $tbl SET cookies='2026',extra_info_2='new@example.org' WHERE id=3");
    verifyCount($service, $q, 2, true);
    verifyCount($service, $mail, 2);
    $mysqli->query("UPDATE $tbl SET cookies='',extra_info_2=NULL WHERE id=3");
    verifyCount($service, $q, 1, true);
    verifyCount($service, $mail, 1);
    $mysqli->query("UPDATE $tbl SET cookies='2026', updated_at=NULL WHERE id=3");
    verifyCount($service, $q, 2, true);
    $mysqli->query("UPDATE $tbl SET cookies='', updated_at=NULL WHERE id=3");
    verifyCount($service, $q, 1, true);
    $firstPhase = $service->createFilterFromRequest($q);
    $service->getDashboardCount($firstPhase);
    $before = $mysqli->checks;
    if ($service->getDashboardCount($firstPhase) !== 0 || $mysqli->checks === $before) {
        throw new RuntimeException('При повторе числового запроса нужна проверка точной фазы');
    }
    $mysqli->query("INSERT INTO $tbl (id,login) VALUES (2026,'fresh')");
    verifyCount($service, $q, 1, false);
    verifyCount($service, $q+['exact'=>'1'], 1);
    $mysqli->query("DELETE FROM $tbl WHERE id=2026");
    verifyCount($service, $q, 1, true);
    echo "OK: счётчик после обновлений, удаления, восстановления и точного совпадения\n";
} finally {
    $mysqli->query("DROP TABLE $tbl");
}
