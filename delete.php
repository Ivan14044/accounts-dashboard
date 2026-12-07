<?php
/**
 * API удаления аккаунтов в корзину.
 *
 * Режимы:
 * 1) Выбранные:      {"ids": [1, 2, 3], "csrf": "..."}  (до 50 000 id — Validator::validateIds)
 * 2) Все по фильтру: ?select=all&<фильтр>, тело {"csrf": "..."}
 *
 * Необязательные поля режима «выбранные» (с 07.12.2026, окно проверки на
 * валидность; таблица их не шлёт и работает как раньше):
 *   "preview": true — только посчитать, ничего не удалять;
 *   "expect_status": [{"status": "locked_no_way", "ids": [1, 2]}, ...] —
 *        статус каждого аккаунта в момент проверки. Кто с тех пор сменил
 *        статус, не удаляется (summary.moved);
 *   "expect": "<отпечаток из preview>" — удалить, только если набор не
 *        изменился с момента расчёта. Иначе HTTP 409 и свежий расчёт.
 *
 * Ответ (выбранные): {"success": true, "deleted_count": 4, "deleted_ids": [...],
 *   "summary": {requested, found, missing, moved, change, from, moved_to, fingerprint},
 *   "action_id": 77}
 * HTTP 409: {"success": false, "code": "plan_changed", "error": "…", "summary": {…}}
 *
 * Сбой журнала — ошибка, ничего не удалено (AccountsService::applyDeletePlan).
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/AccountsService.php';
require_once __DIR__ . '/includes/Utils.php';
require_once __DIR__ . '/includes/Logger.php';
require_once __DIR__ . '/includes/RateLimitMiddleware.php';

requireAuth();
checkSessionTimeout();
checkRateLimit('api'); // Rate limiting для API
// Долгая операция: отпускаем сессию, чтобы другие вкладки панели в этом
// браузере не ждали её конца (см. SessionManager::releaseLock).
SessionManager::releaseLock();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Method not allowed', 405);
}

try {
    require_once __DIR__ . '/includes/Validator.php';
    require_once __DIR__ . '/includes/ErrorHandler.php';
    
    $input = read_json_input(1048576); // 1MB максимум
    // Окно шлёт весь выбор одним запросом (до 50 000 id) — сервер идёт частями
    // по 500 в одной транзакции, на медленном хостинге это может занять минуту
    if (function_exists('set_time_limit')) {
        set_time_limit(300);
    }
    if (!is_array($input)) {
        throw new InvalidArgumentException('Invalid input');
    }
    
    $ids = $input['ids'] ?? [];
    $csrf = $input['csrf'] ?? '';
    $selectAll = isset($_GET['select']) && $_GET['select'] === 'all';
    
    // Debug логирование (автоматически отключается в production)
    Logger::debug('DELETE REQUEST', [
        'ids_count' => is_array($ids) ? count($ids) : 0,
        'select_all' => $selectAll
    ]);
    
    // Валидация CSRF токена
    if (!Validator::validateCsrfToken($csrf)) {
        Logger::warning('DELETE: CSRF validation failed');
        throw new InvalidArgumentException('CSRF validation failed');
    }
    
    $service = new AccountsService($tableName);
    
    if ($selectAll) {
        // Удаление всех по фильтру
        $filter = $service->createFilterFromRequest($_GET);
        
        // Защита от случайного удаления всех записей
        if ($filter->getConditionsCount() === 0) {
            throw new InvalidArgumentException('Нельзя удалить все записи без фильтра. Уточните фильтры.');
        }
        
        $deleted = $service->deleteAccountsByFilter($filter);
        
        json_success([
            'message' => 'Удаление завершено',
            'deleted_count' => $deleted
        ]);
    } else {
        // Удаление выбранных записей: расчёт → (сверка) → удаление
        $validIds = Validator::validateIds($ids);
        $expectStatus = DeletePlanner::normalizeExpect($input['expect_status'] ?? null);
        $plan = $service->planDeleteByIds($validIds, $expectStatus);
        $summary = DeletePlanner::summary($plan);

        if (!empty($input['preview'])) {
            json_success(['preview' => true, 'summary' => $summary]);
        }

        $expect = isset($input['expect']) ? (string)$input['expect'] : '';
        if ($expect !== '' && !hash_equals($plan['fingerprint'], $expect)) {
            Logger::info('DELETE: plan changed before apply', ['change' => $plan['change'], 'moved' => $plan['moved']]);
            json_response([
                'success' => false,
                'code' => 'plan_changed',
                'error' => 'Пока окно было открыто, набор аккаунтов изменился. Ничего не удалено — проверьте новое число и нажмите ещё раз.',
                'summary' => $summary,
            ], 409);
        }

        $result = $service->applyDeletePlan($plan);
        $deleted = $result['changed'];
        $summary['changed'] = $deleted;
        Logger::info('DELETE: Successfully deleted accounts', [
            'count' => $deleted,
            'requested' => $plan['requested'],
            'moved' => $plan['moved'],
            'missing' => $plan['missing'],
            'action_id' => $result['action_id'],
        ]);

        json_success([
            'message' => "Удалено $deleted аккаунтов",
            'deleted_count' => $deleted,
            'deleted_ids' => $validIds,
            'summary' => $summary,
            'action_id' => $result['action_id'],
        ]);
    }
    
} catch (Throwable $e) {
    ErrorHandler::handleError($e, 'Delete API', 400);
}
