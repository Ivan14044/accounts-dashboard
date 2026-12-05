<?php
/**
 * Тест: журнал действий собран целиком — разметка, скрипт, подключение и
 * серверный список ссылаются друг на друга.
 *
 * Зачем: журнал живёт в пяти файлах (шаблон, модуль, манифест бандлов,
 * dashboard-main.js, undo.php). Переименуй id в шаблоне — модуль молча
 * выключится (init() ищет элементы и выходит, если их нет), и кнопка
 * «Журнал» просто перестанет открываться без единой ошибки в консоли.
 * Логику списка и отмены стерегут tests/test_action_journal.php и
 * tests/integration_action_journal_mysql.php.
 *
 * Запуск:  php tests/test_action_journal_markup.php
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

$template = src('templates/dashboard.php');
$module   = src('assets/js/modules/action-journal.js');
$main     = src('assets/js/modules/dashboard-main.js');
$endpoint = src('undo.php');

require_once $ROOT . '/includes/AssetBundles.php';
$sync = AssetBundles::all()['dashboard.sync.js'];

echo "── Разметка и скрипт\n";
foreach (['actionJournalBtn', 'actionJournal', 'actionJournalList', 'actionJournalState', 'actionJournalMore', 'actionJournalNotice'] as $id) {
    check("в шаблоне есть #{$id}", substr_count($template, 'id="' . $id . '"') === 1);
    check("модуль ищет #{$id}", strpos($module, "getElementById('" . $id . "')") !== false);
}
check('панель — offcanvas Bootstrap', preg_match('/class="offcanvas offcanvas-end[^"]*"[^>]*id="actionJournal"/', $template) === 1);
check('у панели есть заголовок для чтения с экрана', strpos($template, 'aria-labelledby="actionJournalTitle"') !== false
    && strpos($template, 'id="actionJournalTitle"') !== false);
check('у кнопки закрытия есть подпись', preg_match('/data-bs-dismiss="offcanvas"\s+aria-label="[^"]+"/', $template) === 1);

echo "── Подключение\n";
$posJournal = array_search('assets/js/modules/action-journal.js', $sync, true);
$posUndo    = array_search('assets/js/modules/undo.js', $sync, true);
$posToast   = array_search('assets/js/toast.js', $sync, true);
check('модуль в бандле dashboard.sync.js', $posJournal !== false);
check('модуль после undo.js и toast.js (зовёт их через window)',
    $posJournal !== false && $posUndo !== false && $posToast !== false
    && $posJournal > $posUndo && $posJournal > $posToast);
check('модуль запускается из dashboard-main.js', strpos($main, 'window.DashboardActionJournal.init()') !== false);
check('модуль наружу — один объект', strpos($module, 'window.DashboardActionJournal = {') !== false);

echo "── Поведение, которое легко сломать\n";
check('список берётся из undo.php?list=1', strpos($module, "'list=1") !== false && strpos($endpoint, "\$_GET['list']") !== false);
check('сервер отдаёт время базы для «N мин назад»', strpos($endpoint, "'server_now'") !== false);
check('подтверждение без системного окна confirm()', !preg_match('/(?<![\w])confirm\(/', $module));
check('тосты только через window.Toast', !preg_match('/(?<![.\w])Toast\.(success|error|warning|info)\(/', $module));
check('текст строк — через textContent, без innerHTML', strpos($module, 'innerHTML') === false);
check('число пропущенных при отмене показывается', strpos($module, 'skipped_conflict') !== false);

echo "\n";
if ($failures > 0) {
    echo "ПРОВАЛ: $failures (пройдено $passed)\n";
    exit(1);
}
echo "OK: $passed проверок\n";
exit(0);
