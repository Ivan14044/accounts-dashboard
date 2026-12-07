<?php
/**
 * admin_logs.php — Журнал действий сотрудников (Audit Log для администратора)
 * Показывает ВСЕ движения аккаунтов: смену статусов, редактирование полей,
 * массовые операции, удаления — с фильтрацией и пагинацией.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/AnimatedIcons.php'; // значки кнопок с движением
require_once __DIR__ . '/includes/Database.php';
require_once __DIR__ . '/includes/AuditLogger.php';
require_once __DIR__ . '/includes/Utils.php';
require_once __DIR__ . '/includes/Validator.php';
require_once __DIR__ . '/includes/Csv.php';
require_once __DIR__ . '/includes/ExportAudit.php';
require_once __DIR__ . '/includes/SidebarModel.php'; // значок «Кольцо» в шапке

// Проверяем авторизацию
requireAuth();
checkSessionTimeout();

// Экранирование
function e($string) {
    return htmlspecialchars((string)$string, ENT_QUOTES, 'UTF-8');
}

/**
 * Защита от CSV/formula injection при открытии в Excel.
 * Реализация одна на проект — {@see Csv::sanitizeCell()}; здесь только псевдоним,
 * чтобы не переписывать вызовы ниже.
 *
 * @param mixed $value
 * @return string
 */
function sanitizeCsvCell($value): string {
    return Csv::sanitizeCell($value);
}

// ===== Экспорт CSV =====
// Требуем POST + CSRF — чтобы нельзя было выкачать весь audit log ссылкой CSRF.
if (
    (($_POST['export'] ?? '') === 'csv') &&
    (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST')
) {
    try {
        Validator::validateCsrfToken((string)($_POST['csrf'] ?? ''));
    } catch (Throwable $e) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        die('CSRF validation failed');
    }

    // Переносим все нужные фильтры из POST в $_GET чтобы сохранить дальнейшую логику.
    foreach (['date_from','date_to','user','field','account_id','search','period'] as $k) {
        if (isset($_POST[$k])) { $_GET[$k] = $_POST[$k]; }
    }
    $_GET['export'] = 'csv';
}

if (isset($_GET['export']) && $_GET['export'] === 'csv' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $mysqli = Database::getInstance()->getConnection();

    $exportWhere = [];
    $exportParams = [];
    $exportTypes = '';

    $dateFrom = $_GET['date_from'] ?? '';
    $dateTo = $_GET['date_to'] ?? '';
    $filterUser = $_GET['user'] ?? '';
    $filterField = $_GET['field'] ?? '';
    $filterAccountId = isset($_GET['account_id']) ? (int)$_GET['account_id'] : 0;
    $filterSearch = $_GET['search'] ?? '';

    if (!empty($dateFrom)) {
        $exportWhere[] = "h.changed_at >= ?";
        $exportParams[] = $dateFrom . ' 00:00:00';
        $exportTypes .= 's';
    }
    if (!empty($dateTo)) {
        $exportWhere[] = "h.changed_at <= ?";
        $exportParams[] = $dateTo . ' 23:59:59';
        $exportTypes .= 's';
    }
    if (!empty($filterUser)) {
        $exportWhere[] = "h.changed_by = ?";
        $exportParams[] = $filterUser;
        $exportTypes .= 's';
    }
    if (!empty($filterField)) {
        $exportWhere[] = "h.field_name = ?";
        $exportParams[] = $filterField;
        $exportTypes .= 's';
    }
    if ($filterAccountId > 0) {
        $exportWhere[] = "h.account_id = ?";
        $exportParams[] = $filterAccountId;
        $exportTypes .= 'i';
    }
    if (!empty($filterSearch)) {
        $exportWhere[] = "(h.old_value LIKE ? OR h.new_value LIKE ? OR h.changed_by LIKE ?)";
        $s = "%{$filterSearch}%";
        $exportParams[] = $s;
        $exportParams[] = $s;
        $exportParams[] = $s;
        $exportTypes .= 'sss';
    }

    $whereClause = !empty($exportWhere) ? 'WHERE ' . implode(' AND ', $exportWhere) : '';
    $sql = "SELECT h.* FROM account_history h $whereClause ORDER BY h.changed_at DESC LIMIT 10000";

    $stmt = $mysqli->prepare($sql);
    if ($stmt) {
        if (!empty($exportParams)) {
            $stmt->bind_param($exportTypes, ...$exportParams);
        }
        $stmt->execute();
        $result = $stmt->get_result();

        try {
            $exportAudit = new ExportAudit($mysqli, 'account_history', 'csv', 'audit_log', 'filtered', ['id', 'account_id', 'field_name', 'old_value', 'new_value', 'changed_by', 'changed_at', 'ip_address']);
        } catch (Throwable $e) {
            $stmt->close();
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
            die('Export audit unavailable');
        }

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="audit_log_' . date('Y-m-d_H-i') . '.csv"');

        $output = fopen('php://output', 'w');
        fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));

        // Разделитель `,` — исторический формат этой выгрузки, менять нельзя.
        // Csv::writeRow вместо голого fputcsv: дефолтный escape='\' портит
        // значения с обратными слэшами (в истории это cookies и token).
        Csv::writeRow($output, ['ID', 'ID аккаунта', 'Поле', 'Старое значение', 'Новое значение', 'Пользователь', 'Дата/Время', 'IP-адрес'], ',');

        while ($row = $result->fetch_assoc()) {
            $exportAudit->addIdCount(1);
            Csv::writeRow($output, [
                sanitizeCsvCell($row['id']),
                sanitizeCsvCell($row['account_id']),
                sanitizeCsvCell($row['field_name']),
                sanitizeCsvCell($row['old_value']),
                sanitizeCsvCell($row['new_value']),
                sanitizeCsvCell($row['changed_by']),
                sanitizeCsvCell($row['changed_at']),
                sanitizeCsvCell($row['ip_address']),
            ], ',');
        }

        fclose($output);
        $exportAudit->complete();
        $stmt->close();
        exit;
    }
}

// ===== API: получить уникальных пользователей =====
if (isset($_GET['api']) && $_GET['api'] === 'users') {
    $mysqli = Database::getInstance()->getConnection();
    $result = $mysqli->query("SELECT DISTINCT changed_by FROM account_history ORDER BY changed_by ASC");
    $users = [];
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $users[] = $row['changed_by'];
        }
    }
    header('Content-Type: application/json');
    echo json_encode($users);
    exit;
}

// ===== API: получить уникальные поля =====
if (isset($_GET['api']) && $_GET['api'] === 'fields') {
    $mysqli = Database::getInstance()->getConnection();
    $result = $mysqli->query("SELECT DISTINCT field_name FROM account_history ORDER BY field_name ASC");
    $fields = [];
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $fields[] = $row['field_name'];
        }
    }
    header('Content-Type: application/json');
    echo json_encode($fields);
    exit;
}

// ===== Основная логика =====
$mysqli = Database::getInstance()->getConnection();

// Быстрые периоды
$period = $_GET['period'] ?? '';
switch ($period) {
    case 'today':
        $dateFrom = date('Y-m-d');
        $dateTo = date('Y-m-d');
        break;
    case 'yesterday':
        $dateFrom = date('Y-m-d', strtotime('-1 day'));
        $dateTo = date('Y-m-d', strtotime('-1 day'));
        break;
    case '3days':
        $dateFrom = date('Y-m-d', strtotime('-3 days'));
        $dateTo = date('Y-m-d');
        break;
    case 'week':
        $dateFrom = date('Y-m-d', strtotime('-7 days'));
        $dateTo = date('Y-m-d');
        break;
    case 'month':
        $dateFrom = date('Y-m-d', strtotime('-30 days'));
        $dateTo = date('Y-m-d');
        break;
    case 'all':
        $dateFrom = '';
        $dateTo = '';
        break;
    default:
        $dateFrom = $_GET['date_from'] ?? date('Y-m-d', strtotime('-7 days'));
        $dateTo = $_GET['date_to'] ?? date('Y-m-d');
        break;
}

