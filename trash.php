<?php
/**
 * Страница корзины (Trash)
 * Показывает удалённые аккаунты (Soft Delete)
 * Позволяет восстановить или окончательно удалить
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/AccountsService.php';
require_once __DIR__ . '/includes/Utils.php';
require_once __DIR__ . '/includes/RequestHandler.php';
require_once __DIR__ . '/includes/Config.php';
require_once __DIR__ . '/includes/Logger.php';
require_once __DIR__ . '/includes/ErrorHandler.php';
require_once __DIR__ . '/includes/TrashSettings.php';
require_once __DIR__ . '/includes/StatusFoldersStore.php';

// Для отладки - проверим, что файл выполняется
if (!defined('TRASH_PHP_LOADED')) {
    define('TRASH_PHP_LOADED', true);
}

// Инициализация переменных по умолчанию
$q = '';
$rows = [];
$deletedCount = 0;
$filteredTotal = 0;
$page = 1;
$pages = 1;
$perPage = 100;
$sort = 'deleted_at';
$dir = 'DESC';
$ALL_COLUMNS = [];
$NUMERIC_COLS = [];
$LONG_FIELDS = ['cookies', 'first_cookie', 'token', 'user_agent', 'social_url'];
$meta = ['all' => [], 'columns' => [], 'numeric' => []];

// Retention / автоочистка.
// Значения по умолчанию нужны на случай, когда ниже случилась ошибка и до
// реального чтения настроек дело не дошло: шаблон всё равно отрисуется.
$trashSettings = [
    'enabled' => true,
    'days' => TrashSettings::DEFAULT_DAYS,
    'last_purge_at' => null,
    'last_purge_deleted' => 0,
];
$retentionDays    = TrashSettings::DEFAULT_DAYS;
$purgeDueCount    = 0;   // сколько будет удалено НАВСЕГДА ближайшей автоочисткой
$lastPurgeDeleted = 0;   // сколько удалил прошлый прогон
$lastPurgeAt      = null;
// Пора ли запустить суточную автоочистку. Сама очистка идёт НЕ здесь: её
// фоновым запросом запускает trash.js (purge_old.php, auto=true). Раньше она
// выполнялась в shutdown этого же запроса, и без fastcgi_finish_request() на
// хостинге ответ не заканчивался, пока шло удаление, — переход в корзину висел.
// См. tests/test_trash_auto_purge_nonblocking.php.
$autoPurgeDue     = false;

// Колонка «как Почта на Маке» (templates/partials/dashboard/sidebar.php):
// таблица и список таблиц — из config.php (TableResolver), числа по статусам
// всей таблицы считаются ниже отдельным try. По умолчанию — пусто: колонка
// без чисел лучше, чем корзина, которая не открылась.
$currentTable = $tableName;
$availableTables = isset($availableTables) && is_array($availableTables) ? $availableTables : [];
$byStatus = [];
$totals = ['all' => 0];
$statusFolders = ['version' => 0, 'folders' => []];

// Параметры trash-фильтра (для режима "выбрать все по фильтру" и сохранения в форме)
$trashFilterParams = [];
$statusList = [];
$deletedByMap = [];

try {
    requireAuth();
    checkSessionTimeout();
    
    $service = new AccountsService($tableName);
    
    // Проверяем, поддерживается ли Soft Delete
    $meta = $service->getColumnMetadata();
    $supportsSoftDelete = in_array('deleted_at', $meta['all'], true);
    
    if (!$supportsSoftDelete) {
        $errorMessage = 'Soft Delete не поддерживается. Поле deleted_at не существует в таблице accounts.';
        throw new Exception($errorMessage);
    }
    
    // Получаем параметры поиска
    $q = get_param('q', '');

    // Настройки retention (для колонки "возраст" и UI настройки)
    $trashSettings = TrashSettings::get();
    $retentionDays = $trashSettings['days'];
    $autoPurgeDue  = TrashSettings::isPurgeDue($trashSettings, time());

    // Сколько записей уже перешагнуло срок хранения и будет удалено НАВСЕГДА
    // ближайшей автоочисткой. Показываем это ДО удаления: purgeOlderThan()
    // удаляет физически, не пишет ни в account_history, ни в журнал отмены —
    // восстановить нечем. Раньше единственным следом была строчка в логе,
    // и пользователь узнавал о потере только по отсутствию записей.
    // Считаем ровно по тому же условию, по которому удаляем
    // (AccountsRepository::retentionWhereClause) — иначе предупреждение врало бы.
    $purgeDueCount = 0;
    if (!empty($trashSettings['enabled'])) {
        try {
            $purgeDueCount = $service->countTrashOlderThan((int)$retentionDays);
        } catch (Throwable $e) {
            // Не смогли посчитать — не показываем предупреждение вовсе.
            // Соврать числом хуже, чем промолчать; сам факт пишем в лог.
            Logger::warning('Trash: не удалось посчитать записи под автоочистку', [
                'error' => $e->getMessage(),
            ]);
            $purgeDueCount = 0;
        }
    }
    // Результат ПРОШЛОГО прогона: очистка идёт фоновым запросом уже после
    // отрисовки страницы, поэтому здесь виден итог предыдущего прогона
    // (trash.js после своего прогона сам перерисует список с новыми числами).
    $lastPurgeDeleted = (int)($trashSettings['last_purge_deleted'] ?? 0);
    $lastPurgeAt      = $trashSettings['last_purge_at'] ?? null;

    // Параметры, влияющие на trash-фильтр — прокидываем в шаблон для
    // режима "выбрать все по фильтру" (клиент шлёт их обратно в restore/delete).
    $TRASH_FILTER_KEYS = ['q', 'status', 'empty_status', 'only_empty', 'deleted_from', 'deleted_to'];
    foreach ($TRASH_FILTER_KEYS as $k) {
        if (isset($_GET[$k]) && $_GET[$k] !== '') {
            $trashFilterParams[$k] = $_GET[$k];
        }
    }

    // Список статусов для выпадающего фильтра
    try {
        $statusList = $service->getDistinctStatuses();
    } catch (Throwable $e) {
        $statusList = [];
    }

    // Числа колонки — те же, что на главной без фильтра: тот же расчёт с тем
    // же пустым фильтром, поэтому и общий кэш (StatsCache) — после главной
    // это чтение файла. Фильтры самой корзины ($_GET) сюда не идут.
    try {
        $sbStats = $service->getStatistics($service->createFilterFromRequest([]));
        $byStatus = isset($sbStats['byStatus']) && is_array($sbStats['byStatus']) ? $sbStats['byStatus'] : [];
        $totals = ['all' => (int)($sbStats['total'] ?? 0)];
    } catch (Throwable $e) {
        Logger::warning('Trash: не удалось посчитать статусы для колонки', ['error' => $e->getMessage()]);
    }
    // Папки статусов в колонке — те же, что на главной (не бросает)
    $statusFolders = StatusFoldersStore::load(Database::getInstance()->getConnection(), $tableName);

    // Получаем trash-фильтр (поиск + статус + диапазон дат + "только пустые" + deleted-only)
    $filter = $service->createTrashFilterFromRequest($_GET);
    
    // Пагинация
    require_once __DIR__ . '/includes/RequestHandler.php';
    require_once __DIR__ . '/includes/Config.php';
    $paginationParams = RequestHandler::getPaginationParams();
    $page = $paginationParams['page'];
    $perPage = $paginationParams['perPage'];
    
    // Сортировка
    $defaultSort = 'deleted_at';
    
    // Проверяем, доступна ли сортировка по deleted_at
    if (!in_array('deleted_at', $meta['all'], true)) {
        $defaultSort = 'id'; // Fallback на id, если deleted_at не существует
    }
    
    if (isset($meta['all']) && is_array($meta['all'])) {
        $sortParams = RequestHandler::getSortParams($meta['all']);
        $sort = $sortParams['sort'];
        $dir = $sortParams['dir'];
        
        // Валидация сортировки - если deleted_at недоступен, используем id
        if ($sort === 'deleted_at' && !in_array('deleted_at', $meta['all'], true)) {
            $sort = 'id';
        }
    } else {
        $sort = get_param('sort', $defaultSort);
        $dir = strtolower(get_param('dir', 'desc')) === 'desc' ? 'DESC' : 'ASC';
    }
    
    // Получаем количество удалённых записей (с фильтрами)
    $filteredTotal = $service->getAccountsCount($filter, true);
    
    // Корректируем страницу
    $pages = max(1, (int)ceil($filteredTotal / $perPage));
    
    if ($filteredTotal > 0) {
        $page = min(max(1, $page), $pages);
    } else {
        $page = 1;
    }
    
    $offset = ($page - 1) * $perPage;
    
    // Получаем данные таблицы (включая удалённые)
    $rows = $service->getAccounts($filter, $sort, $dir, $perPage, $offset, true);

    // Аудит "кто/когда удалил" для видимых строк — один батч-запрос к account_history
    // (легаси-записи, удалённые до появления аудита, останутся без автора → "неизвестно").
    $deletedByMap = [];
    if (!empty($rows)) {
        try {
            $visibleIds = array_map(static function ($r) { return (int)$r['id']; }, $rows);
            $deletedByMap = AuditLogger::getInstance()->getDeletedByForAccounts($visibleIds);
        } catch (Throwable $e) {
            $deletedByMap = [];
        }
    }

    // Метаданные колонок
    $ALL_COLUMNS = $meta['columns'];
    $NUMERIC_COLS = $meta['numeric'];

    // Подсчитываем количество удалённых
    $deletedCount = $filteredTotal;
    
} catch (Throwable $e) {
    Logger::error('FATAL ERROR in trash.php', [
        'message' => $e->getMessage(),
        'trace' => $e->getTraceAsString(),
        'file' => $e->getFile(),
        'line' => $e->getLine()
    ]);
    
    // Страница в ошибке — фоновую очистку не запускаем.
    $autoPurgeDue = false;

    // Показываем ошибку, но не останавливаем выполнение
    if (!isset($errorMessage)) {
        $errorMessage = $e->getMessage();
    }
    
    // Убедимся, что все переменные инициализированы
    if (!isset($supportsSoftDelete)) {
        $supportsSoftDelete = false;
    }
    
    // Если это критическая ошибка (нет подключения к БД), выводим страницу ошибки
    if (strpos($e->getMessage(), 'Database connection') !== false || 
        strpos($e->getMessage(), 'not initialized') !== false) {
        ErrorHandler::handleException($e);
        exit;
    }
}

// Подключаем шаблон
// Используем require (не require_once) для гарантии загрузки
try {
    require __DIR__ . '/templates/trash.php';
} catch (Throwable $e) {
    // Если шаблон не загрузился, выводим простую страницу ошибки
    Logger::error('Template load error in trash.php', [
        'message' => $e->getMessage(),
        'trace' => $e->getTraceAsString()
    ]);
    
    http_response_code(500);
    echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Ошибка</title></head><body>';
    echo '<h1>Ошибка загрузки шаблона</h1>';
    echo '<p>Произошла ошибка при загрузке страницы корзины.</p>';
    echo '<p><strong>Ошибка:</strong> ' . htmlspecialchars($e->getMessage()) . '</p>';
    echo '<p><a href="index.php">Вернуться к дашборду</a></p>';
    if (ini_get('display_errors')) {
        echo '<pre>' . htmlspecialchars($e->getTraceAsString()) . '</pre>';
    }
    echo '</body></html>';
    exit;
}
