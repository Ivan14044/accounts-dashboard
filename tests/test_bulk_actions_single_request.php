<?php
/**
 * Тест: массовые действия над выбранными строками уходят ОДНИМ запросом,
 * а окно «Изменить статус» сначала считает, потом меняет.
 *
 * Зачем (проверено на стенде 05.12.2026): удаление 1 200 выбранных строк
 * старым кодом записалось в журнал ДВУМЯ действиями — 998 и 200, и
 * «Отменить последнее» вернуло бы только последние 200. Так же резались по
 * 1000 смена статуса, правка поля и перенос из окна проверки на валидность.
 * При сбое одной части смена статуса молча её пропускала и всё равно
 * показывала зелёное «Статус обновлён». Сервер давно принимает до 50 000 id
 * (Validator::validateIds) и сам идёт частями по 500 в одной транзакции
 * (AccountsRepoIdChunksTrait), поэтому резать на клиенте незачем.
 *
 * Логика расчёта покрыта tests/test_bulk_status_planner.php и
 * tests/integration_bulk_status_mysql.php; здесь — связи между файлами,
 * которые легко сломать правкой «на глаз».
 *
 * Запуск:  php tests/test_bulk_actions_single_request.php
 * Код выхода: 0 — прошло, 1 — есть падения.
 */

set_error_handler(static function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

$ROOT = dirname(__DIR__);
$failures = 0;
$passed   = 0;

function check(string $name, bool $ok, string $detail = ''): void {
    global $failures, $passed;
    if ($ok) {
        $passed++;
        echo "  ✓ $name\n";
    } else {
        $failures++;
        echo "  ✗ $name" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

function src(string $rel): string {
    global $ROOT;
    $path = $ROOT . '/' . $rel;
    if (!is_file($path)) {
        throw new RuntimeException("нет файла $rel");
    }
    return (string)file_get_contents($path);
}

/**
 * Кусок кода от метки до метки конца (или фиксированной длины, если конец
 * не задан). Грубо, но достаточно, чтобы искать признаки внутри одного
 * обработчика и не цеплять соседний.
 */
function sliceFrom(string $code, string $marker, int $length = 9000, string $endMarker = ''): string {
    $pos = strpos($code, $marker);
    if ($pos === false) {
        return '';
    }
    if ($endMarker !== '') {
        $end = strpos($code, $endMarker, $pos + strlen($marker));
        if ($end !== false) {
            return substr($code, $pos, $end - $pos);
        }
    }
    return substr($code, $pos, $length);
}

$modals   = src('assets/js/modules/dashboard-modals.js');
$init     = src('assets/js/dashboard-init.js');
$validate = src('assets/js/modules/dashboard-validate.js');
$template = src('templates/dashboard.php');
$validator = src('includes/Validator.php');
$endpoint = src('status_update.php');

echo "── Нарезки по 1000 на клиенте больше нет\n";
$statusHandler = sliceFrom($modals, 'function initStatusModal()', 40000, 'function initBulkEditModal()');
check('окно смены статуса найдено', $statusHandler !== '');
check('смена статуса не режет выбор на части',
    !preg_match('/slice\(\s*\w+\s*,\s*\w+\s*\+\s*(BATCH|1000)/', $statusHandler),
    'найден цикл slice(i, i + BATCH)');

$bulkHandler = sliceFrom($modals, 'function initBulkEditModal()', 20000);
check('правка поля не режет выбор на части',
    $bulkHandler !== '' && !preg_match('/const BATCH\s*=\s*1000/', $bulkHandler));

$deleteHandler = sliceFrom($init, "getElementById('confirmDelete')", 6000);
check('удаление найдено', $deleteHandler !== '');
check('удаление не режет выбор на части',
    !preg_match('/BATCH_SIZE\s*=\s*1000/', $deleteHandler));

preg_match('/validateIds\(\$ids,\s*int\s+\$maxCount\s*=\s*(\d+)/', $validator, $m);
$serverMax = isset($m[1]) ? (int)$m[1] : 0;
preg_match('/var ACTION_BATCH\s*=\s*(\d+)/', $validate, $m2);
$clientBatch = isset($m2[1]) ? (int)$m2[1] : 0;
check('окно проверки шлёт столько id, сколько принимает сервер',
    $serverMax > 0 && $clientBatch === $serverMax, "клиент $clientBatch, сервер $serverMax");

echo "── Окно «Изменить статус»: сначала расчёт\n";
// statusPreviewFrom / statusPreviewMeta («Сейчас: …», «уже в этом статусе…»)
// убраны 07.12.2026 по просьбе владельца — расчёт идёт молча
foreach (['statusScopeLine', 'statusPreview', 'statusPreviewAlert', 'statusPreviewHead'] as $id) {
    check("в разметке есть #$id", strpos($template, 'id="' . $id . '"') !== false);
    check("скрипт окна использует #$id", strpos($statusHandler, "getElementById('$id')") !== false);
}
check('расчёт запрашивается с preview: true', strpos($statusHandler, 'preview: true') !== false);
check('применение шлёт отпечаток расчёта (expect)', strpos($statusHandler, 'body.expect') !== false);
check('ответ 409 «набор изменился» обрабатывается', strpos($statusHandler, "'plan_changed'") !== false);
check('сервер знает preview и expect',
    strpos($endpoint, "\$input['preview']") !== false && strpos($endpoint, "\$input['expect']") !== false);
check('сервер отвечает 409 с кодом plan_changed',
    strpos($endpoint, "'plan_changed'") !== false && strpos($endpoint, '409') !== false);

echo "\n";
if ($failures > 0) {
    echo "ПРОВАЛ: $failures (пройдено $passed)\n";
    exit(1);
}
echo "OK: $passed проверок\n";
exit(0);