$filterUser = $_GET['user'] ?? '';
$filterField = $_GET['field'] ?? '';
$filterAccountId = isset($_GET['account_id']) ? (int)$_GET['account_id'] : 0;
$filterSearch = $_GET['search'] ?? '';
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = max(20, min(200, (int)($_GET['per_page'] ?? 50)));

// Собираем WHERE
$whereConditions = [];
$params = [];
$types = '';

if (!empty($dateFrom)) {
    $whereConditions[] = "h.changed_at >= ?";
    $params[] = $dateFrom . ' 00:00:00';
    $types .= 's';
}

if (!empty($dateTo)) {
    $whereConditions[] = "h.changed_at <= ?";
    $params[] = $dateTo . ' 23:59:59';
    $types .= 's';
}

if (!empty($filterUser)) {
    $whereConditions[] = "h.changed_by = ?";
    $params[] = $filterUser;
    $types .= 's';
}

if (!empty($filterField)) {
    $whereConditions[] = "h.field_name = ?";
    $params[] = $filterField;
    $types .= 's';
}

if ($filterAccountId > 0) {
    $whereConditions[] = "h.account_id = ?";
    $params[] = $filterAccountId;
    $types .= 'i';
}

if (!empty($filterSearch)) {
    $whereConditions[] = "(h.old_value LIKE ? OR h.new_value LIKE ? OR h.changed_by LIKE ?)";
    $s = "%{$filterSearch}%";
    $params[] = $s;
    $params[] = $s;
    $params[] = $s;
    $types .= 'sss';
}

$whereClause = !empty($whereConditions) ? 'WHERE ' . implode(' AND ', $whereConditions) : '';

// Подсчёт общего количества
$countSql = "SELECT COUNT(*) as total FROM account_history h $whereClause";
$countStmt = $mysqli->prepare($countSql);
$totalCount = 0;
if ($countStmt) {
    if (!empty($params)) {
        $countStmt->bind_param($types, ...$params);
    }
    $countStmt->execute();
    $totalCount = $countStmt->get_result()->fetch_assoc()['total'] ?? 0;
    $countStmt->close();
}

