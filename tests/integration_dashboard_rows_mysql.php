<?php
// Выборка таблицы должна давать тот же HTML, тот же JSON и тот же порядок,
// что и полные строки. Включая различия ПОСЛЕ видимого фрагмента текста.
if (!getenv('TEST_DB_HOST')) { exit("SKIP: TEST_DB_HOST\n"); }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$mysqli = new mysqli(getenv('TEST_DB_HOST'), getenv('TEST_DB_USER') ?: 'root',
    getenv('TEST_DB_PASS') ?: '', getenv('TEST_DB_NAME') ?: 'dashboard_test',
    (int)(getenv('TEST_DB_PORT') ?: 3306));
$mysqli->set_charset('utf8mb4');
require_once __DIR__ . '/../includes/AccountsService.php';
require_once __DIR__ . '/../includes/RefreshRowsClipper.php';
require_once __DIR__ . '/../includes/Utils.php';
$_SESSION = [];

function dashboardRowsHtml($rows, $meta) {
    $ALL_COLUMNS = $meta['columns'];
    $NUMERIC_COLS = $meta['numeric'];
    $LONG_FIELDS = ['cookies', 'first_cookie', 'token', 'user_agent', 'social_url'];
    ob_start();
    include __DIR__ . '/../templates/partials/table/rows.php';
    return ob_get_clean();
}

$tbl = 'accounts_preview_' . bin2hex(random_bytes(5));
$mysqli->query("CREATE TABLE $tbl (
    id INT UNSIGNED PRIMARY KEY, login TEXT, email TEXT, password TEXT, email_password TEXT,
    status TEXT, social_url TEXT, bundle TEXT, full_cookies MEDIUMTEXT, token TEXT,
    note LONGTEXT, price INT, deleted_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
try {
    $mysqli->query("INSERT INTO $tbl (id,login,email,password,email_password,status,social_url,bundle,
            full_cookies,token,note,price) VALUES
        (1,REPEAT('x',240),REPEAT('e',240),REPEAT('p',240),REPEAT('s',240),REPEAT('a',240),
            CONCAT('https://',REPEAT('z',220)),REPEAT('b',260),REPEAT('f',33000),REPEAT('ц',200),
            CONCAT(REPEAT('ж',220),'z'),10),
        (2,'b',NULL,NULL,NULL,'ok',NULL,NULL,NULL,REPEAT('😀',201),CONCAT(REPEAT('ж',220),'a'),3),
        (3,'c',NULL,NULL,NULL,NULL,NULL,NULL,'','',NULL,3),
        (4,'d',NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,'',5)");
    $mysqli->query("INSERT INTO $tbl (id,deleted_at) VALUES (5,NOW())");
    $svc = new AccountsService($tbl);
    $filter = $svc->createFilterFromRequest([]);
    $meta = $svc->getColumnMetadata();
    $preview = $svc->getDashboardRows($filter, 'id', 'ASC', 50, 0);
    $whole = $svc->getAccounts($filter, 'id', 'ASC', 50, 0);
    if (count($preview) !== 4 || strlen($whole[0]['full_cookies']) !== 33000 ||
        strlen($preview[0]['full_cookies']) !== RefreshRowsClipper::MAX_CHARS + 1 ||
        mb_strlen($preview[0]['note'], 'UTF-8') !== RefreshRowsClipper::MAX_CHARS + 1) {
        throw new RuntimeException('Нарушен предел проекции либо усечена полная выгрузка');
    }
    if (dashboardRowsHtml($preview, $meta) !== dashboardRowsHtml($whole, $meta)) {
        throw new RuntimeException('Не совпадает HTML таблицы');
    }
    foreach (array_merge($meta['all'], ['unknown']) as $column) {
        foreach (['ASC', 'DESC'] as $dir) {
            $expected = $svc->getAccounts($filter, $column, $dir, 3, 0);
            $actual = $svc->getDashboardRows($filter, $column, $dir, 3, 0);
            if (RefreshRowsClipper::clip($expected) !== RefreshRowsClipper::clip($actual)) {
                throw new RuntimeException("Не совпадает результат для $column $dir");
            }
        }
    }
    $filter = $svc->createFilterFromRequest(['status' => ['ok']]);
    if ($svc->getDashboardRows($filter, 'id', 'ASC', 1, 0) !== [$preview[1]] ||
        $svc->getDashboardRows($filter, 'id', 'ASC', 1, 1) !== [] ||
        $svc->getAccounts($filter, 'id', 'ASC', 1, 0, false, ['note']) !==
            [['id' => 2, 'note' => $whole[1]['note']]]) {
        throw new RuntimeException('Фильтр, смещение или выборочный экспорт изменились');
    }
    echo "OK: проекция длинных полей, HTML, JSON, сортировка, фильтры, экспорт\n";
} finally {
    $mysqli->query("DROP TABLE $tbl");
}
