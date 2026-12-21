<?php
/**
 * Контроллер для главной страницы дашборда
 * Упрощает index.php, вынося логику обработки запросов
 * 
 * Отвечает за подготовку всех данных для шаблона дашборда
 * и обработку действий пользователя (например, массовое обновление статуса)
 * 
 * @package includes
 */
require_once __DIR__ . '/AccountsService.php';
require_once __DIR__ . '/RequestHandler.php';
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Logger.php';
require_once __DIR__ . '/TableResolver.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/StatusFoldersStore.php';

class DashboardController {
    private $service;
    
    public function __construct(AccountsService $service) {
        $this->service = $service;
    }
    
    /**
     * Обработка массового обновления статуса при клике на кастомную карточку
     *
     * @return bool true если был обработан запрос и нужно сделать редирект
     */
    public function handleApplyStatus(): bool {
        if (!isset($_GET['apply_status']) || empty($_GET['apply_status'])) {
            return false;
        }

        // Проверка CSRF токена (массовое обновление требует защиты).
        //
        // Обязательно в try: validateCsrfToken() НЕ возвращает false, а бросает
        // InvalidArgumentException. Из-за этого ветка ниже была мёртвым кодом,
        // исключение улетало наружу мимо try в prepareDashboardData(), а
        // index.php зовёт handleApplyStatus() тоже вне try. Глобального
        // обработчика исключений в проекте нет (ErrorHandler::register() не
        // вызывается ниоткуда), поэтому с display_errors Off на проде
        // пользователь получал HTTP 500 и полностью пустую страницу.
        // Проверено на стенде 2026-08-10: тело ответа было 0 байт.
        // Как это ловил живой пользователь: вкладка провисела до перевыпуска
        // сессии, затем клик по кастомной карточке статуса.
        require_once __DIR__ . '/Validator.php';
        require_once __DIR__ . '/Logger.php';
        $csrf = $_GET['csrf_token'] ?? '';
        try {
            Validator::validateCsrfToken($csrf);
        } catch (InvalidArgumentException $e) {
            Logger::warning('APPLY_STATUS: CSRF validation failed', ['reason' => $e->getMessage()]);
            $_SESSION['error_message'] = 'Срок действия страницы истёк. Обновите её и повторите действие.';
            return false;
        }

        try {
            $targetStatus = trim($_GET['apply_status']);
            
            // Создаем фильтр из текущих параметров (без apply_status)
            $filterParams = $_GET;
            unset($filterParams['apply_status']);
            unset($filterParams['page']); // Сбрасываем страницу
            
            // Нормализуем параметр status для правильной обработки
            if (isset($filterParams['status']) && is_array($filterParams['status'])) {
                // Уже массив, оставляем как есть
            } elseif (isset($filterParams['status[]']) && is_array($filterParams['status[]'])) {
                // Если передан status[] как массив, преобразуем в status
                $filterParams['status'] = $filterParams['status[]'];
                unset($filterParams['status[]']);
            }
            
            Logger::debug('Apply status', [
                'targetStatus' => $targetStatus,
                'filterParams' => $filterParams
            ]);
            
            $filter = $this->service->createFilterFromRequest($filterParams);
            
            // Обновляем статус для всех записей по фильтру
            $affectedRows = $this->service->updateStatusByFilter($filter, $targetStatus);
            
            // Показываем уведомление
            $_SESSION['success_message'] = "Статус обновлен для " . number_format($affectedRows) . " записей";
            
            // Убираем параметр apply_status из URL и перенаправляем
            unset($_GET['apply_status']);
            $redirectUrl = '?' . http_build_query($_GET);
            // Валидируем URL: проверяем, что это относительный URL (начинается с ?)
            if (strpos($redirectUrl, '?') === 0 || basename($redirectUrl) === $redirectUrl) {
                header("Location: $redirectUrl");
            } else {
                // Fallback на главную страницу дашборда
                header("Location: ?");
            }
            return true; // Запрос обработан, нужен редирект
        } catch (Exception $e) {
            Logger::error('Error applying status', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            $_SESSION['error_message'] = "Ошибка обновления статуса: " . $e->getMessage();
            return false;
        }
    }
    
    /**
     * Получение кастомных статусов из user_settings
     * 
     * @return array Массив уникальных статусов
     */
    public function getCustomStatuses(): array {
        $customStatuses = [];
        
        try {
            if (isset($_SESSION['username'])) {
                $mysqli = \Database::getInstance()->getConnection();
                if ($mysqli instanceof mysqli) {
                    $stmt = $mysqli->prepare("SELECT setting_value FROM user_settings WHERE username = ? AND setting_type = 'custom_cards' LIMIT 1");
                    if ($stmt) {
                        $stmt->bind_param('s', $_SESSION['username']);
                        $stmt->execute();
                        $result = $stmt->get_result();
                        if ($row = $result->fetch_assoc()) {
                            $customCards = json_decode($row['setting_value'], true);
                            if (is_array($customCards)) {
                                foreach ($customCards as $card) {
                                    if (!empty($card['targetStatus']) && is_string($card['targetStatus'])) {
                                        $customStatuses[] = trim($card['targetStatus']);
                                    }
                                    if (!empty($card['filters']['status']) && is_array($card['filters']['status'])) {
                                        foreach ($card['filters']['status'] as $statusFromFilter) {
                                            if (is_string($statusFromFilter)) {
                                                $customStatuses[] = trim($statusFromFilter);
                                            }
                                        }
                                    }
                                }
                            }
                        }
                        $stmt->close();
                    }
                }
            }
        } catch (Throwable $e) {
            Logger::warning('Custom status merge error', ['message' => $e->getMessage()]);
        }
        
        return $customStatuses;
    }
    
    /**
     * Подготовка всех данных для шаблона дашборда
     * 
     * @return array Массив с данными для шаблона
     */
    public function prepareDashboardData(): array {
        // Получаем фильтр из GET-параметров
        $filter = $this->service->createFilterFromRequest($_GET);
        
        // Получаем метаданные колонок для валидации
        $meta = $this->service->getColumnMetadata();
        
        // Пагинация
        $paginationParams = RequestHandler::getPaginationParams();
        $page = $paginationParams['page'];
        $perPage = $paginationParams['perPage'];
        $allowedPerPage = $paginationParams['allowedPerPage'] ?? [25, 50, 100, 200];
        
        // Сортировка
        if (isset($meta['all']) && is_array($meta['all'])) {
            $sortParams = RequestHandler::getSortParams($meta['all']);
            $sort = $sortParams['sort'];
            $dir = $sortParams['dir'];
        } else {
            // Fallback если метаданные не получены
            $sort = get_param('sort', 'id');
            $dir = strtolower(get_param('dir', 'asc')) === 'desc' ? 'DESC' : 'ASC';
        }
        
        // В шаблоне нужны только общие группы и точный размер выдачи.
        // В частности, не считаем Email + 2FA для невидимой карточки.
        $stats = $this->service->getStatusTotals();
        uksort($stats['byStatus'], 'strnatcasecmp');
        $hasFilters = $filter->getConditionsCount() > 0;
        $filteredTotal = $hasFilters ? $this->service->getDashboardCount($filter) : $stats['total'];
        if ($filteredTotal === 0 && $filter->canFallbackToLikeSearch()) {
            $filter->fallbackToLikeSearch();
            $filteredTotal = $this->service->getDashboardCount($filter);
        }
        $stats['filteredTotal'] = $filteredTotal;

        // Что сказать про режим поиска: считаем здесь, пока рядом известны и
        // факт отката, и итоговое число строк. Без плашки откат выглядел как
        // «панель нашла 433 аккаунта с номером 4054» — см. SearchNotice.
        $searchNotice = SearchNotice::build(
            get_param('q'),
            $filteredTotal,
            $filter->isLikeFallbackApplied(),
            $filter->isExactSearchEffective(),
            $_GET
        );

        $pages = max(1, (int)ceil($filteredTotal / $perPage));
        
        if ($filteredTotal > 0) {
            $page = min(max(1, $page), $pages);
        } else {
            $page = 1;
        }
        
        $offset = ($page - 1) * $perPage;
        
        // Получаем данные таблицы
        $rows = $hasFilters && $filteredTotal === 0 ? [] : $this->service->getDashboardRows($filter, $sort, $dir, $perPage, $offset);
        
        // Получаем все уникальные значения фильтров одним оптимизированным запросом
        $uniqueFilterValues = $this->service->getUniqueFilterValues();
        $statuses = array_keys($uniqueFilterValues['status'] ?? []);
        $statusesMarketplace = $uniqueFilterValues['status_marketplace'] ?? [];
        $currenciesList = $uniqueFilterValues['currency'] ?? [];
        $geosList = $uniqueFilterValues['geo'] ?? [];
        $statusRkList = $uniqueFilterValues['status_rk'] ?? [];
        
        // Получаем количество пустых значений одним запросом вместо четырёх
        $emptyCounts = $this->service->getEmptyFilterCounts();
        $emptyMarketplaceStatusCount = $emptyCounts['status_marketplace'];
        $emptyCurrencyCount = $emptyCounts['currency'];
        $emptyGeoCount = $emptyCounts['geo'];
        $emptyStatusRkCount = $emptyCounts['status_rk'];
        
        // Дополняем список статусов целевыми статусами из кастомных карточек
        $customStatuses = $this->getCustomStatuses();
        if (!empty($customStatuses)) {
            $customStatuses = array_filter($customStatuses, function($s) {
                return $s !== '';
            });
            $statuses = array_values(array_unique(array_merge(
                $statuses,
                $customStatuses
            )));
            natcasesort($statuses);
            $statuses = array_values($statuses);
        }
        
        // Параметры фильтров для передачи в шаблон
        $filterParams = RequestHandler::getFilterParams();
        
        // Обработка множественного выбора статусов для UI.
        // Разбор обеих форм (`status[]=A&status[]=B` и `status=A,B`) живёт в
        // get_param_array() — здесь его дублировать не нужно, $filterParams
        // уже содержит готовый список.
        $selectedStatuses = $filterParams['status'];
        $statusArray = $selectedStatuses; // Для совместимости с шаблоном
        $emptyStatusParam = get_param('empty_status');
        
        // Подсчет активных фильтров
        $activeFiltersCount = RequestHandler::countActiveFilters($filterParams);
        
        // CSRF токен
        $csrfToken = getCsrfToken();
        
        // Параметры для пагинации
        $prev = max(1, $page - 1);
        $next = $page < $pages ? $page + 1 : $pages;
        
        // Окно страниц для пагинации
        $window = 2;
        $startPage = max(1, $page - $window);
        $endPage = min($pages, $page + $window);
        
        if ($endPage - $startPage < 4) {
            $need = 4 - ($endPage - $startPage);
            $startPage = max(1, $startPage - $need);
            $endPage = min($pages, $endPage + max(0, 4 - ($endPage - $startPage)));
        }
        
        $pageNumbers = range($startPage, $endPage);
        
        // Дополнительные переменные для шаблона
        $q = $filterParams['q'] ?? '';
        $emptyStatusCount = $stats['byStatus'][''] ?? 0;
        $totals = ['all' => $stats['total']];
        $recentAll = null;
        $byStatus = $stats['byStatus'];

        // 7-day sparkline data for "Всего аккаунтов" stat-card
        try {
            $dailyTotals = $this->service->getDailyTotals(7);
        } catch (Throwable $e) {
            $dailyTotals = [];
        }
        
        // Константы для обрезки длинных полей
        $CLIP_LEN = 80;
        $TOKEN_CLIP = 20;
        
        // Параметры фильтров из GET для шаблона
        $statusMarketplace = get_param('status_marketplace');
        $currencyFilter = get_param('currency');
        $geoFilter = get_param('geo');
        $statusRkFilter = get_param('status_rk');
        $limitRkFrom = get_param('limit_rk_from');
        $limitRkTo = get_param('limit_rk_to');
        $hasEmailParam = get_param('has_email');
        $hasTwoFaParam = get_param('has_two_fa');
        $hasTokenParam = get_param('has_token');
        $hasAvatarParam = get_param('has_avatar');
        $hasCoverParam = get_param('has_cover');
        $hasPasswordParam = get_param('has_password');
        $hasFanPageParam = get_param('has_fan_page');
        $hasPasskeyParam = get_param('has_passkey');
        $phoneRemovedParam = get_param('phone_removed');
        $bmFrom = get_param('bm_from');
        $bmTo = get_param('bm_to');
        $bmStatus = get_param('bm_status'); // has_valid / has_ban / only_valid / any / ''
        $fullFilledParam = get_param('full_filled');
        $pharmaFrom = get_param('pharma_from');
        $pharmaTo = get_param('pharma_to');
        $friendsFrom = get_param('friends_from');
        $friendsTo = get_param('friends_to');
        $yearCreatedFrom = get_param('year_created_from');
        $yearCreatedTo = get_param('year_created_to');
        $fpYearFrom = get_param('fp_year_from');
        $fpYearTo = get_param('fp_year_to');
        $favoritesOnlyParam = get_param('favorites_only', '');
        
        return [
            'rows' => $rows,
            'meta' => $meta,
            'ALL_COLUMNS' => $meta['columns'],
            'NUMERIC_COLS' => $meta['numeric'],
            'LONG_FIELDS' => ['cookies', 'first_cookie', 'token', 'user_agent', 'social_url'],
            'statuses' => $statuses,
            'statusesMarketplace' => $statusesMarketplace,
            'currenciesList' => $currenciesList,
            'geosList' => $geosList,
            'statusRkList' => $statusRkList,
            'emptyMarketplaceStatusCount' => $emptyMarketplaceStatusCount,
            'emptyCurrencyCount' => $emptyCurrencyCount,
            'emptyGeoCount' => $emptyGeoCount,
            'emptyStatusRkCount' => $emptyStatusRkCount,
            'filterParams' => $filterParams,
            'selectedStatuses' => $selectedStatuses,
            'statusArray' => $statusArray,
            'emptyStatusParam' => $emptyStatusParam,
            'activeFiltersCount' => $activeFiltersCount,
            'q' => $q,
            'csrfToken' => $csrfToken,
            'page' => $page,
            'pages' => $pages,
            'perPage' => $perPage,
            'allowedPerPage' => $allowedPerPage,
            'prev' => $prev,
            'next' => $next,
            'pageNumbers' => $pageNumbers,
            // Окно номеров страниц — нужны для footer.php, иначе при error_reporting=E_ALL
            // обращение к undefined переменной триггерит set_error_handler → ErrorException →
            // renderErrorPage → exit, и pagination обрывается посередине рендера.
            'startPage' => $startPage,
            'endPage'   => $endPage,
            'emptyStatusCount' => $emptyStatusCount,
            'totals' => $totals,
            'recentAll' => $recentAll,
            'byStatus' => $byStatus,
            'dailyTotals' => $dailyTotals,
            'CLIP_LEN' => $CLIP_LEN,
            'TOKEN_CLIP' => $TOKEN_CLIP,
            'statusMarketplace' => $statusMarketplace,
            'currencyFilter' => $currencyFilter,
            'geoFilter' => $geoFilter,
            'statusRkFilter' => $statusRkFilter,
            'limitRkFrom' => $limitRkFrom,
            'limitRkTo' => $limitRkTo,
            'hasEmailParam' => $hasEmailParam,
            'hasTwoFaParam' => $hasTwoFaParam,
            'hasTokenParam' => $hasTokenParam,
            'hasAvatarParam' => $hasAvatarParam,
            'hasCoverParam' => $hasCoverParam,
            'hasPasswordParam' => $hasPasswordParam,
            'hasFanPageParam' => $hasFanPageParam,
            'hasPasskeyParam' => $hasPasskeyParam,
            'phoneRemovedParam' => $phoneRemovedParam,
            'bmFrom' => $bmFrom,
            'bmTo' => $bmTo,
            'bmStatus' => $bmStatus,
            'fullFilledParam' => $fullFilledParam,
            'pharmaFrom' => $pharmaFrom,
            'pharmaTo' => $pharmaTo,
            'friendsFrom' => $friendsFrom,
            'friendsTo' => $friendsTo,
            'yearCreatedFrom' => $yearCreatedFrom,
            'yearCreatedTo' => $yearCreatedTo,
            'fpYearFrom' => $fpYearFrom,
            'fpYearTo' => $fpYearTo,
            'favoritesOnlyParam' => $favoritesOnlyParam,
            // Добавляем недостающие переменные
            'stats' => $stats,
            'filter' => $filter,
            'sort' => $sort,
            'dir' => $dir,
            'offset' => $offset,
            'filteredTotal' => $filteredTotal,
            'searchNotice' => $searchNotice,
            // Папки статусов в колонке (templates/partials/dashboard/sidebar.php).
            // load() не бросает: сбой — пустые папки, колонка всё равно рисуется.
            'statusFolders' => StatusFoldersStore::load(Database::getInstance()->getConnection(), $this->service->getTableName()),
            // Мульти-таблица
            'currentTable' => $this->service->getTableName(),
            'availableTables' => TableResolver::getInstance(
                Database::getInstance()->getConnection(),
                Database::nameOf(Database::getInstance()->getConnection())
            )->getAvailableTables(),
        ];
    }
}

