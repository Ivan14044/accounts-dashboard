<?php
/**
 * API для окончательного удаления аккаунтов из БД (Hard Delete)
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/AccountsService.php';
require_once __DIR__ . '/includes/Utils.php';
require_once __DIR__ . '/includes/Logger.php';
require_once __DIR__ . '/includes/ErrorHandler.php';
require_once __DIR__ . '/includes/Database.php';

try {
    requireAuth();
    checkSessionTimeout();
    // Долгая операция: отпускаем сессию, чтобы другие вкладки панели в этом
    // браузере не ждали её конца (см. SessionManager::releaseLock).
    SessionManager::releaseLock();
    
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        json_error('Method not allowed', 405);
    }
    
    // Безопасное чтение JSON с ограничением размера
    $input = read_json_input(1048576); // 1MB максимум
    if (!is_array($input)) {
        throw new Exception('Invalid input');
    }
    
    $ids = $input['ids'] ?? [];
    $csrf = $input['csrf'] ?? '';

    // CSRF валидация
    if (!verifyCsrfToken($csrf)) {
        Logger::warning('DELETE PERMANENT: CSRF validation failed');
        json_error('CSRF validation failed', 403);
    }

    // Режим "по фильтру": окончательно удалить все записи корзины под фильтром.
    // Чанковано и с кэпом на стороне сервиса — клиент дочищает остаток повторными
    // запросами, пока remaining > 0 (как chunked-export).
    if (($input['scope'] ?? '') === 'filter') {
        $service = new AccountsService($tableName);
        $meta = $service->getColumnMetadata();
        if (!in_array('deleted_at', $meta['all'], true)) {
            json_error('Soft Delete не поддерживается');
        }

        $filterParams = is_array($input['filter'] ?? null) ? $input['filter'] : [];
        $filter = $service->createTrashFilterFromRequest($filterParams);

        $maxRows = 50000; // кэп строк за один HTTP-вызов
        $deletedCount = $service->permanentlyDeleteByFilter($filter, $maxRows);

        // Сколько ещё осталось под фильтром после этого прохода
        $remaining = $service->getAccountsCount($filter, true);

        json_success([
            'message' => "Окончательно удалено $deletedCount аккаунт(ов)",
            'deleted_count' => $deletedCount,
            'remaining' => $remaining
        ]);
        exit;
    }

    if (empty($ids) || !is_array($ids)) {
        json_error('IDs are required');
    }
    
    // Валидация ID
    $ids = array_filter(array_map('intval', $ids));
    if (empty($ids)) {
        json_error('Valid IDs are required');
    }
    
    $mysqli = Database::getInstance()->getConnection();

    // Проверяем, что аккаунты действительно удалены
    // Для TIMESTAMP колонки достаточно проверки IS NOT NULL (пустая строка там быть не может)
    $placeholders = str_repeat('?,', count($ids) - 1) . '?';
    // Таблица — та, что в ?table= запроса ($tableName из TableResolver: только
    // существующая таблица и только [A-Za-z0-9_]). До 05.12.2026 здесь стояло
    // голое `accounts`: «Удалить навсегда» в корзине accounts_2 безвозвратно
    // стирало запись accounts с тем же номером (стенд, 05.12.2026).
    // Стережёт tests/test_sidebar_other_pages.php.
    $checkSql = "SELECT id FROM `{$tableName}` WHERE id IN ($placeholders) AND deleted_at IS NOT NULL";
    $checkStmt = $mysqli->prepare($checkSql);
    
    if (!$checkStmt) {
        throw new Exception('Failed to prepare check statement');
    }
    
    $types = str_repeat('i', count($ids));
    $checkStmt->bind_param($types, ...$ids);
    $checkStmt->execute();
    $result = $checkStmt->get_result();
    
    $validIds = [];
    while ($row = $result->fetch_assoc()) {
        $validIds[] = (int)$row['id'];
    }
    $checkStmt->close();
    
    if (empty($validIds)) {
        json_error('Не найдено удалённых аккаунтов для окончательного удаления');
    }
    
    // Очищаем связанные данные перед удалением
    $placeholders = str_repeat('?,', count($validIds) - 1) . '?';
    $types = str_repeat('i', count($validIds));
    
    // Удаляем из избранного
    $cleanupSql = "DELETE FROM account_favorites WHERE account_id IN ($placeholders)";
    $cleanupStmt = $mysqli->prepare($cleanupSql);
    if ($cleanupStmt) {
        $cleanupStmt->bind_param($types, ...$validIds);
        $cleanupStmt->execute();
        $cleanupStmt->close();
    }
    
    // История изменений (account_history) намеренно НЕ удаляется — сохраняется для аудита.
    
    // Окончательно удаляем аккаунты
    // Для TIMESTAMP колонки достаточно проверки IS NOT NULL
    $sql = "DELETE FROM `{$tableName}` WHERE id IN ($placeholders) AND deleted_at IS NOT NULL";
    $stmt = $mysqli->prepare($sql);
    
    if (!$stmt) {
        throw new Exception('Failed to prepare delete statement');
    }
    
    $stmt->bind_param($types, ...$validIds);
    
    if (!$stmt->execute()) {
        $stmt->close();
        throw new Exception('Failed to delete accounts permanently');
    }
    
    $deletedCount = $stmt->affected_rows;
    $stmt->close();
    
    Logger::warning('Accounts permanently deleted', [
        'user' => $_SESSION['username'] ?? 'unknown',
        'table' => $tableName,
        'count' => $deletedCount,
        'ids' => $validIds
    ]);
    
    json_success([
        'message' => "Окончательно удалено $deletedCount аккаунт(ов)",
        'deleted_count' => $deletedCount
    ]);
    
} catch (Throwable $e) {
    Logger::error('Delete permanent error', ['message' => $e->getMessage()]);
    json_error($e->getMessage());
}

