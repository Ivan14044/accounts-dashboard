<?php
/**
 * Маршруты ресурса `status-folders` — папки статусов в левой колонке
 * (с 06.12.2026). Папки общие для всех в панели, по одной строке на таблицу
 * аккаунтов (includes/StatusFoldersStore.php).
 *
 *   GET  /status-folders?table=…          → {version, folders}
 *   POST /status-folders?table=…          {version, folders, csrf}
 *        → {version, folders}; 409 {code: 'version_conflict', version, folders},
 *          если папки успели поменять в другом окне — ничего не записано
 *   POST /status-folders/suggest?table=…  {statuses, csrf} → {groups}
 *        предложение раскладки по началу имени; ничего не пишет
 *
 * Таблица — только из ?table= через TableResolver ($tableName), не из тела.
 *
 * @var ApiRouter $router
 * @var string    $tableName
 */
require_once __DIR__ . '/../../includes/StatusFolders.php';
require_once __DIR__ . '/../../includes/StatusFoldersStore.php';

$router->get('/status-folders', function () use ($tableName) {
    $state = StatusFoldersStore::load(Database::getInstance()->getConnection(), $tableName);
    json_success(['table' => $tableName, 'version' => $state['version'], 'folders' => $state['folders']]);
});

// POST, а не PUT: PUT из браузера панель ещё нигде не шлёт, и проверять, пускает
// ли его хостинг, ради одной формы незачем.
$router->post('/status-folders', function () use ($tableName) {
    // 200 папок по 40 знаков и 60 000 байт статусов — с запасом на кавычки и экранирование
    $input = read_json_input(262144);
    if (!is_array($input)) {
        throw new InvalidArgumentException('Пустой запрос');
    }
    Validator::validateCsrfToken(isset($input['csrf']) && is_string($input['csrf']) ? $input['csrf'] : '');
    if (!isset($input['version']) || !is_numeric($input['version']) || (int)$input['version'] < 0) {
        throw new InvalidArgumentException('Не указана версия папок');
    }
    $folders = StatusFolders::normalize(array_key_exists('folders', $input) ? $input['folders'] : null);

    try {
        $state = StatusFoldersStore::save(Database::getInstance()->getConnection(), $tableName, $folders, (int)$input['version']);
    } catch (StatusFoldersConflict $c) {
        json_response([
            'success' => false,
            'code' => 'version_conflict',
            'error' => 'Папки только что изменили в другом окне',
            'version' => $c->state['version'],
            'folders' => $c->state['folders'],
        ], 409);
        return;
    }
    Logger::info('Status folders saved', [
        'table' => $tableName,
        'version' => $state['version'],
        'folders' => count($state['folders']),
    ]);
    json_success(['table' => $tableName, 'version' => $state['version'], 'folders' => $state['folders']]);
});

$router->post('/status-folders/suggest', function () use ($tableName) {
    $input = read_json_input(262144);
    if (!is_array($input)) {
        throw new InvalidArgumentException('Пустой запрос');
    }
    Validator::validateCsrfToken(isset($input['csrf']) && is_string($input['csrf']) ? $input['csrf'] : '');
    $statuses = isset($input['statuses']) && is_array($input['statuses']) ? $input['statuses'] : [];
    $state = StatusFoldersStore::load(Database::getInstance()->getConnection(), $tableName);
    json_success([
        'table' => $tableName,
        'version' => $state['version'],
        'groups' => StatusFolders::suggest($statuses, $state['folders']),
    ]);
});
