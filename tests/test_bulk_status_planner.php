<?php
/**
 * Тесты расчёта массовой смены статуса ({@see BulkStatusPlanner::plan()}).
 *
 * Почему это покрыто тестом: по этому расчёту сервер решает, КАКИЕ строки
 * переписать, а окно «Изменить статус» показывает человеку число до нажатия.
 * Ошибка здесь = либо тронуты не те аккаунты, либо человеку показали одно
 * число, а изменили другое. Главные инварианты:
 *   - строка, которая уже стоит ровно в нужном статусе, не меняется и не
 *     считается «изменённой» (раньше ей просто сдвигалась дата правки, и она
 *     попадала в число «обновлено»);
 *   - сравнение строгое: 'Used' и 'used' — разные статусы (коллация MySQL
 *     регистронезависимая и склеила бы их);
 *   - id, которых нет среди живых строк (удалён насовсем или в корзине),
 *     не теряются молча, а считаются отдельной кучкой;
 *   - отпечаток набора меняется, если поменялся набор или целевой статус, и
 *     не зависит от порядка строк.
 *
 * Запуск: php tests/test_bulk_status_planner.php   (код выхода 0 = успех)
 */

// На проде error_reporting=E_ALL, и Warning обрывает ответ.
// Поэтому в тесте любой Warning/Notice — это падение.
set_error_handler(function ($errno, $errstr, $errfile, $errline) {
    throw new ErrorException($errstr, 0, $errno, $errfile, $errline);
});

require_once __DIR__ . '/../includes/BulkStatusPlanner.php';

$failures = 0;
$checks   = 0;

function check($condition, $message) {
    global $failures, $checks;
    $checks++;
    if ($condition) {
        echo "  ✓ $message\n";
    } else {
        echo "  ✗ $message\n";
        $failures++;
    }
}

function srow($id, $status) {
    return ['id' => $id, 'status' => $status];
}

echo "── Режим «выбранные»: три кучки\n";
$plan = BulkStatusPlanner::plan(
    [1, 2, 3, 4, 5, 6],
    [srow(1, 'new'), srow(2, 'new'), srow(3, 'sold'), srow(4, 'used'), srow(5, null)],
    'sold'
);
check($plan['requested'] === 6, 'запрошено 6');
check($plan['found'] === 5, 'найдено 5 живых строк');
check($plan['missing'] === 1, 'одного id нет среди живых (удалён или в корзине)');
check($plan['already'] === 1, 'один уже стоит в «sold» — его не трогаем');
check($plan['change'] === 4, 'изменятся 4');
$ids = $plan['change_ids'];
sort($ids);
check($ids === [1, 2, 4, 5], 'изменятся ровно 1, 2, 4, 5 (без уже стоящего 3 и без пропавшего 6)');

echo "── Откуда уходят строки\n";
$from = [];
foreach ($plan['from'] as $f) {
    $from[$f['status']] = $f['count'];
}
check($from === ['new' => 2, '' => 1, 'used' => 1], 'разбивка: new 2, пустой 1, used 1 — по убыванию, при равенстве по имени');
check(array_keys($from) === ['new', '', 'used'], 'порядок разбивки стабилен');

echo "── Строгое сравнение статусов\n";
$plan = BulkStatusPlanner::plan([1, 2], [srow(1, 'Used'), srow(2, 'used')], 'used');
check($plan['change'] === 1 && $plan['change_ids'] === [1], "'Used' → 'used' — это изменение, 'used' → 'used' — нет");
check($plan['already'] === 1, 'ровно один уже в статусе');
$plan = BulkStatusPlanner::plan([1], [srow(1, 'used ')], 'used');
check($plan['change'] === 1, 'хвостовой пробел — другой статус');

echo "── Пустой статус и null\n";
$plan = BulkStatusPlanner::plan([1, 2], [srow(1, ''), srow(2, null)], 'x');
check($plan['change'] === 2, 'пустой и null оба меняются');
check(count($plan['from']) === 1 && $plan['from'][0]['status'] === '' && $plan['from'][0]['count'] === 2,
    'пустой и null в разбивке — одна строка «пустой статус»');

echo "── Дубли на входе\n";
$plan = BulkStatusPlanner::plan([1, 1, 2, '2', 3], [srow(1, 'a'), srow(1, 'a'), srow(2, 'b')], 'z');
check($plan['requested'] === 3, 'повторы id в запросе считаются один раз (и строка "2" = число 2)');
check($plan['found'] === 2, 'повтор строки из базы считается один раз');
check($plan['change'] === 2, 'изменятся 2');
check($plan['missing'] === 1, 'не найден 1 (id 3)');

