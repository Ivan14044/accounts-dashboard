<?php
/**
 * Что загрузка файла с аккаунтами пишет в журнал (account_history).
 *
 * За что отвечает: по номеру аккаунта, его строке из файла и списку реально
 * записанных полей собирает строки журнала — какие поля и с какими значениями.
 * Саму запись делает {@see AuditLogger::logNewValues()}, вызывает всё это
 * {@see AccountsServiceCreateTrait::createAccountsBulk()}.
 *
 * Почему отдельным классом. До 06.12.2026 эти правила жили прямо в сервисе
 * вместе с ручной сборкой запроса, и запрос не работал вовсе — с самого своего
 * появления 15.04.2026: первая строка о
 * каждом аккаунте несла 4 значения, а в строку типов дописывалось 5 букв
 * ('issss'). На PHP 7 bind_param() молча отказывал (Warning, вставки нет), на
 * PHP 8 бросал ArgumentCountError. Журнал загрузки был пуст, и никто этого не
 * видел. Интеграционный тест (tests/integration_import_audit_mysql.php)
 * гоняется только на PHP 8.2, а прод старее 7.4 — поэтому правила вынесены
 * сюда, без базы, и проверяются на обеих границах
 * (tests/test_import_journal.php).
 *
 * Чего здесь осознанно НЕТ:
 *   - обращений к базе и к сессии;
 *   - старых значений: загрузка их не читает, в журнале old_value = NULL;
 *   - номера действия: загрузку нельзя отменить кнопкой «Отменить», поэтому в
 *     список действий (user_actions) она не попадает.
 */
require_once __DIR__ . '/AuditLogger.php';

class ImportJournal
{
    /** Имя «поля» у строки «аккаунт создан загрузкой» */
    const EVENT_CREATED = 'account_created';

    /** Имя «поля» у строки «аккаунт обновлён загрузкой» */
    const EVENT_UPDATED = 'bulk_update';

    /** Чем заменяется секретное значение — тот же маркер, что пишет AuditLogger */
    const HIDDEN_VALUE = '[СКРЫТО]';

    /**
     * Сколько символов значения хранит журнал загрузки.
     *
     * В режиме «Обновить» строка журнала пишется на КАЖДОЕ заполненное поле
     * каждого аккаунта (до 10 000 аккаунтов за файл). Без предела одно длинное
     * поле раздуло бы журнал на десятки мегабайт за загрузку, а поиск по
     * значениям в журнале (admin_logs.php ищет через LIKE '%…%') стал бы
     * медленнее. Старое значение загрузка не пишет и отменить её по журналу
     * нельзя, поэтому полный текст тут не нужен — нужен факт и начало.
     */
    const MAX_VALUE_LENGTH = 500;

    /**
     * По сколько строк журнала отдавать на запись за раз.
     *
     * Не для базы (AuditLogger сам режет вставку по 500), а для памяти: 10 000
     * аккаунтов × 50 полей — это полмиллиона строк журнала, и держать их все в
     * одном массиве незачем.
     */
    const FLUSH_ROWS = 2000;

    /**
     * Куски имён колонок, по которым поле считается секретом сверх общего
     * списка {@see AuditLogger::sensitiveFields()}.
     *
     * Общий список — точные имена, и на проде он неполон: там есть full_cookies
     * (настоящие куки, ~33 КБ на аккаунт) и passkey, которых в нём нет, а всего
     * колонок 173, и появляются новые. Ошибка «скрыли лишнее» стоит одной
     * строки «[СКРЫТО]» в журнале; ошибка «не скрыли» — кук или пароля открытым
     * текстом на странице журнала. Поэтому здесь сеть шире: 'pass' ловит
     * password, email_password, passkey, mail_pass (и безобидные passport).
     */
    private static $secretNameParts = array('pass', 'cookie', 'token', 'secret', 'two_fa', '2fa', 'api_key', 'private_key');

