<?php
/**
 * StatusFoldersStore — где лежат папки статусов: user_settings, одна строка
 * на таблицу аккаунтов.
 *
 * Ключ — сентинел-пользователь `__system__` (как у TrashSettings) и
 * setting_type `status_folders:<таблица>`: папки общие для всех в панели
 * (решение владельца 06.12.2026), а не «на пользователя». Пользователь в
 * сессии — это вход в базу, и он у всех один (см. CLAUDE.md, «Список
 * статусов в фильтре»), так что «на пользователя» было бы и так общим, но
 * расходилось бы между двумя адресами сервера базы.
 *
 * Одновременная правка: в значении лежит версия. save() принимает версию,
 * которую видел браузер, и пишет только если она совпала с текущей
 * (транзакция, SELECT … FOR UPDATE). Иначе — StatusFoldersConflict с
 * текущим состоянием: окно покажет свежие папки, а не затрёт чужую правку.
 *
 * Чего здесь осознанно НЕТ: проверки содержимого (это StatusFolders) и
 * создания таблицы при чтении — колонка на каждом заходе не делает DDL.
 */
require_once __DIR__ . '/StatusFolders.php';

class StatusFoldersConflict extends RuntimeException
{
    /** @var array{version: int, folders: array} текущее состояние в базе */
    public $state;

    public function __construct(array $state)
    {
        parent::__construct('Папки статусов изменились, пока окно было открыто');
        $this->state = $state;
    }
}

class StatusFoldersStore
{
    const SENTINEL_USER = '__system__';
    const TYPE_PREFIX = 'status_folders:';

    /** setting_type для таблицы. */
    public static function settingType(string $table): string
    {
        return self::TYPE_PREFIX . $table;
    }

    /**
     * Папки таблицы. Никогда не бросает: колонка не должна падать из-за папок —
     * нет таблицы настроек, сбой базы, битый JSON → пустые папки (сбой — в лог).
     *
     * @param mysqli $db
     * @param string $table имя таблицы аккаунтов (уже проверенное TableResolver)
     * @return array{version: int, folders: array}
     */
    public static function load($db, string $table): array
    {
        $empty = ['version' => 0, 'folders' => []];
        try {
            if (!($db instanceof mysqli) || $table === '') {
                return $empty;
            }
            $row = self::readRow($db, $table, false);
            return $row === null ? $empty : StatusFolders::decode($row);
        } catch (Throwable $e) {
            if (class_exists('Logger')) {
                Logger::warning('StatusFoldersStore::load failed', ['error' => $e->getMessage()]);
            }
            return $empty;
        }
    }

    /**
     * Записать папки, если версия в базе всё ещё та, что видел браузер.
     *
     * @param mysqli $db
     * @param string $table
     * @param array  $folders уже прошедшие StatusFolders::normalize()
     * @param int    $expectVersion версия, которую видел браузер (0 — папок ещё не было)
     * @return array{version: int, folders: array} новое состояние
     * @throws StatusFoldersConflict версия не совпала (кто-то сохранил раньше)
     * @throws RuntimeException сбой базы — ничего не записано
     */
    public static function save($db, string $table, array $folders, int $expectVersion): array
    {
        if (!($db instanceof mysqli)) {
            throw new RuntimeException('Нет подключения к базе');
        }
        self::ensureTable($db);
        if (!$db->begin_transaction()) {
            throw new RuntimeException('Не удалось начать транзакцию: ' . $db->error);
        }
        try {
            $raw = self::readRow($db, $table, true);
            $current = $raw === null ? ['version' => 0, 'folders' => []] : StatusFolders::decode($raw);
            if ($current['version'] !== $expectVersion) {
                throw new StatusFoldersConflict($current);
            }
            $next = $current['version'] + 1;
            $json = StatusFolders::encode($next, $folders);
            $user = self::SENTINEL_USER;
            $type = self::settingType($table);
            if ($raw === null) {
                $stmt = $db->prepare('INSERT INTO user_settings (username, setting_type, setting_value) VALUES (?, ?, ?)');
            } else {
                $stmt = $db->prepare('UPDATE user_settings SET setting_value = ?, updated_at = CURRENT_TIMESTAMP WHERE username = ? AND setting_type = ?');
            }
            if (!$stmt) {
                throw new RuntimeException('Не удалось подготовить запись папок: ' . $db->error);
            }
            if ($raw === null) {
                $stmt->bind_param('sss', $user, $type, $json);
            } else {
                $stmt->bind_param('sss', $json, $user, $type);
            }
            if (!$stmt->execute()) {
                $errno = $stmt->errno;
                $error = $stmt->error;
                $stmt->close();
                if ($errno === 1062) {
                    // Первую строку одновременно вставил кто-то ещё — это тоже «изменились»
                    $db->rollback();
                    throw new StatusFoldersConflict(self::load($db, $table));
                }
                throw new RuntimeException('Не удалось записать папки: ' . $error);
            }
            $stmt->close();
            if (!$db->commit()) {
                throw new RuntimeException('Не удалось сохранить папки: ' . $db->error);
            }
            return ['version' => $next, 'folders' => array_values($folders)];
        } catch (Throwable $e) {
            $db->rollback();
            throw $e;
        }
    }

    /**
     * Сырое значение строки или null, если её нет.
     * @throws RuntimeException сбой запроса
     */
    private static function readRow(mysqli $db, string $table, bool $forUpdate)
    {
        $sql = 'SELECT setting_value FROM user_settings WHERE username = ? AND setting_type = ? LIMIT 1'
            . ($forUpdate ? ' FOR UPDATE' : '');
        $stmt = $db->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('Не удалось прочитать папки: ' . $db->error);
        }
        $user = self::SENTINEL_USER;
        $type = self::settingType($table);
        $stmt->bind_param('ss', $user, $type);
        if (!$stmt->execute()) {
            $error = $stmt->error;
            $stmt->close();
            throw new RuntimeException('Не удалось прочитать папки: ' . $error);
        }
        $stmt->bind_result($value);
        $found = $stmt->fetch();
        $stmt->close();
        return $found ? (string)$value : null;
    }

    /** Таблица настроек — та же схема, что в api/routes/settings.php и TrashSettings. */
    private static function ensureTable(mysqli $db): void
    {
        $ok = $db->query("CREATE TABLE IF NOT EXISTS `user_settings` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `username` VARCHAR(255) NOT NULL,
            `setting_type` VARCHAR(100) NOT NULL,
            `setting_value` TEXT,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `unique_user_setting` (`username`, `setting_type`),
            INDEX `idx_username` (`username`),
            INDEX `idx_setting_type` (`setting_type`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        if (!$ok) {
            throw new RuntimeException('Нет таблицы настроек: ' . $db->error);
        }
    }
}
