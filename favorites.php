<?php
/**
 * Страница избранных аккаунтов
 * Отображает все аккаунты, добавленные пользователем в избранное
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/AccountsService.php';
require_once __DIR__ . '/includes/Utils.php';
require_once __DIR__ . '/includes/RequestHandler.php';
require_once __DIR__ . '/includes/Config.php';
require_once __DIR__ . '/includes/Logger.php';
require_once __DIR__ . '/includes/StatusFoldersStore.php';

// Для колонки со статусами: таблица и список таблиц — из config.php
// (TableResolver); числа по статусам посчитаются ниже. Значения по умолчанию —
// на случай ошибки до расчёта: страница всё равно отрисуется.
$currentTable = $tableName;
$availableTables = isset($availableTables) && is_array($availableTables) ? $availableTables : array();
$byStatus = array();
$totals = array('all' => 0);
$statusFolders = array('version' => 0, 'folders' => array());

try {
    // Проверяем авторизацию
    requireAuth();
    checkSessionTimeout();
    
    $userId = $_SESSION['username'] ?? null;
    if (!$userId) {
        header('Location: login.php');
        exit;
    }
    
    // Создаем сервис
    $service = new AccountsService($tableName);
    
    // Создаем фильтр с обязательным условием "только избранные"
    // shouldFilter=true — обязательный второй аргумент, без него фильтр не применяется
    $filter = $service->createFilterFromRequest($_GET);
    $filter->addFavoritesFilter($userId, true);
    
    // Получаем метаданные колонок
    $meta = $service->getColumnMetadata();
    
    // Пагинация
    $paginationParams = RequestHandler::getPaginationParams();
    $page = $paginationParams['page'];
    $perPage = $paginationParams['perPage'];
    
    // Сортировка
    if (isset($meta['all']) && is_array($meta['all'])) {
        $sortParams = RequestHandler::getSortParams($meta['all']);
        $sort = $sortParams['sort'];
        $dir = $sortParams['dir'];
    } else {
        $sort = get_param('sort', 'id');
        $dir = strtolower(get_param('dir', 'asc')) === 'desc' ? 'DESC' : 'ASC';
    }
    
    // Получаем статистику
    $stats = $service->getStatistics($filter);
    // «Всего» и число страниц — прямым подсчётом, а не из $stats: кэш
    // статистики сбрасывается только правками таблицы аккаунтов, а звёздочка
    // её не трогает. До 05.12.2026 после снятия звёздочки было 3 строки и
    // «Всего: 4», а при длинном избранном пропадали последние страницы.
    $filteredTotal = $service->getAccountsCount($filter);

    // Колонка «как Почта на Маке» (templates/partials/dashboard/sidebar.php):
    // числа по статусам ВСЕЙ таблицы, как на главной. Отдельный запрос не
    // нужен: при фильтре getStatistics() кладёт в byStatus/total числа без
    // фильтра, а в filteredTotal — избранные (StatisticsService).
    $byStatus = isset($stats['byStatus']) && is_array($stats['byStatus']) ? $stats['byStatus'] : array();
    $totals = array('all' => (int)($stats['total'] ?? 0));
    // Папки статусов в колонке — те же, что на главной (не бросает)
    $statusFolders = StatusFoldersStore::load(Database::getInstance()->getConnection(), $tableName);
    
    // Корректируем страницу
    $pages = max(1, (int)ceil($filteredTotal / $perPage));
    if ($page > $pages) {
        $page = $pages;
    }
    $offset = ($page - 1) * $perPage;
    
    // Получаем данные
    $rows = $service->getAccounts($filter, $sort, $dir, $perPage, $offset);
    
    // Параметры для шаблона
    $q = get_param('q', '');
    $ALL_COLUMNS = $meta['columns'];
    
    // Подготовка данных для пагинации
    $prev = max(1, $page - 1);
    $next = min($pages, $page + 1);
    $startPage = max(1, $page - 2);
    $endPage = min($pages, $page + 2);
    $pageNumbers = range($startPage, $endPage);
    
    // Подсчет активных фильтров
    $activeFiltersCount = 0;
    if ($q !== '') $activeFiltersCount++;
    // Добавляем другие фильтры по необходимости
    
} catch (Throwable $e) {
    Logger::error('Favorites page error', [
        'message' => $e->getMessage(),
        'trace' => $e->getTraceAsString()
    ]);
    
    $errorMessage = 'Ошибка загрузки страницы избранного: ' . $e->getMessage();
    $rows = [];
    $filteredTotal = 0;
    $pages = 1;
    $page = 1;
    $prev = 1;
    $next = 1;
    $startPage = 1;
    $endPage = 1;
    $pageNumbers = [1];
    $q = '';
    $ALL_COLUMNS = [];
    $activeFiltersCount = 0;
    $sort = 'id';
    $dir = 'ASC';
    $perPage = 25;
}

// Включаем шаблон
require __DIR__ . '/templates/favorites.php';

