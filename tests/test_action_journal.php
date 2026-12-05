<?php
/**
 * Тесты журнала действий: можно ли отменить операцию и почему нет
 * ({@see UndoService::undoability()}), и форма строки журнала для окна
 * ({@see UndoService::presentAction()}).
 *
 * Почему это покрыто тестом: журнал показывает кнопку «Отменить» у ЛЮБОЙ
 * операции, а не только у последней. Кнопка у того, что отменить нельзя
 * (уже отменено, сама отмена, тип без отката, ничего не изменилось), — это
 * обещание, которое сервер потом не выполнит. А пропавшая кнопка у того,
 * что можно, — потерянная возможность вернуть данные.
 *
 * Запуск: php tests/test_action_journal.php   (код выхода 0 = успех)
 */

set_error_handler(function ($errno, $errstr, $errfile, $errline) {
    throw new ErrorException($errstr, 0, $errno, $errfile, $errline);
});

require_once __DIR__ . '/../includes/UndoService.php';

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

function act(array $over = []) {
    return array_merge([
        'id' => '7',
        'action_type' => 'update_status',
        'table_name' => 'accounts',
        'description' => 'Смена статуса на «sold» (3 акк.)',
        'affected_count' => '3',
        'created_at' => '2026-12-05 10:00:00',
        'undone_at' => null,
        'undo_action_id' => null,
    ], $over);
}

echo "── Что можно отменить\n";
foreach (['update_status', 'update_field', 'bulk_update_field', 'delete', 'mass_transfer'] as $type) {
    $u = UndoService::undoability(act(['action_type' => $type]));
    check($u['can_undo'] === true && $u['reason'] === null, "«{$type}» — можно отменить");
}

echo "── Что нельзя и почему\n";
$u = UndoService::undoability(act(['undone_at' => '2026-12-05 10:05:00']));
check($u['can_undo'] === false && strpos($u['reason'], 'отменено') !== false, 'уже отменённое — нельзя, причина «уже отменено»');
$u = UndoService::undoability(act(['action_type' => 'undo']));
check($u['can_undo'] === false && $u['reason'] !== null, 'сама отмена — нельзя');
$u = UndoService::undoability(act(['action_type' => 'export']));
check($u['can_undo'] === false && $u['reason'] !== null, 'неизвестный тип — нельзя');
$u = UndoService::undoability(act(['affected_count' => '0']));
check($u['can_undo'] === false && $u['reason'] !== null, 'ничего не изменено — нечего отменять');

echo "── Строка для окна\n";
$p = UndoService::presentAction(act(['undone_at' => '2026-12-05 10:05:00', 'undo_action_id' => '9']));
check($p['id'] === 7 && $p['affected_count'] === 3, 'числа приведены к int');
check($p['undo_action_id'] === 9, 'ссылка на отмену — int');
check($p['can_undo'] === false && is_string($p['reason']), 'can_undo и reason на месте');
check($p['undone'] === true, 'флаг «отменено»');
check(!array_key_exists('username', $p), 'имя входа в базу в окно не уходит');
$p = UndoService::presentAction(act());
check($p['undone'] === false && $p['undo_action_id'] === null, 'не отменённое: undone=false, ссылки нет');

echo "\n";
if ($failures > 0) {
    echo "ПРОВАЛ: $failures из $checks проверок\n";
    exit(1);
}
echo "OK: $checks проверок\n";
exit(0);
