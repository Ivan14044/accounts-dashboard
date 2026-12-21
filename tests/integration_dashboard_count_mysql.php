<?php
// Проверка счётчика таблицы при внешних записях, не проходящих через сессию.
if (!getenv('TEST_DB_HOST')) { exit("SKIP: TEST_DB_HOST\n"); }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
class DashboardCountConnection extends mysqli {
    public $checks = 0;
    public $repairs = 0;
    public $beforeRepair = null;
    #[\ReturnTypeWillChange]
    public function prepare($query) {
        if (strpos($query, ' AS recent') !== false && strpos($query, 'SELECT 2, id >> 9') === false) $this->checks++;
        if (strpos($query, 'FORCE INDEX (PRIMARY)') !== false) {
            $this->repairs++;
            if ($this->beforeRepair) {
                $callback = $this->beforeRepair;
                $this->beforeRepair = null;
                $callback();
            }
        }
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
    verifyCount($service, $q, 1, true);
    $before = $mysqli->checks;
    verifyCount($service, $q, 1, true);
    if ($mysqli->checks - $before !== 1) {
        throw new RuntimeException('Повтор числового поиска должен проверять обе фазы за один проход индекса');
    }
    $mysqli->query("INSERT INTO $tbl (id,login) VALUES (2026,'fresh')");
    verifyCount($service, $q, 1, false);
    verifyCount($service, $q+['exact'=>'1'], 1);
    $mysqli->query("DELETE FROM $tbl WHERE id=2026");
    verifyCount($service, $q, 1, true);
    $mysqli->query("INSERT INTO $tbl (id,login,cookies,updated_at) VALUES
        (511,'f','7812',NOW()-INTERVAL 2 DAY), (512,'g','7812',NOW()-INTERVAL 2 DAY),
        (513,'h',NULL,NOW()-INTERVAL 2 DAY), (12288,'j','7812',NOW()-INTERVAL 2 DAY)");
    $other = ['q'=>'7812'];
    verifyCount($service, $other, 3, true);
    $mysqli->query("UPDATE $tbl SET cookies=NULL WHERE id=512");
    $mysqli->query("DELETE FROM $tbl WHERE id=12288");
    $before = $mysqli->repairs;
    verifyCount($service, $other, 1, true);
    if ($mysqli->repairs === $before) throw new RuntimeException('Нет пересчёта изменившейся группы');
    // Изменение между снимком индекса и чтением группы вынуждает пересчёт.
    $mysqli->beforeRepair = function () use ($mysqli, $tbl) {
        $mysqli->query("UPDATE $tbl SET cookies='7812' WHERE id=513");
    };
    verifyCount($service, $other, 2, true);
    if ($mysqli->beforeRepair) throw new RuntimeException('Не проверена конкурентная запись');
    $mysqli->query("UPDATE $tbl SET login='7812' WHERE id=511");
    verifyCount($service, $other, 1, false);
    echo "OK: счётчик после обновлений, удаления, восстановления и точного совпадения\n";
} finally {
    $mysqli->query("DROP TABLE $tbl");
}