    /**
     * Секретное ли поле: его значение нельзя писать в журнал.
     *
     * @param string $field Имя колонки (регистр не важен)
     * @return bool
     */
    public static function isSecretField(string $field): bool
    {
        $name = strtolower($field);
        if (in_array($name, AuditLogger::sensitiveFields(), true)) {
            return true;
        }
        foreach (self::$secretNameParts as $part) {
            if (strpos($name, $part) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Значение поля в том виде, в каком оно ляжет в журнал.
     *
     * Секрет заменяется маркером целиком — в том числе пустой: по строке
     * журнала не должно быть видно даже того, было ли там что-то. Длинное
     * значение обрезается по СИМВОЛАМ (не по байтам — иначе кириллица рвётся
     * посередине буквы) и получает пометку с настоящей длиной, чтобы обрезка
     * не выглядела как полное значение.
     *
     * @param string $field Имя колонки
     * @param mixed  $value Значение из файла: строка, число, null
     * @return string
     */
    public static function journalValue(string $field, $value): string
    {
        if (self::isSecretField($field)) {
            return self::HIDDEN_VALUE;
        }
        if ($value === null) {
            return '';
        }
        if (is_array($value) || is_object($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE);
        }
        $text = (string)$value;

        $length = mb_strlen($text, 'UTF-8');
        if ($length <= self::MAX_VALUE_LENGTH) {
            return $text;
        }
        return mb_substr($text, 0, self::MAX_VALUE_LENGTH, 'UTF-8') . '… (всего символов: ' . $length . ')';
    }

    /**
     * Строки журнала для аккаунта, СОЗДАННОГО загрузкой.
     *
     * Три строки: «создан» с логином в подписи, логин и статус. Остальные поля
     * не пишутся: у нового аккаунта «изменением» было бы каждое поле, и журнал
     * рос бы на десятки строк за аккаунт без пользы — значения и так лежат в
     * самой записи.
     *
     * @param int   $accountId Номер созданного аккаунта
     * @param array $data      Его строка из файла: колонка => значение
     * @return array Список [account_id, field_name, new_value]
     */
    public static function createdRows(int $accountId, array $data): array
    {
        $login = trim((string)(isset($data['login']) ? $data['login'] : ''));

        $rows = array(
            array($accountId, self::EVENT_CREATED, 'Импорт: ' . ($login !== '' ? $login : 'ID#' . $accountId)),
        );
        foreach (array('login', 'status') as $field) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $value = self::journalValue($field, is_string($data[$field]) ? trim($data[$field]) : $data[$field]);
            if ($value === '') {
                continue;
            }
            $rows[] = array($accountId, $field, $value);
        }
        return $rows;
    }

    /**
     * Строки журнала для аккаунта, ОБНОВЛЁННОГО загрузкой (режим «Обновить»).
     *
     * Общая строка «обновлён» и по строке на каждое поле из $fields. Список
     * полей даёт репозиторий — это ровно то, что ушло в UPDATE
     * ({@see AccountsRepoBulkTrait::fieldsToUpdateFromImport()}): пустые поля
     * файла и логин туда не входят. Раньше сервис угадывал список сам по
     * строке файла, а саму строку искал по логину — и аккаунт, найденный по
     * номеру профиля или по логину в другом регистре, оставался без полей.
     *
     * @param int      $accountId     Номер обновлённого аккаунта
     * @param string   $existingLogin Его логин В БАЗЕ (в файле мог быть другой)
     * @param array    $data          Строка из файла: колонка => значение
     * @param string[] $fields        Поля, реально записанные в базу
     * @return array Список [account_id, field_name, new_value]
     */
    public static function updatedRows(int $accountId, string $existingLogin, array $data, array $fields): array
    {
        $rows = array(
            array($accountId, self::EVENT_UPDATED, 'Импорт (обновление): ' . $existingLogin),
        );
        foreach ($fields as $field) {
            $field = (string)$field;
            // Поля нет в строке файла — значит записывать нечего: выдумывать
            // пустое значение в журнале нельзя.
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $rows[] = array($accountId, $field, self::journalValue($field, $data[$field]));
        }
        return $rows;
    }
}
