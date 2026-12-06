<?php
/**
 * Тест: что загрузка файла пишет в журнал — чистые правила, без базы.
 *
 * Запуск:  php tests/test_import_journal.php
 * Код выхода: 0 — прошло, 1 — есть падения.
 *
 * Зачем этот тест существует. До 06.12.2026 загрузка файла с аккаунтами не
 * оставляла в журнале (account_history) ни строки: опечатка в строке типов
 * ('issss' на четыре значения) срывала вставку — см. шапку
 * tests/integration_import_audit_mysql.php, там полный путь на живой базе.
 * Интеграционный тест гоняется только на PHP 8.2, а прод старее 7.4, поэтому
 * правила «какие строки и с какими значениями» вынесены в класс без базы
 * (includes/ImportJournal.php) и проверяются здесь на обеих границах.
 *
 * Что стережём:
 *   1. секреты не попадают в журнал. Общий список скрываемых полей
 *      (AuditLogger::sensitiveFields) не знает full_cookies — на проде это
 *      настоящая колонка, ~33 КБ кук на аккаунт; прежний код загрузки скрывал
 *      всего четыре поля и выложил бы в журнал ещё и код 2FA с first_cookie;
 *   2. длинное значение не раздувает журнал: в режиме «Обновить» строка
 *      журнала пишется на каждое заполненное поле каждого аккаунта;
 *   3. при создании — ровно три строки на аккаунт, при обновлении — общая
 *      строка и по строке на каждое поле, которое репозиторий реально записал;
 *   4. сервис больше не собирает вставку в журнал сам (одной командой на все
 *      строки — так он и упирался в потолок MySQL в 65 535 значений) и ловит
 *      сбой журнала любого вида, а не только Exception;
 *   5. страница журнала (admin_logs.php) подписывает события загрузки
 *      по-русски, а не служебными словами.
 */

