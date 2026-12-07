<?php
/**
 * log.php — страница просмотра логов системы и истории действий пользователей
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/AnimatedIcons.php'; // значки кнопок с движением
require_once __DIR__ . '/includes/Logger.php';
require_once __DIR__ . '/includes/AuditLogger.php';
require_once __DIR__ . '/includes/Utils.php';
require_once __DIR__ . '/includes/Validator.php';
require_once __DIR__ . '/includes/SidebarModel.php'; // значок «Кольцо» в шапке

// Проверяем авторизацию
requireAuth();
checkSessionTimeout();

// Определяем тип логов (системные или действия пользователей)
$logType = $_GET['type'] ?? 'system'; // 'system' или 'actions'

// Обработка действия очистки логов
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['action']) && $_GET['action'] === 'clear') {
    header('Content-Type: application/json');

    // CSRF защита (токен из POST body или из заголовка)
    $postToken = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    try {
        Validator::validateCsrfToken($postToken);
    } catch (Throwable $e) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'CSRF validation failed']);
        exit;
    }

    // Строгая валидация даты — только формат YYYY-MM-DD и настоящая дата.
    // Это защита от path traversal ("../users") и null-byte injection.
    $clearDate = $_GET['date'] ?? date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$clearDate)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid date format']);
        exit;
    }
    $parts = explode('-', $clearDate);
    if (!checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid date']);
        exit;
    }

    Logger::ensureLogDir();
    $logDir = Logger::getLogDir();
    $logFile = $logDir . '/' . $clearDate . '.log';

    // Двойная защита: realpath должен остаться внутри $logDir.
    $realLogDir = realpath($logDir);
    $realLogFile = realpath($logFile);
    if ($realLogDir === false || $realLogFile === false ||
        strpos($realLogFile, $realLogDir . DIRECTORY_SEPARATOR) !== 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid log path']);
        exit;
    }

    if (file_exists($realLogFile)) {
        @unlink($realLogFile);
        echo json_encode(['success' => true]);
        exit;
    } else {
        echo json_encode(['success' => false, 'error' => 'Файл не найден']);
        exit;
    }
}

// Получаем параметры
$date = $_GET['date'] ?? date('Y-m-d');
$limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 500;
$level = $_GET['level'] ?? null;
$search = $_GET['search'] ?? '';
$accountId = isset($_GET['account_id']) ? (int)$_GET['account_id'] : 0;
$changedBy = $_GET['changed_by'] ?? '';

// Валидация
$limit = max(100, min(5000, $limit)); // От 100 до 5000
if ($level !== null && !in_array($level, ['DEBUG', 'INFO', 'WARNING', 'ERROR'], true)) {
    $level = null;
}

// Получаем логи в зависимости от типа
$logs = [];
$availableDates = [];
$auditLogs = [];
$totalAuditCount = 0;

if ($logType === 'actions') {
    // Получаем историю действий пользователей (audit log)
    require_once __DIR__ . '/includes/Database.php';
    $mysqli = Database::getInstance()->getConnection();
    $auditLogger = AuditLogger::getInstance();
    
    // Формируем SQL запрос с фильтрами
    $whereConditions = [];
    $params = [];
    $types = '';
    
    if ($accountId > 0) {
        $whereConditions[] = "account_id = ?";
        $params[] = $accountId;
        $types .= 'i';
    }
    
    if (!empty($changedBy)) {
        $whereConditions[] = "changed_by LIKE ?";
        $params[] = "%{$changedBy}%";
        $types .= 's';
    }
    
    if (!empty($search)) {
        $whereConditions[] = "(field_name LIKE ? OR old_value LIKE ? OR new_value LIKE ?)";
        $searchParam = "%{$search}%";
        $params[] = $searchParam;
        $params[] = $searchParam;
        $params[] = $searchParam;
        $types .= 'sss';
    }
    
    // Фильтр по дате
    $dateFrom = $date . ' 00:00:00';
    $dateTo = $date . ' 23:59:59';
    $whereConditions[] = "changed_at >= ? AND changed_at <= ?";
    $params[] = $dateFrom;
    $params[] = $dateTo;
    $types .= 'ss';
    
    $whereClause = !empty($whereConditions) ? 'WHERE ' . implode(' AND ', $whereConditions) : '';
    
    // Получаем общее количество
    $countSql = "SELECT COUNT(*) as total FROM account_history $whereClause";
    $countStmt = $mysqli->prepare($countSql);
    if ($countStmt && !empty($params)) {
        $countStmt->bind_param($types, ...$params);
        $countStmt->execute();
        $countResult = $countStmt->get_result();
        $totalAuditCount = $countResult->fetch_assoc()['total'] ?? 0;
        $countStmt->close();
    } elseif ($countStmt) {
        $countStmt->execute();
        $countResult = $countStmt->get_result();
        $totalAuditCount = $countResult->fetch_assoc()['total'] ?? 0;
        $countStmt->close();
    }
    
    // Получаем записи
    $sql = "SELECT * FROM account_history $whereClause ORDER BY changed_at DESC LIMIT ?";
    $params[] = $limit;
    $types .= 'i';
    
    $stmt = $mysqli->prepare($sql);
    if ($stmt) {
        if (!empty($params)) {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        
        while ($row = $result->fetch_assoc()) {
            $auditLogs[] = $row;
        }
        $stmt->close();
    }
    
    // Получаем доступные даты из audit log
    $datesSql = "SELECT DISTINCT DATE(changed_at) as log_date FROM account_history ORDER BY log_date DESC LIMIT 30";
    $datesResult = $mysqli->query($datesSql);
    if ($datesResult) {
        while ($row = $datesResult->fetch_assoc()) {
            $availableDates[] = $row['log_date'];
        }
    }
} else {
    // Получаем системные логи
    $logs = Logger::getLogs($date, $limit, $level);
    $availableDates = Logger::getAvailableDates();
    
    // Фильтрация по поиску
    if (!empty($search)) {
        $logs = array_filter($logs, function($line) use ($search) {
            return stripos($line, $search) !== false;
        });
    }
}

// Функция для экранирования
function e($string) {
    return htmlspecialchars($string, ENT_QUOTES, 'UTF-8');
}

// Функция для выделения уровня в логе
function highlightLevel($line) {
    $levels = [
        'ERROR' => '<span class="log-level log-error">[ERROR]</span>',
        'WARNING' => '<span class="log-level log-warning">[WARNING]</span>',
        'INFO' => '<span class="log-level log-info">[INFO]</span>',
        'DEBUG' => '<span class="log-level log-debug">[DEBUG]</span>',
    ];
    
    foreach ($levels as $level => $replacement) {
        $line = str_replace("[$level]", $replacement, $line);
    }
    
    return $line;
}
?>
<!DOCTYPE html>
<html lang="ru" class="mac-ui mac-solo">
<head>
  <meta charset="utf-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <script>
    (function(){try{var t=localStorage.getItem('dashboard-theme');
      if(!t){t=(window.matchMedia&&matchMedia('(prefers-color-scheme: dark)').matches)?'dark':'light';}
      document.documentElement.setAttribute('data-bs-theme',t);}catch(e){}})();
  </script>
  <title>Логи системы - Dashboard</title>
  <link rel="icon" type="image/svg+xml" href="assets/favicon.svg">
  <link href="assets/vendor/bootstrap/bootstrap.min.css" rel="stylesheet">
  <link href="assets/vendor/fontawesome/css/all.min.css" rel="stylesheet">
  <link href="assets/css/core-base.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <!-- core-components.css — стили своего окна вопроса (.app-dialog) -->
  <link href="assets/css/core-components.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <link href="assets/css/core-theme.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <link href="assets/css/core-mobile.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <link href="assets/css/core-design-v2.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <link href="assets/css/core-dark.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <!-- Каркас страниц без колонки: шапка-стекло, листы, вкладки, «было → стало» -->
  <link href="assets/css/solo-pages.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">

  <style>
    /* Логи системы — в материале главной (с 06.12.2026). Цвета — только
       токены --mac-*: готовых цветов и отдельного блока тёмной темы нет.
       Уровни: ошибка — «опасно» палитры, предупреждение — точка «внимание»,
       INFO и DEBUG — нейтральные (раньше INFO был синим). */
    .log-container {
      padding: 12px;
      max-height: 70vh;
      overflow-y: auto;
      font-family: var(--font-family-mono, 'Monaco', 'Menlo', monospace);
      font-size: 0.8125rem;
      line-height: 1.6;
      color: var(--mac-ink);
    }

    .log-line {
      padding: 4px 8px;
      border-bottom: 1px solid var(--mac-sep);
      word-break: break-all;
    }
    .log-line:last-child { border-bottom: 0; }
    .log-line:hover { background: var(--mac-fill-2); }

    .log-level {
      font-weight: 600;
      padding: 1px 6px;
      border-radius: 4px;
      display: inline-block;
      margin-right: 8px;
      background: var(--mac-fill-2);
      color: var(--mac-ink-2);
    }
    .log-error {
      background: var(--mac-danger-soft);
      color: var(--mac-ink);
      box-shadow: inset 0 0 0 1px var(--mac-danger-line);
    }
    .log-warning {
      color: var(--mac-ink);
      box-shadow: inset 0 0 0 1px var(--mac-sep-2), inset 3px 0 0 var(--mac-warn);
    }

    .filters-panel { padding: 16px 18px; margin-bottom: 14px; }
    /* Кнопки под списком лежат прямо на обоях. Красная надпись с прозрачной
       подсветкой наведения давала на обоях 4,39:1 при норме 4,5 (замер
       06.12.2026), поэтому под кнопками сплошная подложка. Селекторы длинные,
       потому что слой главной подключён последним и сильнее двух классов. */
    html.mac-solo .log-actions .btn { background: var(--mac-surface); }
    html.mac-solo .log-actions .btn-outline-danger:hover:not(:disabled) {
      background: color-mix(in srgb, var(--mac-danger) 8%, var(--mac-surface));
    }
    .log-stats { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin-top: 14px; color: var(--mac-ink); font-size: .8125rem; }

    /* Запись истории действий: обычный шрифт, значения — «было → стало» */
    .log-audit {
      padding: 14px 8px;
      border-bottom: 1px solid var(--mac-sep);
      font-family: var(--font-family-base, inherit);
      font-size: .875rem;
    }
    .log-audit:last-child { border-bottom: 0; }
    .log-audit__acc { font-weight: 700; color: var(--mac-ink); }
    .log-audit__meta { color: var(--mac-ink-2); font-size: .8125rem; }
    .log-audit code { display: block; color: inherit; font-size: inherit; background: none; padding: 0; word-break: break-all; white-space: pre-wrap; }

    /* Телефон: одна прокрутка на странице вместо окна в 70% экрана внутри
       неё, и перенос по словам — раньше break-all резал имя сотрудника и
       дату посередине («26.09. 2026 0 3:15:5 1»). Сами значения «Было/Стало»
       по-прежнему переносятся где угодно (у них свой стиль). */
    @media (max-width: 767.98px) {
      .log-container { max-height: none; overflow: visible; padding: 8px; }
      .log-line { word-break: normal; overflow-wrap: anywhere; }
      .log-audit .btn { margin-bottom: 6px; }
    }
  </style>
  <!-- Мобильный слой: после стилей страницы (см. шапку файла) -->
  <!-- Значки кнопок с движением (includes/AnimatedIcons.php): до мобильного слоя, как в бандле core.css -->
  <link href="assets/css/animated-icons.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <link href="assets/css/core-touch.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
  <!-- Материал главной (обои, токены --mac-*, окна): последним, как в бандле core.css -->
  <link href="assets/css/core-mac.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
