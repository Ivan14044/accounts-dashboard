<?php
/**
 * Тест: из условия запроса убирается только ведущее WHERE, а не каждое.
 *
 * Запуск:  php tests/test_where_body.php
 * Код выхода: 0 — прошло, 1 — есть падения.
 *
 * Зачем (воспроизведено на стенде 05.12.2026). Подсчёт строк по фильтру
 * (AccountsRepository::getAccountsCount) делал str_replace('WHERE ', '', …) —
 * и вырезал WHERE и внутри подзапроса избранного:
 *
 *   EXISTS (SELECT 1 FROM account_favorites account_favorites.account_id = …)
 *
 * MySQL отвечал «error in your SQL syntax», и страница избранного, перейдя на
 * прямой подсчёт «Всего», показала ошибку вместо списка. Подзапрос в фильтре
 * не один (избранное — первый), поэтому правило проверяется на чистой функции.
 */

set_error_handler(static function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

require_once __DIR__ . '/../includes/FilterBuilder.php';

$failures = 0;
$passed   = 0;

function wbCheck(string $name, bool $ok, string $detail = ''): void {
    global $passed, $failures;
    if ($ok) {
        $passed++;
        echo "  ✓ $name\n";
    } else {
        $failures++;
        echo "  ✗ $name" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

echo "── FilterBuilder::whereBody()\n";
wbCheck('функция есть', method_exists('FilterBuilder', 'whereBody'));
if (method_exists('FilterBuilder', 'whereBody')) {
    $fav = FilterBuilder::favoritesExistsClause('accounts');
    $cases = array(
        array('WHERE deleted_at IS NULL', 'deleted_at IS NULL'),
        array('', ''),
        array('  WHERE a = ?', 'a = ?'),
        array('WHERE deleted_at IS NULL AND ' . $fav, 'deleted_at IS NULL AND ' . $fav),
        array('WHERE ' . $fav . ' AND status = ?', $fav . ' AND status = ?'),
        array('deleted_at IS NULL', 'deleted_at IS NULL'),
    );
    foreach ($cases as $i => $c) {
        $got = FilterBuilder::whereBody($c[0]);
        wbCheck('случай ' . ($i + 1) . ': ' . substr($c[0], 0, 40), $got === $c[1], 'получили: ' . $got);
    }
    wbCheck('WHERE внутри подзапроса избранного на месте',
        strpos(FilterBuilder::whereBody('WHERE ' . $fav), 'WHERE') !== false
        && strpos($fav, 'WHERE') !== false);
}

echo "── Подсчёт строк пользуется ею\n";
$src = (string)file_get_contents(__DIR__ . '/../includes/repositories/AccountsRepoSelectTrait.php');
$at = strpos($src, 'public function getAccountsCount(');
$body = $at !== false ? substr($src, $at, 600) : '';
wbCheck('getAccountsCount() снимает только ведущее WHERE',
    strpos($body, 'FilterBuilder::whereBody(') !== false && strpos($body, "str_replace('WHERE '") === false);

echo "── Нигде в коде условие не режется str_replace('WHERE ', …)\n";
// Удаление и восстановление «всем по фильтру» резали условие тем же способом:
// «Удалить все по фильтру» с «Только избранные» падало с ошибкой базы
// (на настоящем MySQL — tests/integration_favorites_filter_mysql.php).
$offenders = array();
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../includes', FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    if (substr($file->getFilename(), -4) !== '.php') {
        continue;
    }
    $code = (string)file_get_contents($file->getPathname());
    if (preg_match('/str_replace\(\s*[\'"]WHERE /', $code) === 1) {
        $offenders[] = str_replace(dirname(__DIR__) . '/', '', $file->getPathname());
    }
}
wbCheck('в includes/ нет str_replace(\'WHERE \', …)', empty($offenders), implode(', ', $offenders));
$del = (string)file_get_contents(__DIR__ . '/../includes/repositories/AccountsRepoDeleteTrait.php');
wbCheck('удаление/восстановление по фильтру пользуются whereBody (3 места)',
    substr_count($del, 'FilterBuilder::whereBody(') === 3);

echo "\n";
if ($failures > 0) {
    echo "ПРОВАЛ: $failures (пройдено $passed)\n";
    exit(1);
}
echo "OK: $passed проверок\n";
exit(0);