set_error_handler(static function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

$failures = 0;
$passed   = 0;

/**
 * Фиксирует результат проверки.
 *
 * @param string $name Что проверяли
 * @param bool $ok Прошло ли
 * @param string $detail Подробности при провале
 * @return void
 */
function ijCheck($name, $ok, $detail = '')
{
    global $passed, $failures;
    if ($ok) {
        $passed++;
        echo "  [OK]   $name\n";
    } else {
        $failures++;
        echo "  [FAIL] $name" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

echo "\n=== Журнал загрузки файла: правила ===\n\n";

$classFile = __DIR__ . '/../includes/ImportJournal.php';
ijCheck('includes/ImportJournal.php существует', is_file($classFile));
if (!is_file($classFile)) {
    echo "\nБез него остальные проверки бессмысленны.\n";
    exit(1);
}
require_once $classFile;

// ── 1. Что считается секретом ──
$secret = array(
    'password', 'email_password', 'token', 'cookies', 'first_cookie', 'two_fa',
    // чего нет в общем списке AuditLogger, но что есть на проде
    'full_cookies', 'passkey',
    // регистр и похожие имена — колонок на проде 173, список неполон заведомо
    'Password', 'TWO_FA', 'cookies_backup', 'access_token', 'api_key', 'client_secret', 'mail_pass',
);
foreach ($secret as $field) {
    ijCheck("«{$field}» — секрет", ImportJournal::isSecretField($field));
}
$plain = array('login', 'status', 'email', 'geo', 'notes', 'social_url', 'id_soc_account', 'user_agent', 'first_name', 'phone_removed');
foreach ($plain as $field) {
    ijCheck("«{$field}» — не секрет", !ImportJournal::isSecretField($field));
}

// ── 2. Значение для журнала ──
ijCheck('секрет скрыт целиком', ImportJournal::journalValue('full_cookies', 'c_user=1; xs=TOP') === '[СКРЫТО]');
ijCheck('пустой секрет тоже пишется как скрытый — по строке журнала нельзя понять, что там было',
    ImportJournal::journalValue('password', '') === '[СКРЫТО]');
ijCheck('обычное значение — как есть', ImportJournal::journalValue('geo', 'US') === 'US');
ijCheck('число становится строкой', ImportJournal::journalValue('limit_rk', 250) === '250');
ijCheck('ноль не теряется', ImportJournal::journalValue('limit_rk', 0) === '0');
ijCheck('null — пустая строка', ImportJournal::journalValue('geo', null) === '');

$limit = ImportJournal::MAX_VALUE_LENGTH;
$exact = str_repeat('я', $limit);
ijCheck('значение ровно в предел не трогается', ImportJournal::journalValue('notes', $exact) === $exact);

$long = str_repeat('я', $limit + 300);
$clipped = ImportJournal::journalValue('notes', $long);
ijCheck('длинное значение обрезается по символам, а не по байтам',
    mb_substr($clipped, 0, $limit, 'UTF-8') === $exact && mb_check_encoding($clipped, 'UTF-8'),
    'длина: ' . mb_strlen($clipped, 'UTF-8'));
ijCheck('об обрезке сказано в самой строке — с настоящей длиной',
    strpos($clipped, (string)($limit + 300)) !== false && $clipped !== $exact,
    $clipped === $exact ? 'пометки нет' : mb_substr($clipped, $limit, 60, 'UTF-8'));
ijCheck('обрезанное значение заметно короче исходного', mb_strlen($clipped, 'UTF-8') < $limit + 60);

// ── 3. Строки при создании ──
$rows = ImportJournal::createdRows(17, array('login' => 'user17', 'status' => 'new', 'password' => 'PW', 'geo' => 'US'));
ijCheck('создание: три строки — «создан», логин, статус',
    $rows === array(
        array(17, 'account_created', 'Импорт: user17'),
        array(17, 'login', 'user17'),
        array(17, 'status', 'new'),
    ),
    json_encode($rows, JSON_UNESCAPED_UNICODE));

$rows = ImportJournal::createdRows(18, array('login' => '  spaced  ', 'status' => ''));
ijCheck('создание: пустой статус строкой не пишется, логин в подписи без пробелов по краям',
    count($rows) === 2 && $rows[0][2] === 'Импорт: spaced' && $rows[1][1] === 'login',
    json_encode($rows, JSON_UNESCAPED_UNICODE));

$rows = ImportJournal::createdRows(19, array());
ijCheck('создание без данных строки: одна строка «создан» с номером вместо логина',
    $rows === array(array(19, 'account_created', 'Импорт: ID#19')),
    json_encode($rows, JSON_UNESCAPED_UNICODE));

// ── 4. Строки при обновлении ──
$data = array(
    'login' => 'FILE_LOGIN', 'status' => 'sold', 'geo' => 'DE', 'email' => '',
    'password' => 'PW-NEW', 'full_cookies' => 'c_user=1', 'limit_rk' => 0,
);
// Список полей приходит от репозитория: это то, что реально ушло в UPDATE
$rows = ImportJournal::updatedRows(5, 'db_login', $data, array('status', 'geo', 'password', 'full_cookies', 'limit_rk'));
ijCheck('обновление: общая строка и по строке на каждое записанное поле',
    $rows === array(
        array(5, 'bulk_update', 'Импорт (обновление): db_login'),
        array(5, 'status', 'sold'),
        array(5, 'geo', 'DE'),
        array(5, 'password', '[СКРЫТО]'),
        array(5, 'full_cookies', '[СКРЫТО]'),
        array(5, 'limit_rk', '0'),
    ),
    json_encode($rows, JSON_UNESCAPED_UNICODE));

$rows = ImportJournal::updatedRows(6, 'db_login', array('status' => 'sold'), array());
ijCheck('обновление без полей: только общая строка', count($rows) === 1 && $rows[0][1] === 'bulk_update');

$rows = ImportJournal::updatedRows(7, 'db_login', array('status' => 'sold'), array('status', 'ghost'));
ijCheck('поле, которого нет в строке файла, в журнал не попадает', count($rows) === 2 && $rows[1][1] === 'status',
    json_encode($rows, JSON_UNESCAPED_UNICODE));

// ── 5. Сервис не собирает вставку сам ──
$service = (string)file_get_contents(__DIR__ . '/../includes/services/AccountsServiceCreateTrait.php');
ijCheck('сервис не пишет в account_history своим запросом',
    stripos($service, 'INSERT INTO account_history') === false);
ijCheck('сервис не ищет аккаунты в таблице с зашитым именем',
    preg_match('/FROM\s+accounts\b/i', $service) !== 1);
ijCheck('сбой журнала ловится любой (Throwable): на PHP 8 mysqli бросает Error, а не Exception',
    preg_match('/catch\s*\(\s*\\\\?Throwable\b/', $service) === 1);
ijCheck('строки журнала отдаются записывающему частями, а не одним куском',
    strpos($service, 'ImportJournal::FLUSH_ROWS') !== false);

$logger = (string)file_get_contents(__DIR__ . '/../includes/AuditLogger.php');
ijCheck('у журнала есть метод для готовых строк разных аккаунтов',
    preg_match('/public\s+function\s+logNewValues\s*\(/', $logger) === 1);

// ── 6. Страница журнала подписывает события загрузки по-русски ──
// Имя «поля» у этих строк — служебное слово; без подписи в колонке «Действие»
// и в списке «Тип действия» стояло бы «account_created» / «bulk_update».
// Подписи живут в двух местах страницы: для таблицы (PHP) и для окна
// подробностей (JS) — должны быть в обоих.
$logsPage = (string)file_get_contents(__DIR__ . '/../admin_logs.php');
foreach (array(ImportJournal::EVENT_CREATED => 'Загружен из файла', ImportJournal::EVENT_UPDATED => 'Обновлён из файла') as $event => $label) {
    $found = preg_match_all('/\'' . preg_quote($event, '/') . '\'\s*=>\s*\'' . preg_quote($label, '/') . '\'/u', $logsPage);
    ijCheck("страница журнала подписывает «{$event}» как «{$label}» — и в таблице, и в окне подробностей",
        $found === 2, 'найдено мест: ' . (int)$found);
}

echo "\n──────────────────────────────────────────────────\n";
echo "Результат: $passed пройдено, $failures провалено\n";
echo "──────────────────────────────────────────────────\n\n";

exit($failures > 0 ? 1 : 0);