</head>
<body>
<div class="mac-wall" aria-hidden="true"></div>
  <header class="solo-nav">
    <a class="solo-nav__brand" href="index.php" title="К таблице аккаунтов" aria-label="К таблице аккаунтов">
      <span class="solo-nav__mark"><?= SidebarModel::brandMarkSvg('lgSysLogo') ?></span>
    </a>
    <div class="solo-nav__titles">
      <h1 class="solo-nav__title">Логи системы</h1>
    </div>
    <div class="solo-nav__actions">
      <button type="button" id="themeToggle" class="btn btn-sm" title="Тёмная тема" aria-pressed="false" aria-label="Переключить тему">
        <?= AnimatedIcons::html('theme') ?>
      </button>
      <a href="index.php" class="btn btn-sm">
        <?= AnimatedIcons::html('arrow-left') ?>
        Назад к дашборду
      </a>
    </div>
  </header>

  <main class="solo-main solo-main--wide">
    <!-- Вкладки для переключения между типами логов -->
    <ul class="nav nav-tabs mb-3" role="tablist">
      <li class="nav-item" role="presentation">
        <button class="nav-link <?= $logType === 'system' ? 'active' : '' ?>" 
                onclick="location.href='?type=system&date=<?= e($date) ?>&limit=<?= $limit ?>'" 
                type="button">
          <?= AnimatedIcons::html('server', 'me-2') ?>
          Системные логи
        </button>
      </li>
      <li class="nav-item" role="presentation">
        <button class="nav-link <?= $logType === 'actions' ? 'active' : '' ?>" 
                onclick="location.href='?type=actions&date=<?= e($date) ?>&limit=<?= $limit ?>'" 
                type="button">
          <?= AnimatedIcons::html('history', 'me-2') ?>
          История действий
        </button>
      </li>
    </ul>
    
    <!-- Панель фильтров -->
    <div class="solo-sheet filters-panel">
      <form method="get" class="row g-3">
        <input type="hidden" name="type" value="<?= e($logType) ?>">
        
        <div class="col-md-2">
          <label class="form-label">Дата</label>
          <select name="date" class="form-select">
            <?php if (empty($availableDates)): ?>
              <option value="<?= e($date) ?>"><?= e($date) ?></option>
            <?php else: ?>
              <?php foreach ($availableDates as $availableDate): ?>
                <option value="<?= e($availableDate) ?>" <?= $date === $availableDate ? 'selected' : '' ?>>
                  <?= e($availableDate) ?>
                </option>
              <?php endforeach; ?>
            <?php endif; ?>
          </select>
        </div>
        
        <?php if ($logType === 'system'): ?>
          <div class="col-md-2">
            <label class="form-label">Уровень</label>
            <select name="level" class="form-select">
              <option value="">Все уровни</option>
              <option value="ERROR" <?= $level === 'ERROR' ? 'selected' : '' ?>>ERROR</option>
              <option value="WARNING" <?= $level === 'WARNING' ? 'selected' : '' ?>>WARNING</option>
              <option value="INFO" <?= $level === 'INFO' ? 'selected' : '' ?>>INFO</option>
              <option value="DEBUG" <?= $level === 'DEBUG' ? 'selected' : '' ?>>DEBUG</option>
            </select>
          </div>
        <?php else: ?>
          <div class="col-md-2">
            <label class="form-label">ID аккаунта</label>
            <input type="number" inputmode="numeric" name="account_id" class="form-control" 
                   placeholder="Фильтр по ID" value="<?= $accountId > 0 ? $accountId : '' ?>">
          </div>
          <div class="col-md-2">
            <label class="form-label">Пользователь</label>
            <input type="text" name="changed_by" class="form-control" 
                   placeholder="Фильтр по пользователю" value="<?= e($changedBy) ?>">
          </div>
        <?php endif; ?>
        
        <div class="col-md-2">
          <label class="form-label">Лимит строк</label>
          <select name="limit" class="form-select">
            <option value="100" <?= $limit === 100 ? 'selected' : '' ?>>100</option>
            <option value="500" <?= $limit === 500 ? 'selected' : '' ?>>500</option>
            <option value="1000" <?= $limit === 1000 ? 'selected' : '' ?>>1000</option>
            <option value="2000" <?= $limit === 2000 ? 'selected' : '' ?>>2000</option>
            <option value="5000" <?= $limit === 5000 ? 'selected' : '' ?>>5000</option>
          </select>
        </div>
        
        <div class="col-md-3">
          <label class="form-label">Поиск</label>
          <input type="text" enterkeyhint="search" autocapitalize="off" autocorrect="off" spellcheck="false" name="search" class="form-control" 
                 placeholder="Поиск в логах..." value="<?= e($search) ?>">
        </div>
        
        <div class="col-md-auto d-flex align-items-end">
          <button type="submit" class="btn btn-primary w-100 text-nowrap">
            <?= AnimatedIcons::html('funnel', 'me-2') ?>
            Применить
          </button>
        </div>
      </form>
      
      <!-- Статистика -->
      <div class="log-stats">
        <strong>Статистика:</strong>
        <?php if ($logType === 'system'): ?>
          <?php
          $errorCount = 0;
          $warningCount = 0;
          $infoCount = 0;
          $debugCount = 0;
          
          foreach ($logs as $log) {
            if (strpos($log, '[ERROR]') !== false) $errorCount++;
            elseif (strpos($log, '[WARNING]') !== false) $warningCount++;
            elseif (strpos($log, '[INFO]') !== false) $infoCount++;
            elseif (strpos($log, '[DEBUG]') !== false) $debugCount++;
          }
          ?>
          <span class="solo-pill solo-pill--danger">ERROR: <?= $errorCount ?></span>
          <span class="solo-pill solo-pill--warn"><i class="fas fa-circle" aria-hidden="true" style="font-size:.4rem"></i>WARNING: <?= $warningCount ?></span>
          <span class="solo-pill">INFO: <?= $infoCount ?></span>
          <span class="solo-pill">DEBUG: <?= $debugCount ?></span>
          <span class="solo-pill solo-pill--accent">Всего: <?= count($logs) ?></span>
        <?php else: ?>
          <span class="solo-pill solo-pill--accent">Всего записей: <?= $totalAuditCount ?></span>
          <span class="solo-pill">Показано: <?= count($auditLogs) ?></span>
        <?php endif; ?>
      </div>
    </div>
    
    <!-- Логи -->
    <div class="solo-sheet log-container">
      <?php if ($logType === 'system'): ?>
        <?php if (empty($logs)): ?>
          <div class="solo-empty">
            <i class="fas fa-inbox fa-3x mb-3" aria-hidden="true"></i>
            <p>Логи не найдены для выбранных параметров</p>
          </div>
        <?php else: ?>
          <?php foreach ($logs as $log): ?>
            <div class="log-line">
              <?= highlightLevel(e($log)) ?>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      <?php else: ?>
        <?php if (empty($auditLogs)): ?>
          <div class="solo-empty">
            <i class="fas fa-inbox fa-3x mb-3" aria-hidden="true"></i>
            <p>История действий не найдена для выбранных параметров</p>
          </div>
        <?php else: ?>
          <?php foreach ($auditLogs as $item): ?>
            <div class="log-audit">
              <div class="d-flex justify-content-between align-items-start flex-wrap gap-1 mb-2">
                <div>
                  <span class="log-audit__acc">Аккаунт #<?= e($item['account_id']) ?></span>
                  <span class="solo-pill ms-2"><?= e($item['field_name']) ?></span>
                  <small class="log-audit__meta ms-2">
                    <i class="fas fa-user me-1"></i>
                    <?= e($item['changed_by']) ?>
                  </small>
                  <?php if (!empty($item['ip_address'])): ?>
                    <small class="log-audit__meta ms-2">
                      <i class="fas fa-network-wired me-1"></i>
                      <?= e($item['ip_address']) ?>
                    </small>
                  <?php endif; ?>
                </div>
                <small class="log-audit__meta text-nowrap">
                  <?= date('d.m.Y H:i:s', strtotime($item['changed_at'])) ?>
                </small>
              </div>
              
              <div class="row g-2">
                <?php if (!empty($item['old_value'])): ?>
                  <div class="col-md-6">
                    <div class="solo-old">
                      <span class="solo-old__label">Было</span>
                      <code><?= e($item['old_value']) ?></code>
                    </div>
                  </div>
                <?php endif; ?>
                
                <?php if (!empty($item['new_value'])): ?>
                  <div class="col-md-6">
                    <div class="solo-new">
                      <span class="solo-new__label">Стало</span>
                      <code><?= e($item['new_value']) ?></code>
                    </div>
                  </div>
                <?php endif; ?>
              </div>
              
              <div class="mt-2">
                <a href="view.php?id=<?= $item['account_id'] ?>" class="btn btn-sm btn-outline-primary">
                  <?= AnimatedIcons::html('eye', 'me-1') ?>
                  Просмотр аккаунта
                </a>
                <a href="history.php?id=<?= $item['account_id'] ?>" class="btn btn-sm btn-outline-secondary">
                  <?= AnimatedIcons::html('history', 'me-1') ?>
                  История аккаунта
                </a>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      <?php endif; ?>
    </div>
    
    <!-- Кнопка обновления -->
    <div class="mt-3 text-center log-actions">
      <button type="button" onclick="location.reload()" class="btn btn-outline-secondary">
        <?= AnimatedIcons::html('refresh', 'me-2') ?>
        Обновить
      </button>
      <?php if ($logType === 'system'): ?>
        <button type="button" onclick="clearLogs()" class="btn btn-outline-danger ms-2">
          <?= AnimatedIcons::html('trash', 'me-2') ?>
          Очистить логи за сегодня
        </button>
      <?php endif; ?>
    </div>
    <!-- Показывается, только если окно вопроса не загрузилось: молчащая кнопка хуже честного отказа -->
    <div class="alert alert-danger mt-3" id="logAskFailed" role="alert" hidden>Не удалось показать вопрос — обновите страницу. Логи не очищены.</div>
  </main>

  <!-- Свои окна вопросов: раньше скрипта страницы, который их зовёт -->
  <script src="assets/js/modules/dialogs.js?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>"></script>
  <script>
    // Автообновление каждые 10 секунд
    let autoRefresh = false;
    
    function toggleAutoRefresh() {
      autoRefresh = !autoRefresh;
      if (autoRefresh) {
        setInterval(() => {
          location.reload();
        }, 10000);
      }
    }
    
    // Вопросы и сообщения — своими окнами панели (modules/dialogs.js), а не
    // системными окошками браузера (до 06.12.2026 здесь были confirm() и
    // два alert()). Если модуль не загрузился, отвечаем «нет»: без вопроса
    // логи не стираем.
    function askToClear() {
      const dialogs = window.DashboardDialogs;
      if (!dialogs || typeof dialogs.confirm !== 'function') {
        const warn = document.getElementById('logAskFailed');
        if (warn) warn.hidden = false;
        return Promise.resolve(false);
      }
      return dialogs.confirm({
        title: 'Очистить логи за сегодня?',
        message: 'Все записи системного журнала за сегодняшний день будут стёрты. Вернуть их нельзя.',
        confirmText: 'Очистить',
        danger: true
      });
    }
    function tellClearFailed(reason) {
      const dialogs = window.DashboardDialogs;
      if (dialogs && typeof dialogs.alert === 'function') {
        dialogs.alert({ title: 'Не удалось очистить логи', message: reason });
      }
    }

    function clearLogs() {
      askToClear().then(yes => {
        if (!yes) return;
        const csrf = <?= json_encode($_SESSION['csrf_token'] ?? '', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
        const body = new URLSearchParams({ csrf: csrf });
        fetch('log.php?action=clear&date=<?= date('Y-m-d') ?>', {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            'X-Requested-With': 'XMLHttpRequest',
            'Content-Type': 'application/x-www-form-urlencoded',
            'X-CSRF-Token': csrf
          },
          body: body.toString()
        })
        .then(response => response.json())
        .then(data => {
          if (data.success) {
            location.reload();
          } else {
            tellClearFailed(data.error || 'Неизвестная ошибка');
          }
        })
        .catch(error => {
          tellClearFailed(error.message);
        });
      });
    }
    
    // Прокрутка вниз при загрузке
    window.addEventListener('load', () => {
      const container = document.querySelector('.log-container');
      if (container) {
        container.scrollTop = 0; // Показываем новые логи сверху
      }
    });
  </script>
  <script src="assets/js/theme-toggle.js?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" defer></script>
</body>
</html>