echo "── Строка, которую не запрашивали, не попадает в изменение\n";
$plan = BulkStatusPlanner::plan([1], [srow(1, 'a'), srow(99, 'a')], 'z');
check($plan['change_ids'] === [1], 'id 99 не запрашивали — не трогаем');
check($plan['found'] === 1, 'и не считаем найденным');

echo "── Режим «по фильтру»: запрошено ровно то, что нашлось\n";
$plan = BulkStatusPlanner::plan(null, [srow(10, 'a'), srow(11, 'z'), srow(12, 'b')], 'z');
check($plan['requested'] === 3 && $plan['found'] === 3 && $plan['missing'] === 0, 'запрошено = найдено = 3, пропавших нет');
check($plan['already'] === 1 && $plan['change'] === 2, 'уже 1, изменятся 2');

echo "── Пустые входы\n";
$plan = BulkStatusPlanner::plan([], [], 'z');
check($plan['requested'] === 0 && $plan['change'] === 0 && $plan['change_ids'] === [] && $plan['from'] === [],
    'ничего не запрошено — пустой план без ошибок');
$plan = BulkStatusPlanner::plan(null, [], 'z');
check($plan['change'] === 0 && is_string($plan['fingerprint']) && $plan['fingerprint'] !== '',
    'фильтр ничего не нашёл — план пустой, отпечаток всё равно есть');
$threw = false;
try {
    BulkStatusPlanner::plan([1], [srow(1, 'a')], '');
} catch (InvalidArgumentException $e) {
    $threw = true;
}
check($threw, 'пустой целевой статус — исключение, а не «поменять всем на пусто»');

echo "── Отпечаток набора\n";
$a = BulkStatusPlanner::plan([1, 2, 3], [srow(1, 'a'), srow(2, 'a'), srow(3, 'b')], 'z');
$b = BulkStatusPlanner::plan([3, 2, 1], [srow(3, 'b'), srow(1, 'a'), srow(2, 'a')], 'z');
check($a['fingerprint'] === $b['fingerprint'], 'порядок строк и id не влияет на отпечаток');
$c = BulkStatusPlanner::plan([1, 2, 3], [srow(1, 'a'), srow(2, 'a'), srow(3, 'z')], 'z');
check($a['fingerprint'] !== $c['fingerprint'], 'одна строка успела встать в целевой статус — отпечаток другой');
$d = BulkStatusPlanner::plan([1, 2, 3], [srow(1, 'a'), srow(2, 'a'), srow(3, 'b')], 'y');
check($a['fingerprint'] !== $d['fingerprint'], 'другой целевой статус — другой отпечаток (показ для «z» не годится для «y»)');
$e = BulkStatusPlanner::plan([1, 2, 3], [srow(1, 'a'), srow(2, 'c'), srow(3, 'b')], 'z');
check($a['fingerprint'] === $e['fingerprint'], 'исходный статус сменился, но набор и цель те же — отпечаток прежний');
check((bool)preg_match('/^[0-9a-f]{40}$/', $a['fingerprint']), 'отпечаток — 40 шестнадцатеричных знаков');

echo "── Сводка для ответа сервера\n";
$s = BulkStatusPlanner::summary($a);
check(!isset($s['change_ids']), 'в сводке нет списка id (ответ не раздуваем десятками тысяч чисел)');
check($s['change'] === 3 && $s['requested'] === 3 && $s['fingerprint'] === $a['fingerprint'], 'числа и отпечаток на месте');
check($s['from'] === $a['from'], 'разбивка на месте');

echo "── Большой набор\n";
$req = range(1, 50000);
$rows = [];
foreach ($req as $id) {
    $rows[] = srow($id, $id % 2 ? 'odd' : 'even');
}
$t = microtime(true);
$plan = BulkStatusPlanner::plan($req, $rows, 'odd');
$ms = (microtime(true) - $t) * 1000;
check($plan['change'] === 25000 && $plan['already'] === 25000, '50 000 строк: 25 000 изменятся, 25 000 уже на месте');
check($ms < 2000, sprintf('расчёт 50 000 строк быстрее 2 с (%.0f мс)', $ms));

echo "\n";
if ($failures > 0) {
    echo "ПРОВАЛ: $failures из $checks проверок\n";
    exit(1);
}
echo "OK: $checks проверок\n";
exit(0);
