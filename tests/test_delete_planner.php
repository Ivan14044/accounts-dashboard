<?php
/**
 * Тесты расчёта удаления в корзину ({@see DeletePlanner}).
 *
 * Зачем. Окно проверки на валидность отправляет в корзину невалидных, а
 * между проверкой и нажатием может пройти сколько угодно времени. Если за
 * это время аккаунт перевели в другой статус (внешняя программа взяла его в
 * работу, коллега переложил), удалять его по старому результату нельзя.
 * Окно присылает статус, который был у аккаунта при проверке; расчёт
 * откладывает тех, у кого он с тех пор сменился. Плюс отпечаток набора —
 * как у смены статуса ({@see BulkStatusPlanner}): если между вопросом
 * «удалить N?» и «да» набор изменился, сервер ничего не удаляет.
 *
 * Инварианты:
 *   - удаляются только живые строки, чей статус равен присланному при
 *     проверке; сравнение строгое ('Used' ≠ 'used' — коллация MySQL
 *     регистронезависимая и склеила бы их);
 *   - id без присланного статуса не сверяются (старое окно, таблица);
 *   - в корзине / стёртые считаются отдельно, не теряются молча;
 *   - отпечаток зависит от набора на удаление и не зависит от порядка;
 *   - присланная сверка разбирается безопасно: мусор не роняет запрос и не
 *     превращается в «статус пустой».
 *
 * Запуск: php tests/test_delete_planner.php   (код выхода 0 = успех)
 */

set_error_handler(function ($errno, $errstr, $errfile, $errline) {
    throw new ErrorException($errstr, 0, $errno, $errfile, $errline);
});

require_once __DIR__ . '/../includes/DeletePlanner.php';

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

$rows = [
    ['id' => 1, 'status' => 'locked_no_way'],
    ['id' => 2, 'status' => 'locked_no_way'],
    ['id' => 3, 'status' => 'used'],          // при проверке был locked_no_way
    ['id' => 4, 'status' => 'video_selfie'],
    ['id' => 5, 'status' => 'Locked_no_way'], // регистр сменился — это другой статус
    ['id' => 6, 'status' => null],
];

echo "Без сверки (таблица, старое окно):\n";
$p = DeletePlanner::plan([1, 2, 3, 4, 7, 7, '2'], $rows, null);
check($p['requested'] === 5, 'запрошено 5 разных id (повторы и "2" склеены)');
check($p['found'] === 4 && $p['missing'] === 1, 'найдено 4, в корзине или стёрт 1');
check($p['moved'] === 0, 'без сверки никто не отложен');
check($p['change'] === 4 && $p['change_ids'] === [1, 2, 3, 4], 'удалить 4, id по возрастанию');
check($p['from'][0] === ['status' => 'locked_no_way', 'count' => 2], 'откуда — по убыванию числа');

echo "Со сверкой статуса при проверке:\n";
$expect = [1 => 'locked_no_way', 2 => 'locked_no_way', 3 => 'locked_no_way', 4 => 'video_selfie', 5 => 'locked_no_way', 6 => ''];
$p = DeletePlanner::plan([1, 2, 3, 4, 5, 6, 8], $rows, $expect);
check($p['change_ids'] === [1, 2, 4, 6], 'удаляются только те, чей статус не менялся (NULL = пусто)');
check($p['moved'] === 2, 'двое сменили статус после проверки — отложены');
check($p['moved_to'] === [['status' => 'Locked_no_way', 'count' => 1], ['status' => 'used', 'count' => 1]], 'куда ушли — видно, при равенстве по имени');
check($p['missing'] === 1 && $p['found'] === 6, 'id 8 — в корзине или стёрт');
$q = DeletePlanner::plan([1, 2, 3], $rows, [1 => 'locked_no_way']);
check($q['change_ids'] === [1, 2, 3], 'id без присланного статуса не сверяются');

echo "Отпечаток:\n";
$a = DeletePlanner::plan([1, 2, 4], $rows, null);
$b = DeletePlanner::plan([4, 2, 1], array_reverse($rows), null);
$c = DeletePlanner::plan([1, 2], $rows, null);
check($a['fingerprint'] === $b['fingerprint'], 'не зависит от порядка');
check($a['fingerprint'] !== $c['fingerprint'], 'меняется вместе с набором');
require_once __DIR__ . '/../includes/BulkStatusPlanner.php';
$s = BulkStatusPlanner::plan([1, 2, 4], $rows, 'x');
check($a['fingerprint'] !== $s['fingerprint'], 'не совпадает с отпечатком смены статуса того же набора');
check(!array_key_exists('change_ids', DeletePlanner::summary($a)) && DeletePlanner::summary($a)['change'] === 3, 'в ответ окну id не уходят');

echo "Пусто:\n";
$e = DeletePlanner::plan([], [], null);
check($e['requested'] === 0 && $e['change'] === 0 && $e['change_ids'] === [], 'пустой запрос — пустой план');

echo "Разбор присланной сверки:\n";
$n = DeletePlanner::normalizeExpect([
    ['status' => 'locked_no_way', 'ids' => [1, '2', 0, -5, 'x', 2.5]],
    ['status' => '', 'ids' => [6]],
    ['status' => ['bad'], 'ids' => [9]],
    ['ids' => [10]],
    'мусор',
    ['status' => 'a', 'ids' => 'не список'],
]);
check($n === [1 => 'locked_no_way', 2 => 'locked_no_way', 6 => ''], 'берутся только целые id > 0 и строковый статус');
check(DeletePlanner::normalizeExpect(null) === null, 'нет сверки — null');
check(DeletePlanner::normalizeExpect('строка') === null, 'не список — null (сверки нет), а не пустой статус у всех');
check(DeletePlanner::normalizeExpect([]) === null, 'пустой список — сверки нет');
$dup = DeletePlanner::normalizeExpect([['status' => 'a', 'ids' => [1]], ['status' => 'b', 'ids' => [1]]]);
check($dup === [1 => null], 'один id в двух статусах — помечен как противоречивый');
check(DeletePlanner::plan([1], [['id' => 1, 'status' => 'a']], $dup)['change'] === 0, 'противоречивую сверку не удаляем');

echo "\n" . ($failures === 0 ? "OK" : "FAILED") . ": $checks проверок, провалов $failures\n";
exit($failures === 0 ? 0 : 1);