// Пагинация
$totalPages = max(1, ceil($totalCount / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

// Получаем записи
$sql = "SELECT h.* FROM account_history h $whereClause ORDER BY h.changed_at DESC LIMIT ? OFFSET ?";
$params[] = $perPage;
$params[] = $offset;
$types .= 'ii';

$logs = [];
$stmt = $mysqli->prepare($sql);
if ($stmt) {
    if (!empty($params)) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $logs[] = $row;
    }
    $stmt->close();
}

// Статистика: действия по пользователям за период
$statsUsers = [];
$statsSql = "SELECT changed_by, COUNT(*) as cnt FROM account_history h $whereClause GROUP BY changed_by ORDER BY cnt DESC LIMIT 20";
$statsParams = array_slice($params, 0, -2);
$statsTypes = substr($types, 0, -2);

$statsStmt = $mysqli->prepare($statsSql);
if ($statsStmt) {
    if (!empty($statsParams)) {
        $statsStmt->bind_param($statsTypes, ...$statsParams);
    }
    $statsStmt->execute();
    $statsResult = $statsStmt->get_result();
    while ($row = $statsResult->fetch_assoc()) {
        $statsUsers[] = $row;
    }
    $statsStmt->close();
}

// Статистика: действия по полям за период
$statsFields = [];
$fieldsSql = "SELECT field_name, COUNT(*) as cnt FROM account_history h $whereClause GROUP BY field_name ORDER BY cnt DESC LIMIT 20";
$fieldsStmt = $mysqli->prepare($fieldsSql);
if ($fieldsStmt) {
    if (!empty($statsParams)) {
        $fieldsStmt->bind_param($statsTypes, ...$statsParams);
    }
    $fieldsStmt->execute();
    $fieldsResult = $fieldsStmt->get_result();
    while ($row = $fieldsResult->fetch_assoc()) {
        $statsFields[] = $row;
    }
    $fieldsStmt->close();
}

// Статистика: действия за сегодня
$todayCount = 0;
$todayStmt = $mysqli->prepare("SELECT COUNT(*) as cnt FROM account_history WHERE changed_at >= ?");
if ($todayStmt) {
    $todayDate = date('Y-m-d') . ' 00:00:00';
    $todayStmt->bind_param('s', $todayDate);
    $todayStmt->execute();
    $todayCount = $todayStmt->get_result()->fetch_assoc()['cnt'] ?? 0;
    $todayStmt->close();
}

// Получаем списки для фильтров
$allUsers = [];
$usersResult = $mysqli->query("SELECT DISTINCT changed_by FROM account_history ORDER BY changed_by ASC");
if ($usersResult) {
    while ($row = $usersResult->fetch_assoc()) {
        $allUsers[] = $row['changed_by'];
    }
}

$allFields = [];
$fieldsResult2 = $mysqli->query("SELECT DISTINCT field_name FROM account_history ORDER BY field_name ASC");
if ($fieldsResult2) {
    while ($row = $fieldsResult2->fetch_assoc()) {
        $allFields[] = $row['field_name'];
    }
}

// Хелпер для читабельного названия поля
function fieldLabel(string $field): string {
    $labels = [
        'status' => 'Статус',
        'email' => 'Email',
        'email_password' => 'Пароль почты',
        'password' => 'Пароль',
        'login' => 'Логин',
        'cookies' => 'Cookies',
        'first_cookie' => 'First Cookie',
        'token' => 'Токен',
        'two_fa' => '2FA',
        'notes' => 'Заметки',
        'description' => 'Описание',
        'proxy' => 'Прокси',
        'user_agent' => 'User Agent',
        'id_soc_account' => 'ID соц. аккаунта',
        'api_key' => 'API ключ',
        'name' => 'Имя',
        'phone' => 'Телефон',
        'birthday' => 'Дата рождения',
        'gender' => 'Пол',
        'country' => 'Страна',
    ];
    return $labels[strtolower($field)] ?? $field;
}

// Хелпер для иконки действия
function fieldIcon(string $field): string {
    $icons = [
        'status' => 'fa-exchange-alt',
        'email' => 'fa-envelope',
        'email_password' => 'fa-key',
        'password' => 'fa-lock',
        'login' => 'fa-user',
        'cookies' => 'fa-cookie-bite',
        'first_cookie' => 'fa-cookie',
        'token' => 'fa-shield-alt',
        'two_fa' => 'fa-mobile-alt',
        'notes' => 'fa-sticky-note',
        'description' => 'fa-align-left',
        'proxy' => 'fa-globe',
        'user_agent' => 'fa-desktop',
        'id_soc_account' => 'fa-id-badge',
        'name' => 'fa-signature',
        'phone' => 'fa-phone',
    ];
    return $icons[strtolower($field)] ?? 'fa-edit';
}

/**
 * Тон плашки действия и полосы в сводке «по типам изменений».
 *
 * До 06.12.2026 у каждого поля был свой готовый цвет Bootstrap (синий,
 * фиолетовый, зелёный, розовый…) — он шёл прямо в style="" и не менялся в
 * тёмной теме. В палитре главной таких цветов нет, поэтому тонов три, а
 * поля различаются значком (см. fieldIcon()):
 *   accent — смена статуса, самое частое действие;
 *   danger — секреты (пароли, токен): на них стоит посмотреть внимательнее;
 *   plain  — всё остальное.
 *
 * @param string $field имя поля из account_history
 * @return string accent|danger|plain
 */
function actionTone(string $field): string {
    $tones = [
        'status' => 'accent',
        'password' => 'danger',
        'email_password' => 'danger',
        'token' => 'danger',
    ];
    return $tones[strtolower($field)] ?? 'plain';
}

// Функция для построения URL с текущими фильтрами
function buildUrl(array $overrides = []): string {
    $params = [
        'date_from' => $_GET['date_from'] ?? '',
        'date_to' => $_GET['date_to'] ?? '',
        'user' => $_GET['user'] ?? '',
        'field' => $_GET['field'] ?? '',
        'account_id' => $_GET['account_id'] ?? '',
        'search' => $_GET['search'] ?? '',
        'page' => $_GET['page'] ?? 1,
        'per_page' => $_GET['per_page'] ?? 50,
        'period' => $_GET['period'] ?? '',
    ];
    $params = array_merge($params, $overrides);
    $params = array_filter($params, function($v) { return $v !== '' && $v !== 0 && $v !== '0'; });
    return 'admin_logs.php?' . http_build_query($params);
}

// Определяем активный период для кнопок
function activePeriod(): string {
    return $_GET['period'] ?? '';
}
?>
<!DOCTYPE html>
<html lang="ru" class="mac-ui mac-solo">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <script>
      (function(){try{var t=localStorage.getItem('dashboard-theme');
        if(!t){t=(window.matchMedia&&matchMedia('(prefers-color-scheme: dark)').matches)?'dark':'light';}
        document.documentElement.setAttribute('data-bs-theme',t);}catch(e){}})();
    </script>
    <title>Журнал действий — Dashboard</title>
    <link rel="icon" type="image/svg+xml" href="assets/favicon.svg">
    <link href="assets/vendor/bootstrap/bootstrap.min.css" rel="stylesheet">
    <link href="assets/vendor/fontawesome/css/all.min.css" rel="stylesheet">
    <link href="assets/css/core-base.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
    <link href="assets/css/core-theme.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
    <link href="assets/css/core-mobile.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
    <link href="assets/css/core-design-v2.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
    <link href="assets/css/core-dark.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
    <!-- Каркас страниц без колонки: шапка-стекло, листы, «было → стало», страницы -->
    <link href="assets/css/solo-pages.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">

    <style>
        /* Журнал действий — в материале главной (с 06.12.2026).
           Цвета — только токены --mac-*: готовых цветов и отдельного блока
           тёмной темы здесь нет. Раньше шапка была тёмно-синей в обеих
           темах, плашки действий — девяти цветов Bootstrap, «было» —
           красным, «стало» — зелёным.

           Имена .al-stats / .al-stat / .al-table-wrap — свои: прежние
           .stats-grid / .stat-card / .table-wrapper совпадали с классами
           главной, и её стили (core-base.css, core-mac.css) перекрашивали бы
           карточки журнала. */

        /* === Числа сверху === */
        .al-stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 12px;
            margin-bottom: 16px;
        }
        .al-stat { padding: 16px; text-align: center; }
        .al-stat__icon { font-size: 1.1rem; margin-bottom: 6px; color: var(--mac-ink-3); }
        .al-stat__num { font-size: 1.7rem; font-weight: 700; line-height: 1.15; letter-spacing: -.02em; color: var(--mac-ink); font-variant-numeric: tabular-nums; }
        .al-stat__label { font-size: 0.75rem; font-weight: 600; color: var(--mac-ink-2); margin-top: 2px; }

        /* === Быстрые периоды: капсулы прямо на обоях === */
        .period-buttons { display: flex; gap: 6px; flex-wrap: wrap; margin: 0 2px 16px; }
        .period-buttons .period-btn {
            padding: 6px 14px;
            border-radius: 999px;
            font-size: 0.8125rem;
            font-weight: 500;
            background: var(--mac-ctl);
            color: var(--mac-ink);
            text-decoration: none;
            box-shadow: 0 0 0 .5px var(--mac-glass-edge), 0 1px 2px var(--mac-sh-2);
            transition: background-color 0.15s ease;
        }
        .period-buttons .period-btn:hover { background: var(--mac-hl); color: var(--mac-ink); }
        .period-buttons .period-btn.active { background: var(--mac-accent); color: var(--mac-accent-ink); box-shadow: none; }
        .period-buttons .period-btn i { color: var(--mac-ink-2); }
        .period-buttons .period-btn.active i { color: inherit; }

        /* === Листы с фильтрами и сводками === */
        .filters-card { padding: 16px 18px; margin-bottom: 16px; }
        .al-card-title { font-size: 0.8125rem; font-weight: 700; color: var(--mac-ink); }
        .al-card-title i { color: var(--mac-ink-2); }

        /* === Таблица записей === */
        .logs-card { overflow: hidden; }
        .logs-card .card-header-custom {
            padding: 12px 18px;
            border-bottom: 1px solid var(--mac-sep);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
        }

        .log-table { width: 100%; border-collapse: collapse; }
        .log-table thead th {
            background: var(--mac-surface); padding: 10px 12px;
            font-size: 0.75rem; font-weight: 600; color: var(--mac-ink-2);
            border-bottom: 1px solid var(--mac-sep-2);
            white-space: nowrap; position: sticky; top: 0; z-index: 10;
        }
        .log-table tbody tr {
            border-bottom: 1px solid var(--mac-sep);
            transition: background 0.1s;
            cursor: pointer;
        }
        .log-table tbody tr:hover { background: var(--mac-fill-2); }
        .log-table td { padding: 10px 12px; font-size: 0.875rem; vertical-align: middle; color: var(--mac-ink); }
        .log-table .al-time { font-size: 0.78rem; color: var(--mac-ink-2); }

        /* === Плашка действия: тон несёт значок, текст всегда основной === */
        .field-badge {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 2px 10px; border-radius: 999px;
            font-size: 0.75rem; font-weight: 600; white-space: nowrap;
            background: var(--mac-fill-2); color: var(--mac-ink);
        }
        .field-badge i { font-size: 0.7rem; color: var(--mac-ink-2); }
        .field-badge[data-tone="accent"] { background: var(--mac-accent-soft); box-shadow: inset 0 0 0 1px var(--mac-accent-line); }
        .field-badge[data-tone="accent"] i { color: var(--mac-accent); }
        .field-badge[data-tone="danger"] { background: var(--mac-danger-soft); box-shadow: inset 0 0 0 1px var(--mac-danger-line); }
        .field-badge[data-tone="danger"] i { color: var(--mac-danger); }

        /* === Значения: «было» — тихое, «стало» — мягкий акцент === */
        .value-cell { max-width: 220px; overflow: hidden; text-overflow: ellipsis; }
        .value-old,
        .value-new {
            padding: 2px 8px; border-radius: 6px;
            font-size: 0.8125rem; font-family: var(--font-family-mono, monospace);
            display: inline-block; max-width: 200px; vertical-align: middle;
            overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
        }
        .value-old { background: var(--mac-fill-2); color: var(--mac-ink-2); }
        .value-new { background: var(--mac-accent-soft); color: var(--mac-ink); }

        /* === Сотрудник === */
        .log-table .user-badge {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 3px 10px; background: var(--mac-fill-2);
            border-radius: 999px;
            font-size: 0.8125rem; font-weight: 500; color: var(--mac-ink); white-space: nowrap;
        }
        .log-table .user-badge:hover { background: var(--mac-fill); color: var(--mac-ink); }
        .user-badge .user-dot { flex: none; width: 6px; height: 6px; border-radius: 50%; background: var(--mac-accent); }

        /* === Аккаунт === */
        .log-table .account-link {
            display: inline-flex; align-items: center; gap: 4px;
            font-weight: 600; color: var(--mac-ink); text-decoration: none;
            padding: 2px 8px; border-radius: 6px;
            font-variant-numeric: tabular-nums;
            transition: background-color 0.15s;
        }
        .log-table .account-link:hover { background: var(--mac-fill); color: var(--mac-ink); }
        .account-link i { font-size: 0.7rem; color: var(--mac-ink-3); }

        /* === Кнопки строки === */
        .action-buttons { display: flex; gap: 4px; }
        .log-table .action-btn {
            width: 32px; height: 32px;
            display: inline-flex; align-items: center; justify-content: center;
            border-radius: 8px; border: 1px solid var(--mac-sep-2);
            background: transparent; color: var(--mac-ink-2);
            font-size: 0.8rem; text-decoration: none;
            transition: background-color 0.15s, border-color 0.15s, color 0.15s;
        }
        .log-table .action-btn:hover { border-color: var(--mac-accent-line); color: var(--mac-accent); background: var(--mac-accent-soft); }

        /* === IP === */
        .ip-badge { font-size: 0.78rem; color: var(--mac-ink-2); font-family: var(--font-family-mono, monospace); }

        /* === Страницы === */
        .pagination-wrapper {
            padding: 12px 18px;
            border-top: 1px solid var(--mac-sep);
            display: flex; justify-content: space-between; align-items: center;
            flex-wrap: wrap; gap: 10px;
        }

        /* === Сотрудники === */
        .user-stats-bar { display: flex; gap: 8px; flex-wrap: wrap; }
        .user-stats-bar .user-stat-chip {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 5px 12px; background: var(--mac-fill-2);
            border-radius: 999px; color: var(--mac-ink);
            font-size: 0.8125rem; cursor: pointer; transition: background-color 0.15s;
        }
        .user-stats-bar .user-stat-chip:hover { background: var(--mac-fill); color: var(--mac-ink); }
        .user-stats-bar .user-stat-chip.active-chip { background: var(--mac-accent); color: var(--mac-accent-ink); }
        .user-stat-chip i { font-size: 0.7rem; color: var(--mac-ink-2); }
        .user-stat-chip.active-chip i { color: inherit; }
        .user-stat-chip .chip-count {
            background: var(--mac-fill); padding: 0 8px;
            border-radius: 10px; font-weight: 600; font-size: 0.75rem;
            font-variant-numeric: tabular-nums;
        }
        .user-stat-chip.active-chip .chip-count { background: transparent; box-shadow: inset 0 0 0 1px currentColor; }

        /* === Прокрутка таблицы === */
        .al-table-wrap { max-height: 65vh; overflow-y: auto; }

        .value-tooltip { cursor: help; }

        /* === Сводка по типам изменений === */
        .al-bars .al-bar {
            display: flex; align-items: center; gap: 12px;
            margin-bottom: 4px; padding: 4px 8px; border-radius: 8px;
            color: var(--mac-ink); text-decoration: none;
        }
        .al-bars .al-bar:hover { background: var(--mac-fill-2); }
        .al-bars .al-bar.is-active { background: var(--mac-accent-soft); }
        .al-bar__name { flex: none; width: 150px; }
        .al-bar__track { flex: 1; min-width: 0; height: 14px; border-radius: 4px; background: var(--mac-fill-2); overflow: hidden; }
        .al-bar__fill { height: 100%; border-radius: 4px; background: var(--mac-ink-3); }
        /* В тёмной теме --mac-ink-3 светлее листа настолько, что серая полоса
           читается как светлая плитка (замер: L 0,57). Берём нейтральный цвет точек статусов. */
        [data-bs-theme="dark"] .al-bar__fill { background: var(--st-gray); }
        .al-bar__fill[data-tone="accent"] { background: var(--mac-accent); }
        .al-bar__fill[data-tone="danger"] { background: var(--mac-danger); }
        .al-bar__num { flex: none; width: 60px; text-align: right; font-weight: 600; font-size: 0.8125rem; font-variant-numeric: tabular-nums; }
        /* Строка сводки — ссылка-фильтр. Под палец ей нужны 44px высоты
           (замер на 375px: было 26, после перевода в новый вид 31). */
        @media (pointer: coarse) {
            .al-bars .al-bar { min-height: 44px; }
        }

        /* === Окно подробностей (само окно оформляет раздел 9 core-mac.css) === */
        .detail-modal .detail-row {
            display: flex; gap: 12px; margin-bottom: 8px;
            padding: 10px 12px; background: var(--mac-fill-2); border-radius: 10px;
        }
        .detail-modal .detail-label { font-size: 0.75rem; font-weight: 600; color: var(--mac-ink-2); min-width: 120px; }
        .detail-modal .detail-value { font-size: 0.875rem; color: var(--mac-ink); word-break: break-all; white-space: pre-wrap; flex: 1; }
        .detail-modal .value-block { white-space: pre-wrap; max-height: 200px; overflow-y: auto; }

        /* === Автообновление === */
        .auto-refresh-indicator {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 3px 10px; border-radius: 999px;
            font-size: 0.75rem; font-weight: 500;
            background: var(--mac-fill-2); color: var(--mac-ink-2);
        }
        .auto-refresh-indicator.active { background: var(--mac-accent-soft); color: var(--mac-ink); box-shadow: inset 0 0 0 1px var(--mac-accent-line); }
        .pulse-dot {
            width: 7px; height: 7px; border-radius: 50%;
            background: var(--mac-accent); animation: pulse 2s infinite;
        }
        @keyframes pulse {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.3; }
        }
        @media (prefers-reduced-motion: reduce) {
            .pulse-dot { animation: none; }
        }

        /* === Мобильная адаптация === */
        @media (max-width: 768px) {
            .filters-card { padding: 14px; }
            .log-table td, .log-table thead th { padding: 8px 10px; font-size: 0.8rem; }
            .al-stats { grid-template-columns: repeat(2, 1fr); }
            .action-buttons { flex-direction: column; }
            /* Широкая таблица логов скроллится по горизонтали внутри контейнера */
            .al-table-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; }
            .log-table { min-width: 760px; }
            .al-bar__name { width: 120px; }
        }

        @media (max-width: 480px) {
            .al-stats { grid-template-columns: 1fr; }
        }

        /* === Телефон: записи журнала — карточки, а не таблица ===
           Раньше таблица в 760px листалась вбок внутри окна высотой 65% экрана:
           две прокрутки одна в другой, а «Было/Стало» и кнопки действий уезжали
           за край. Теперь каждая запись — карточка: дата и номер сверху,
           сотрудник, аккаунт и тип действия, затем «Было/Стало» во всю ширину и
           кнопки действий крупно внизу. Разметка та же, меняется только вид.
           Нажатие на карточку, как и на строку, открывает подробности. */
        @media (max-width: 767.98px) {
            .al-table-wrap { max-height: none; overflow: visible; }
            .log-table { min-width: 0; display: block; }
            .log-table thead { display: none; }
            .log-table tbody { display: block; }
            .log-table tbody tr {
                display: grid;
                grid-template-columns: minmax(0, 1fr) auto;
                grid-template-areas:
                    "date   id"
                    "user   user"
                    "acc    action"
                    "old    old"
                    "new    new"
                    "ip     actions";
                gap: 8px 12px;
                align-items: center;
                padding: 14px 16px;
            }
            .log-table td { display: block; padding: 0 !important; font-size: 0.875rem; min-width: 0; }
            .log-table .log-td-id { grid-area: id; text-align: right; }
            .log-table .log-td-date { grid-area: date; }
            .log-table .log-td-date > div { display: inline; margin-right: 6px; }
            .log-table .log-td-user { grid-area: user; }
            .log-table .log-td-acc { grid-area: acc; }
            .log-table .log-td-action { grid-area: action; justify-self: end; }
            .log-table .log-td-old { grid-area: old; }
            .log-table .log-td-new { grid-area: new; }
            .log-table .log-td-ip { grid-area: ip; }
            .log-table .log-td-actions { grid-area: actions; justify-self: end; }
            .log-table .value-cell::before {
                content: attr(data-label) ": ";
                color: var(--mac-ink-2);
                font-size: 0.78rem;
                margin-right: 4px;
            }
            .log-table .value-cell span { white-space: normal; overflow-wrap: anywhere; }
            .log-table .user-badge { max-width: 100%; overflow-wrap: anywhere; white-space: normal; }
            .action-buttons { flex-direction: row; }
            .chip-count, .records-range { white-space: nowrap; }
            .user-stat-chip { overflow-wrap: anywhere; }
            .al-stats { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; }
            .al-stats .al-stat { padding: 12px 8px; }
            .al-stats .al-stat__num { font-size: 1.35rem; }
            .al-stats .al-stat__label { font-size: 0.68rem; }
        }

        /* Планшет и телефон боком (768–991px): колонка «Найти / Сбросить»
           шириной col-md-1 (~60px) не вмещала две кнопки, и «Сбросить» вылезал
           за край страницы (7px до правок; с кнопками 44px под палец — 23px).
           Даём колонке ширину по содержимому — в строке фильтров на это есть
           место (занято 11 из 12 долей). На ≥992px правило не действует. */
        @media (min-width: 768px) and (max-width: 991.98px) {
            .filters-card form > .col-md-1 { flex: 0 0 auto; width: auto; }
        }

        /* Телефон: кнопки окна подробностей — сеткой 2×2, а не четыре узкие
           в ряд с текстом в три строки */
        @media (max-width: 575.98px) {
            #modalActions { display: grid !important; grid-template-columns: repeat(2, minmax(0, 1fr)); width: 100%; }
            #modalActions .btn { display: inline-flex; align-items: center; justify-content: center; white-space: normal; }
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
    <!-- Шапка — матовое стекло, как у главной (каркас: assets/css/solo-pages.css) -->
    <header class="solo-nav">
        <a class="solo-nav__brand" href="index.php" title="К таблице аккаунтов" aria-label="К таблице аккаунтов">
            <span class="solo-nav__mark"><?= SidebarModel::brandMarkSvg('alLogo') ?></span>
        </a>
        <div class="solo-nav__titles">
            <h1 class="solo-nav__title">Журнал действий</h1>
            <p class="solo-nav__sub">Полный аудит всех операций с аккаунтами</p>
        </div>
        <div class="solo-nav__actions">
            <button type="button" id="themeToggle" class="btn btn-sm" title="Тёмная тема" aria-pressed="false" aria-label="Переключить тему">
                <?= AnimatedIcons::html('theme') ?>
            </button>
            <button type="button" onclick="toggleAutoRefresh()" class="btn btn-sm" id="autoRefreshBtn" title="Автообновление каждые 30 сек" aria-pressed="false">
                <?= AnimatedIcons::html('refresh') ?> Авто
            </button>
            <form method="post" action="admin_logs.php" class="d-inline">
                <input type="hidden" name="export" value="csv">
                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf_token'] ?? '') ?>">
                <input type="hidden" name="date_from" value="<?= e($dateFrom) ?>">
                <input type="hidden" name="date_to" value="<?= e($dateTo) ?>">
                <input type="hidden" name="user" value="<?= e($filterUser) ?>">
                <input type="hidden" name="field" value="<?= e($filterField) ?>">
                <input type="hidden" name="account_id" value="<?= e($filterAccountId > 0 ? $filterAccountId : '') ?>">
                <input type="hidden" name="search" value="<?= e($filterSearch) ?>">
                <input type="hidden" name="period" value="<?= e($period) ?>">
                <button type="submit" class="btn btn-sm">
                    <?= AnimatedIcons::html('file-sheet') ?> CSV
                </button>
            </form>
            <a href="log.php" class="btn btn-sm">
                <?= AnimatedIcons::html('server') ?> Системные логи
            </a>
            <a href="export_logs.php" class="btn btn-sm">
                <?= AnimatedIcons::html('download') ?> Выгрузки
            </a>
            <a href="index.php" class="btn btn-sm">
                <?= AnimatedIcons::html('arrow-left') ?> Дашборд
            </a>
        </div>
    </header>

    <main class="solo-main solo-main--wide">

        <!-- Статистика -->
        <div class="al-stats">
            <div class="solo-sheet al-stat">
                <div class="al-stat__icon"><i class="fas fa-list-alt" aria-hidden="true"></i></div>
                <div class="al-stat__num"><?= number_format($totalCount) ?></div>
                <div class="al-stat__label">По фильтрам</div>
            </div>
            <div class="solo-sheet al-stat">
                <div class="al-stat__icon"><i class="fas fa-calendar-day" aria-hidden="true"></i></div>
                <div class="al-stat__num"><?= number_format($todayCount) ?></div>
                <div class="al-stat__label">Сегодня</div>
            </div>
            <div class="solo-sheet al-stat">
                <div class="al-stat__icon"><i class="fas fa-users" aria-hidden="true"></i></div>
                <div class="al-stat__num"><?= count($statsUsers) ?></div>
                <div class="al-stat__label">Сотрудников</div>
            </div>
            <div class="solo-sheet al-stat">
                <div class="al-stat__icon"><i class="fas fa-tags" aria-hidden="true"></i></div>
                <div class="al-stat__num"><?= count($statsFields) ?></div>
                <div class="al-stat__label">Типов действий</div>
            </div>
            <div class="solo-sheet al-stat">
                <div class="al-stat__icon"><i class="fas fa-copy" aria-hidden="true"></i></div>
                <div class="al-stat__num"><?= $totalPages ?></div>
                <div class="al-stat__label">Страниц</div>
            </div>
        </div>

        <!-- Быстрые периоды -->
        <div class="period-buttons">
            <a href="<?= e(buildUrl(['period' => 'today', 'page' => 1, 'date_from' => '', 'date_to' => ''])) ?>"
               class="period-btn <?= $period === 'today' ? 'active' : '' ?>">
                <i class="fas fa-calendar-day me-1"></i> Сегодня
            </a>
            <a href="<?= e(buildUrl(['period' => 'yesterday', 'page' => 1, 'date_from' => '', 'date_to' => ''])) ?>"
               class="period-btn <?= $period === 'yesterday' ? 'active' : '' ?>">
                Вчера
            </a>
            <a href="<?= e(buildUrl(['period' => '3days', 'page' => 1, 'date_from' => '', 'date_to' => ''])) ?>"
               class="period-btn <?= $period === '3days' ? 'active' : '' ?>">
                3 дня
            </a>
            <a href="<?= e(buildUrl(['period' => 'week', 'page' => 1, 'date_from' => '', 'date_to' => ''])) ?>"
               class="period-btn <?= $period === 'week' || $period === '' ? 'active' : '' ?>">
                Неделя
            </a>
            <a href="<?= e(buildUrl(['period' => 'month', 'page' => 1, 'date_from' => '', 'date_to' => ''])) ?>"
               class="period-btn <?= $period === 'month' ? 'active' : '' ?>">
                Месяц
            </a>
            <a href="<?= e(buildUrl(['period' => 'all', 'page' => 1, 'date_from' => '', 'date_to' => ''])) ?>"
               class="period-btn <?= $period === 'all' ? 'active' : '' ?>">
                Все время
            </a>
        </div>

        <!-- Активность по пользователям -->
        <?php if (!empty($statsUsers)): ?>
        <div class="solo-sheet filters-card">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <strong class="al-card-title">
                    <i class="fas fa-users me-1" aria-hidden="true"></i> Активность по сотрудникам
                </strong>
                <?php if (!empty($filterUser)): ?>
                    <a href="<?= e(buildUrl(['user' => '', 'page' => 1])) ?>" class="btn btn-sm btn-outline-danger">
                        <?= AnimatedIcons::html('x', 'me-1') ?> Сбросить фильтр
                    </a>
                <?php endif; ?>
            </div>
            <div class="user-stats-bar">
                <?php foreach ($statsUsers as $su): ?>
                    <a href="<?= e(buildUrl(['user' => $su['changed_by'], 'page' => 1])) ?>"
                       class="user-stat-chip text-decoration-none <?= $filterUser === $su['changed_by'] ? 'active-chip' : '' ?>">
                        <i class="fas fa-user" aria-hidden="true"></i>
                        <?= e($su['changed_by']) ?>
                        <span class="chip-count"><?= number_format($su['cnt']) ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Фильтры -->
        <div class="solo-sheet filters-card">
            <form method="get" class="row g-3 align-items-end">
                <div class="col-md-2 col-sm-6">
                    <label class="form-label">Дата от</label>
                    <input type="date" name="date_from" class="form-control" value="<?= e($dateFrom) ?>">
                </div>
                <div class="col-md-2 col-sm-6">
                    <label class="form-label">Дата до</label>
                    <input type="date" name="date_to" class="form-control" value="<?= e($dateTo) ?>">
                </div>
                <div class="col-md-2 col-sm-6">
                    <label class="form-label">Сотрудник</label>
                    <select name="user" class="form-select">
                        <option value="">Все</option>
                        <?php foreach ($allUsers as $u): ?>
                            <option value="<?= e($u) ?>" <?= $filterUser === $u ? 'selected' : '' ?>><?= e($u) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2 col-sm-6">
                    <label class="form-label">Тип действия</label>
                    <select name="field" class="form-select">
                        <option value="">Все поля</option>
                        <?php foreach ($allFields as $f): ?>
                            <option value="<?= e($f) ?>" <?= $filterField === $f ? 'selected' : '' ?>><?= e(fieldLabel($f)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-1 col-sm-6">
                    <label class="form-label">ID акк.</label>
                    <input type="number" inputmode="numeric" name="account_id" class="form-control"
                           placeholder="#" value="<?= $filterAccountId > 0 ? $filterAccountId : '' ?>">
                </div>
                <div class="col-md-2 col-sm-6">
                    <label class="form-label">Поиск</label>
                    <input type="text" enterkeyhint="search" autocapitalize="off" autocorrect="off" spellcheck="false" name="search" class="form-control"
                           placeholder="Поиск в значениях..." value="<?= e($filterSearch) ?>">
                </div>
                <div class="col-md-1 col-sm-12 d-flex gap-2">
                    <button type="submit" class="btn btn-primary w-100">
                        <?= AnimatedIcons::html('search') ?>
                    </button>
                    <a href="admin_logs.php" class="btn btn-outline-secondary" title="Сбросить фильтры">
                        <?= AnimatedIcons::html('x') ?>
                    </a>
                </div>
            </form>
        </div>

        <!-- Таблица логов -->
        <div class="solo-sheet logs-card">
            <div class="card-header-custom">
                <div class="d-flex align-items-center gap-3">
                    <div>
                        <strong>Записи</strong>
                        <span class="text-muted ms-2 records-range" style="font-size: 0.85rem;">
                            <?= number_format(min(($page - 1) * $perPage + 1, $totalCount)) ?>–<?= number_format(min($page * $perPage, $totalCount)) ?>
                            из <?= number_format($totalCount) ?>
                        </span>
                    </div>
                    <span class="auto-refresh-indicator inactive" id="autoRefreshStatus">
                        <span class="pulse-dot" style="display:none" id="pulseDot"></span>
                        <span id="autoRefreshText">Авто: выкл</span>
                    </span>
                </div>
                <div class="d-flex align-items-center gap-3">
                    <select onchange="location.href=this.value" class="form-select form-select-sm" style="width: auto;">
                        <?php foreach ([20, 50, 100, 200] as $pp): ?>
                            <option value="<?= e(buildUrl(['per_page' => $pp, 'page' => 1])) ?>"
                                    <?= $perPage === $pp ? 'selected' : '' ?>>
                                <?= $pp ?> / стр
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button type="button" onclick="location.reload()" class="btn btn-sm btn-outline-secondary" title="Обновить" aria-label="Обновить">
                        <?= AnimatedIcons::html('refresh') ?>
                    </button>
                </div>
            </div>

            <?php if (empty($logs)): ?>
                <div class="solo-empty">
                    <i class="fas fa-search fa-3x mb-3" aria-hidden="true"></i>
                    <h2 class="h5">Записи не найдены</h2>
                    <p>Попробуйте изменить фильтры или расширить диапазон дат</p>
                </div>
            <?php else: ?>
                <div class="al-table-wrap">
                    <table class="log-table">
                        <thead>
                            <tr>
                                <th style="width: 55px;">#</th>
                                <th>Дата / Время</th>
                                <th>Сотрудник</th>
                                <th>Аккаунт</th>
                                <th>Действие</th>
                                <th>Было</th>
                                <th>Стало</th>
                                <th>IP</th>
                                <th style="width: 120px;">Действия</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($logs as $idx => $log): ?>
                                <tr onclick="showDetail(<?= $idx ?>)" data-log-idx="<?= $idx ?>">
                                    <td class="text-muted log-td-id" style="font-size: 0.78rem;"><?= e($log['id']) ?></td>
                                    <td class="log-td-date" style="white-space: nowrap;">
                                        <div style="font-weight: 500;"><?= date('d.m.Y', strtotime($log['changed_at'])) ?></div>
                                        <div class="al-time"><?= date('H:i:s', strtotime($log['changed_at'])) ?></div>
                                    </td>
                                    <td class="log-td-user">
                                        <a href="<?= e(buildUrl(['user' => $log['changed_by'], 'page' => 1])) ?>"
                                           class="user-badge text-decoration-none" onclick="event.stopPropagation()">
                                            <span class="user-dot"></span>
                                            <?= e($log['changed_by']) ?>
                                        </a>
                                    </td>
                                    <td class="log-td-acc">
                                        <a href="view.php?id=<?= (int)$log['account_id'] ?>"
                                           class="account-link" onclick="event.stopPropagation()" title="Открыть аккаунт #<?= (int)$log['account_id'] ?>">
                                            #<?= e($log['account_id']) ?>
                                            <?= AnimatedIcons::html('external-link') ?>
                                        </a>
                                    </td>
                                    <td class="log-td-action">
                                        <span class="field-badge" data-tone="<?= e(actionTone($log['field_name'])) ?>">
                                            <i class="fas <?= e(fieldIcon($log['field_name'])) ?>"></i>
                                            <?= e(fieldLabel($log['field_name'])) ?>
                                        </span>
                                    </td>
                                    <td class="value-cell log-td-old" data-label="Было">
                                        <?php if (!empty($log['old_value'])): ?>
                                            <span class="value-old value-tooltip" title="<?= e($log['old_value']) ?>">
                                                <?= e(mb_strimwidth($log['old_value'], 0, 40, '...')) ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="text-muted" style="font-size: 0.8rem;">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="value-cell log-td-new" data-label="Стало">
                                        <?php if (!empty($log['new_value'])): ?>
                                            <span class="value-new value-tooltip" title="<?= e($log['new_value']) ?>">
                                                <?= e(mb_strimwidth($log['new_value'], 0, 40, '...')) ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="text-muted" style="font-size: 0.8rem;">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="log-td-ip">
                                        <?php if (!empty($log['ip_address'])): ?>
                                            <span class="ip-badge"><?= e($log['ip_address']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="log-td-actions" onclick="event.stopPropagation()">
                                        <div class="action-buttons">
                                            <a href="view.php?id=<?= (int)$log['account_id'] ?>"
                                               class="action-btn view-btn" title="Открыть аккаунт">
                                                <?= AnimatedIcons::html('eye') ?>
                                            </a>
                                            <a href="history.php?id=<?= (int)$log['account_id'] ?>"
                                               class="action-btn history-btn" title="История аккаунта">
                                                <?= AnimatedIcons::html('history') ?>
                                            </a>
                                            <a href="<?= e(buildUrl(['account_id' => $log['account_id'], 'page' => 1])) ?>"
                                               class="action-btn filter-btn" title="Все действия с этим аккаунтом">
                                                <?= AnimatedIcons::html('funnel') ?>
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Пагинация -->
                <?php if ($totalPages > 1): ?>
                <div class="pagination-wrapper">
                    <div class="text-muted" style="font-size: 0.85rem;">
                        Страница <?= $page ?> из <?= $totalPages ?>
                    </div>
                    <nav>
                        <ul class="pagination mb-0">
                            <?php if ($page > 1): ?>
                                <li class="page-item">
                                    <a class="page-link" href="<?= e(buildUrl(['page' => 1])) ?>"><i class="fas fa-angle-double-left"></i></a>
                                </li>
                                <li class="page-item">
                                    <a class="page-link" href="<?= e(buildUrl(['page' => $page - 1])) ?>"><i class="fas fa-angle-left"></i></a>
                                </li>
                            <?php endif; ?>

                            <?php
                            $startPage = max(1, $page - 3);
                            $endPage = min($totalPages, $page + 3);
                            for ($i = $startPage; $i <= $endPage; $i++):
                            ?>
                                <li class="page-item <?= $i === $page ? 'active' : '' ?>">
                                    <a class="page-link" href="<?= e(buildUrl(['page' => $i])) ?>"><?= $i ?></a>
                                </li>
                            <?php endfor; ?>

                            <?php if ($page < $totalPages): ?>
                                <li class="page-item">
                                    <a class="page-link" href="<?= e(buildUrl(['page' => $page + 1])) ?>"><i class="fas fa-angle-right"></i></a>
                                </li>
                                <li class="page-item">
                                    <a class="page-link" href="<?= e(buildUrl(['page' => $totalPages])) ?>"><i class="fas fa-angle-double-right"></i></a>
                                </li>
                            <?php endif; ?>
                        </ul>
                    </nav>
                </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>

        <!-- Статистика по типам действий -->
        <?php if (!empty($statsFields)): ?>
        <div class="solo-sheet filters-card mt-3">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <strong class="al-card-title">
                    <i class="fas fa-chart-bar me-1" aria-hidden="true"></i> Статистика по типам изменений
                </strong>
                <?php if (!empty($filterField)): ?>
                    <a href="<?= e(buildUrl(['field' => '', 'page' => 1])) ?>" class="btn btn-sm btn-outline-danger">
                        <?= AnimatedIcons::html('x', 'me-1') ?> Сбросить
                    </a>
                <?php endif; ?>
            </div>
            <div class="al-bars">
                <?php
                $maxFieldCount = max(array_column($statsFields, 'cnt'));
                foreach ($statsFields as $sf):
                    $percent = $maxFieldCount > 0 ? ($sf['cnt'] / $maxFieldCount * 100) : 0;
                    $isActive = $filterField === $sf['field_name'];
                    $tone = actionTone($sf['field_name']);
                ?>
                <a href="<?= e(buildUrl(['field' => $sf['field_name'], 'page' => 1])) ?>"
                   class="al-bar<?= $isActive ? ' is-active' : '' ?>">
                    <div class="al-bar__name">
                        <span class="field-badge" data-tone="<?= e($tone) ?>">
                            <i class="fas <?= e(fieldIcon($sf['field_name'])) ?>"></i>
                            <?= e(fieldLabel($sf['field_name'])) ?>
                        </span>
                    </div>
                    <div class="al-bar__track">
                        <div class="al-bar__fill" data-tone="<?= e($tone) ?>" style="width: <?= number_format($percent, 2, '.', '') ?>%"></div>
                    </div>
                    <div class="al-bar__num">
                        <?= number_format($sf['cnt']) ?>
                    </div>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

    </main>

    <!-- Модальное окно деталей записи -->
    <div class="modal fade detail-modal" id="detailModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">
                        <i class="fas fa-info-circle me-2" aria-hidden="true"></i>
                        <span id="modalTitle">Детали записи</span>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Закрыть"></button>
                </div>
                <div class="modal-body" id="modalBody"></div>
                <div class="modal-footer">
                    <div id="modalActions" class="d-flex gap-2"></div>
                </div>
            </div>
        </div>
    </div>

    <script src="assets/vendor/bootstrap/bootstrap.bundle.min.js?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>"></script>
    <script>
        // Данные логов для модального окна
        const logsData = <?= json_encode(array_values($logs), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;

        const fieldLabels = <?= json_encode([
            'status' => 'Статус', 'email' => 'Email', 'email_password' => 'Пароль почты',
            'password' => 'Пароль', 'login' => 'Логин', 'cookies' => 'Cookies',
            'first_cookie' => 'First Cookie', 'token' => 'Токен', 'two_fa' => '2FA',
            'notes' => 'Заметки', 'description' => 'Описание', 'proxy' => 'Прокси',
            'user_agent' => 'User Agent', 'id_soc_account' => 'ID соц. аккаунта', 'api_key' => 'API ключ',
            'name' => 'Имя', 'phone' => 'Телефон',
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;

        function esc(str) {
            if (!str) return '';
            const div = document.createElement('div');
            div.textContent = str;
            return div.innerHTML;
        }

        function getFieldLabel(field) {
            return fieldLabels[field.toLowerCase()] || field;
        }

        function formatDate(dateStr) {
            const d = new Date(dateStr);
            return d.toLocaleDateString('ru-RU') + ' ' + d.toLocaleTimeString('ru-RU');
        }

        // Значки кнопок окна подробностей: разметку отдаёт PHP (includes/AnimatedIcons.php),
        // чтобы JS не держал своей копии SVG
        const MODAL_ICONS = <?= json_encode(array(
            'eye' => AnimatedIcons::html('eye', 'me-1'),
            'history' => AnimatedIcons::html('history', 'me-1'),
            'funnel' => AnimatedIcons::html('funnel', 'me-1'),
        ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;

        // Модальное окно деталей
        function showDetail(idx) {
            const log = logsData[idx];
            if (!log) return;

            document.getElementById('modalTitle').textContent =
                'Запись #' + log.id + ' — Аккаунт #' + log.account_id;

            let body = '';

            body += '<div class="detail-row"><div class="detail-label">ID записи</div><div class="detail-value">' + esc(String(log.id)) + '</div></div>';
            body += '<div class="detail-row"><div class="detail-label">Дата/Время</div><div class="detail-value">' + formatDate(log.changed_at) + '</div></div>';
            body += '<div class="detail-row"><div class="detail-label">Сотрудник</div><div class="detail-value"><strong>' + esc(log.changed_by) + '</strong></div></div>';
            body += '<div class="detail-row"><div class="detail-label">Аккаунт</div><div class="detail-value"><a href="view.php?id=' + log.account_id + '" class="fw-bold">#' + esc(String(log.account_id)) + ' — открыть аккаунт</a></div></div>';
            body += '<div class="detail-row"><div class="detail-label">Поле</div><div class="detail-value"><strong>' + esc(getFieldLabel(log.field_name)) + '</strong> <small class="text-muted">(' + esc(log.field_name) + ')</small></div></div>';

            if (log.ip_address) {
                body += '<div class="detail-row"><div class="detail-label">IP-адрес</div><div class="detail-value"><code>' + esc(log.ip_address) + '</code></div></div>';
            }

            body += '<hr class="my-3">';
            body += '<div class="row g-3">';

            body += '<div class="col-md-6">';
            body += '<div class="solo-old value-block"><span class="solo-old__label">Было</span>' + (log.old_value ? esc(log.old_value) : '(пусто)') + '</div>';
            body += '</div>';

            body += '<div class="col-md-6">';
            body += '<div class="solo-new value-block"><span class="solo-new__label">Стало</span>' + (log.new_value ? esc(log.new_value) : '(пусто)') + '</div>';
            body += '</div>';

            body += '</div>';

            document.getElementById('modalBody').innerHTML = body;

            // Кнопки действий. Значки с движением — та же разметка, что у
            // AnimatedIcons::html() в строках таблицы (MODAL_ICONS собирает PHP)
            let actions = '';
            actions += '<a href="view.php?id=' + log.account_id + '" class="btn btn-primary btn-sm">' + MODAL_ICONS['eye'] + ' Открыть аккаунт</a>';
            actions += '<a href="history.php?id=' + log.account_id + '" class="btn btn-outline-secondary btn-sm">' + MODAL_ICONS['history'] + ' Вся история аккаунта</a>';
            actions += '<a href="' + buildFilterUrl(log.account_id) + '" class="btn btn-outline-secondary btn-sm">' + MODAL_ICONS['funnel'] + ' Все действия с этим аккаунтом</a>';
            actions += '<button type="button" class="btn btn-outline-secondary btn-sm ms-auto" data-bs-dismiss="modal">Закрыть</button>';

            document.getElementById('modalActions').innerHTML = actions;

            new bootstrap.Modal(document.getElementById('detailModal')).show();
        }

        function buildFilterUrl(accountId) {
            const url = new URL(window.location.href);
            url.searchParams.set('account_id', accountId);
            url.searchParams.set('page', '1');
            return url.toString();
        }

        // Тултипы
        document.querySelectorAll('.value-tooltip').forEach(el => {
            new bootstrap.Tooltip(el, { placement: 'top', trigger: 'hover' });
        });

        // Автообновление
        let autoRefreshInterval = null;

        /**
         * Автообновление журнала НА МЕСТЕ, без перезагрузки страницы.
         *
         * Раньше раз в 30 секунд вызывался location.reload(): страница мигала,
         * прокрутка на телефоне улетала наверх, открытая карточка записи и
         * набранный в фильтре текст пропадали. Теперь тот же адрес
         * запрашивается фоном, и в документе заменяются только данные: числа в
         * карточках статистики, строки журнала, счётчик «1–50 из N», пагинация,
         * список сотрудников и массив logsData, из которого окно подробностей
         * берёт запись. Фильтры, прокрутка и фокус не трогаются.
         *
         * Пропускаем такт, если вкладка скрыта, открыто окно подробностей или
         * человек что-то вводит в поле — обновим в следующий раз.
         * Ошибка сети не ломает страницу: остаются прежние данные.
         */
        let refreshInFlight = false;
        async function refreshLogsInPlace() {
            if (refreshInFlight || document.hidden) return;
            if (document.querySelector('.modal.show')) return;
            const ae = document.activeElement;
            if (ae && /^(INPUT|SELECT|TEXTAREA)$/.test(ae.tagName)) return;
            refreshInFlight = true;
            try {
                const res = await fetch(location.href, { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } });
                if (!res.ok) return;
                const html = await res.text();
                const doc = new DOMParser().parseFromString(html, 'text/html');

                // Данные для окна подробностей — тот же JSON, что печатает сервер
                const m = html.match(/const logsData = (\[[\s\S]*?\]);\n/);
                if (!m) return;
                const fresh = JSON.parse(m[1]);

                const swap = (sel) => {
                    const cur = document.querySelector(sel), next = doc.querySelector(sel);
                    if (cur && next && cur.innerHTML !== next.innerHTML) cur.innerHTML = next.innerHTML;
                };
                // Числа статистики — только текст, карточки не пересоздаются
                const curNums = document.querySelectorAll('.al-stats .al-stat__num');
                doc.querySelectorAll('.al-stats .al-stat__num').forEach((n, i) => {
                    if (curNums[i] && curNums[i].textContent !== n.textContent) curNums[i].textContent = n.textContent;
                });
                // Новые записи приходят СВЕРХУ списка и подталкивали бы вниз ту
                // запись, которую человек сейчас читает. Запоминаем первую видимую
                // строку и её положение на экране, а после замены возвращаем её
                // ровно туда же. Встроенное «якорение прокрутки» браузера тут не
                // спасает: innerHTML пересоздаёт строки, и якорь исчезает.
                const rowKey = tr => (tr.querySelector('.log-td-id') || {}).textContent;
                let anchor = null;
                for (const tr of document.querySelectorAll('.log-table tbody tr')) {
                    const top = tr.getBoundingClientRect().top;
                    if (top >= 0) { anchor = { key: rowKey(tr), top }; break; }
                }
                swap('.log-table tbody');
                if (anchor && window.scrollY > 0) {
                    const same = [...document.querySelectorAll('.log-table tbody tr')].find(tr => rowKey(tr) === anchor.key);
                    if (same) {
                        const delta = same.getBoundingClientRect().top - anchor.top;
                        if (delta) window.scrollTo({ top: window.scrollY + delta, behavior: 'instant' });
                    }
                }
                swap('.records-range');
                swap('.pagination-wrapper');
                swap('.user-stats-bar');

                logsData.length = 0;
                fresh.forEach(x => logsData.push(x));

                document.querySelectorAll('.log-table .value-tooltip').forEach(el => {
                    if (!bootstrap.Tooltip.getInstance(el)) new bootstrap.Tooltip(el, { placement: 'top', trigger: 'hover' });
                });
            } catch (e) {
                // Сеть/сервер недоступны — оставляем то, что уже на экране
            } finally {
                refreshInFlight = false;
            }
        }
        function toggleAutoRefresh() {
            const btn = document.getElementById('autoRefreshBtn');
            const status = document.getElementById('autoRefreshStatus');
            const pulse = document.getElementById('pulseDot');
            const text = document.getElementById('autoRefreshText');

            if (autoRefreshInterval) {
                clearInterval(autoRefreshInterval);
                autoRefreshInterval = null;
                btn.classList.remove('is-on');
                btn.setAttribute('aria-pressed', 'false');
                status.className = 'auto-refresh-indicator inactive';
                pulse.style.display = 'none';
                text.textContent = 'Авто: выкл';
            } else {
                autoRefreshInterval = setInterval(refreshLogsInPlace, 30000);
                btn.classList.add('is-on');
                btn.setAttribute('aria-pressed', 'true');
                status.className = 'auto-refresh-indicator active';
                pulse.style.display = 'block';
                text.textContent = 'Обновление каждые 30 сек';
            }
        }

        // Горячие клавиши
        document.addEventListener('keydown', function(e) {
            if (e.target.tagName === 'INPUT' || e.target.tagName === 'SELECT' || e.target.tagName === 'TEXTAREA') return;

            const currentPage = <?= $page ?>;
            const totalPages = <?= $totalPages ?>;

            if (e.key === 'ArrowLeft' && currentPage > 1) {
                location.href = '<?= buildUrl(['page' => max(1, $page - 1)]) ?>';
            }
            if (e.key === 'ArrowRight' && currentPage < totalPages) {
                location.href = '<?= buildUrl(['page' => min($totalPages, $page + 1)]) ?>';
            }
            if (e.key === 'r' && !e.ctrlKey && !e.metaKey) {
                location.reload();
            }
        });
    </script>
    <script src="assets/js/mobile-touch.js?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" defer></script>
    <script src="assets/js/theme-toggle.js?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" defer></script>
</body>
</html>
