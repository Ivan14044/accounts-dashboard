<?php
/**
 * API смены статуса аккаунтов: сначала расчёт, потом применение.
 *
 * Режимы набора строк:
 * 1) Выбранные:      {"ids": [1, 2, 3], "status": "NEW", "csrf": "..."}
 *    (до 50 000 id за раз — Validator::validateIds; окно шлёт весь выбор
 *    одним запросом, чтобы операция была одним действием и одной отменой)
 * 2) Все по фильтру: {"ids": [], "select": "all", "query": "q=&status[]=...",
 *                     "status": "NEW", "csrf": "..."}
 *
 * Необязательные поля:
 *   "preview": true  — только посчитать, ничего не менять;
 *   "expect": "<отпечаток из preview>" — применить, только если набор строк
 *            с момента расчёта не изменился. Иначе HTTP 409 и свежий расчёт.
 *   Без "expect" применяется сразу (так работают старые вызовы, например
 *   окно проверки на валидность).
 *
 * Ответ (успех):
 * {
 *   "success": true,
 *   "affected": 1214,          // сколько строк РЕАЛЬНО изменено (раньше сюда
 *                              // попадали и уже стоявшие в статусе)
 *   "summary": {
 *     "requested": 1250,       // запрошено (для фильтра = найдено)
 *     "found": 1244,           // живых строк из запрошенных
 *     "missing": 6,            // нет среди живых: удалены или в корзине
 *     "already": 30,           // уже стоят ровно в этом статусе — не трогаем
 *     "change": 1214,          // сколько собирались изменить
 *     "changed": 1214,         // сколько изменили (только после применения)
 *     "from": [{"status": "new", "count": 1000}, ...],  // откуда уходят
 *     "fingerprint": "…"       // отпечаток набора для "expect"
 *   },
 *   "action_id": 77,           // операция в списке действий (для отмены), или null
 *   "preview": true,           // только в режиме расчёта
 *   "scope": "all-filtered"    // только в режиме «по фильтру»
 * }
 * HTTP 409: {"success": false, "code": "plan_changed", "error": "…", "summary": {…}}
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/AccountsService.php';
require_once __DIR__ . '/includes/Utils.php';
require_once __DIR__ . '/includes/Logger.php';
require_once __DIR__ . '/includes/RateLimitMiddleware.php';

try {
    requireAuth();
    checkSessionTimeout();
    checkRateLimit('api'); // Rate limiting для API
    // Долгая операция: отпускаем сессию, чтобы другие вкладки панели в этом
    // браузере не ждали её конца (см. SessionManager::releaseLock).
    SessionManager::releaseLock();
    
    require_once __DIR__ . '/includes/Validator.php';
    require_once __DIR__ . '/includes/ErrorHandler.php';

    $input = read_json_input(1048576); // 1MB максимум
    if (!is_array($input)) {
        throw new InvalidArgumentException('Invalid input');
    }

    $selectAll = isset($input['select']) && $input['select'] === 'all';
    $queryString = isset($input['query']) ? (string)$input['query'] : '';
    $status = trim((string)($input['status'] ?? ''));
    $csrf = (string)($input['csrf'] ?? '');
    
    if (empty($status)) {
        throw new InvalidArgumentException('Status is required');
    }
    
    // Валидация CSRF токена
    if (!Validator::validateCsrfToken($csrf)) {
        Logger::warning('STATUS UPDATE: CSRF validation failed');
        throw new InvalidArgumentException('CSRF validation failed');
    }
    
    // Валидация статуса
    $status = Validator::validateStatus($status);
    
    // Валидация ID (если не selectAll)
    $ids = [];
    if (!$selectAll) {
        $ids = Validator::validateIds($input['ids'] ?? []);
    }
    
    $preview = !empty($input['preview']);
    $expect = isset($input['expect']) ? (string)$input['expect'] : '';

    // Большой набор: чтение статусов, журнал и UPDATE частями по 500
    if (function_exists('set_time_limit')) {
        set_time_limit(300);
    }

    $service = new AccountsService($tableName);
    $scopeField = [];

    if ($selectAll) {
        parse_str($queryString, $params);
        $filter = $service->createFilterFromRequest($params);
        // Без условий — отказ: planStatusChangeByFilter() бросит понятную ошибку
        $plan = $service->planStatusChangeByFilter($filter, $status);
        $scopeField = ['scope' => 'all-filtered'];
    } else {
        $plan = $service->planStatusChangeByIds($ids, $status);
    }
    $summary = BulkStatusPlanner::summary($plan);

    if ($preview) {
        json_success(array_merge(['preview' => true, 'summary' => $summary], $scopeField));
    }

    if ($expect !== '' && !hash_equals($plan['fingerprint'], $expect)) {
        Logger::info('STATUS UPDATE: plan changed before apply', [
            'status' => $status,
            'change' => $plan['change'],
            'select_all' => $selectAll,
        ]);
        json_response(array_merge([
            'success' => false,
            'code' => 'plan_changed',
            'error' => 'Пока окно было открыто, набор строк изменился. Проверьте новое число и нажмите «Применить» ещё раз.',
            'summary' => $summary,
        ], $scopeField), 409);
    }

    $result = $service->applyStatusPlan($plan, $status, $selectAll);
    $summary['changed'] = $result['changed'];

    Logger::info('STATUS UPDATE: Update completed', [
        'affected' => $result['changed'],
        'planned' => $plan['change'],
        'already' => $plan['already'],
        'missing' => $plan['missing'],
        'status' => $status,
        'select_all' => $selectAll,
        // Строка фильтра нужна для разбора инцидентов: по ней в журнале
        // панели восстанавливали, какие операции потерялись (05.12.2026)
        'query_string' => $selectAll ? $queryString : null,
        'action_id' => $result['action_id'],
    ]);

    json_success(array_merge([
        'affected' => $result['changed'],
        'summary' => $summary,
        'action_id' => $result['action_id'],
    ], $scopeField));
    
} catch (Throwable $e) {
    Logger::error('STATUS UPDATE: Exception caught', [
        'message' => $e->getMessage(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'type' => get_class($e),
        'trace' => $e->getTraceAsString()
    ]);
    ErrorHandler::handleError($e, 'Status Update API', 400);
}
