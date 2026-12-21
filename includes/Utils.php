<?php
/**
 * Вспомогательные функции общего назначения
 */

/**
 * Подготовка SQL-запроса с параметрами
 * 
 * @param mysqli $db Соединение с БД
 * @param string $sql SQL-запрос
 * @param array $params Параметры для bind
 * @return mysqli_stmt
 */
if (!function_exists('qprep')) {
function qprep(mysqli $db, string $sql, array $params = []): mysqli_stmt {
    $stmt = $db->prepare($sql);
    if (!$stmt) { 
        http_response_code(500); 
        exit('SQL prepare error: ' . $db->error); 
    }
    
    if ($params) {
        $types = '';
        foreach ($params as $p) {
            $types .= is_int($p) ? 'i' : (is_float($p) ? 'd' : 's');
        }
        $stmt->bind_param($types, ...$params);
    }
    
    return $stmt;
}
}

/**
 * Безопасная HTML-экранизация
 * 
 * @param mixed $value Значение для экранирования
 * @return string
 */
if (!function_exists('e')) {
function e($value): string { 
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); 
}
}

/**
 * Ключ видимости один и тот же у карточки, её кнопки и флажка настроек.
 * Раньше «Новые» и «Готовы» становились status:_, а «a-b» и «a_b» — status:a_b.
 * Старые ключи без подчёркивания однозначны. У остальных сохраняем всё имя
 * в base64url с префиксом, которого не могло быть в старом ключе.
 */
if (!function_exists('status_card_key')) {
function status_card_key(string $name): string {
    if ($name === '') return 'empty_status';
    if (preg_match('/^[a-z0-9]+$/iD', $name)) return 'status:' . $name;
    return 'status:~' . rtrim(strtr(base64_encode($name), '+/', '-_'), '=');
}
}

/**
 * Счётчик для показа по-русски: 147137 → «147 137» (разряды — неразрывным
 * пробелом U+00A0, как toLocaleString('ru-RU') в браузере).
 *
 * Не number_format(): тот ставит запятую, а по-русски «4,693» читается как
 * дробь. JS-двойники с тем же правилом — formatCount() в status-filter.js,
 * countLabel() в status-picker.js и formatCount() в sidebar.js: числа,
 * нарисованные сервером, они переписывают после каждого обновления таблицы,
 * и разойтись им нельзя (стережёт tests/test_format_count.php и .cjs-тесты).
 *
 * @param mixed $n число или числовая строка
 * @return string отрицательное, нечисловое и null — «0»; дробное — без дробной части
 */
if (!function_exists('format_count')) {
function format_count($n): string {
    $v = is_numeric($n) ? (int)floor((float)$n) : 0;
    if ($v < 0) {
        $v = 0;
    }
    return number_format($v, 0, '', "\u{00A0}");
}
}

/**
 * Получение GET-параметра с дефолтным значением.
 *
 * Всегда возвращает СТРОКУ. Если параметр пришёл массивом
 * (`?status[]=A&status[]=B` → `$_GET['status']` — массив), возвращается
 * $default, а не «первый элемент».
 *
 * Почему именно $default, а не первый элемент:
 *   - раньше здесь было `trim((string)$_GET[$key])`, и приведение массива к
 *     строке давало `Notice: Array to string conversion` (на 8.x — Warning)
 *     плюс бессмысленное значение "Array". На проде error_reporting=E_ALL,
 *     поэтому фронт, который канонически шлёт статусы как `status[]`
 *     (assets/js/filters-modern.js), засорял php_errors.log на каждом заходе
 *     с фильтром по статусу;
 *   - у всех вызывающих get_param() параметров значение одиночное
 *     (sort, dir, page, q, id, format...). Массив там — ошибка клиента или
 *     попытка что-то подсунуть; молча «понимать» её, беря первый элемент,
 *     значит прятать баг;
 *   - ровно такую же семантику давно реализует export_param() в export.php —
 *     держим одно правило на проект.
 *
 * Для честно многозначных параметров есть get_param_array().
 *
 * @param string $key Ключ параметра
 * @param string $default Значение по умолчанию (отдаётся, если ключа нет или
 *                        значение не скалярное)
 * @return string
 */
if (!function_exists('get_param')) {
function get_param(string $key, string $default = ''): string { 
    if (!isset($_GET[$key]) || !is_scalar($_GET[$key])) {
        return $default;
    }
    return trim((string)$_GET[$key]); 
}
}

/**
 * Получение многозначного GET-параметра списком строк.
 *
 * Понимает обе формы, в которых статусы реально приходят от фронта и из
 * сохранённых фильтров:
 *   - `?status[]=A&status[]=B` → ['A', 'B'];
 *   - `?status=A,B`            → ['A', 'B'] (историческая форма, её же
 *                                строят старые сохранённые ссылки).
 *
 * Значения тримятся, пустые отбрасываются, ключи перенумеровываются с нуля.
 * Не-скалярные элементы (вложенные массивы из `?status[][]=x`) отбрасываются —
 * иначе trim() на массиве снова дал бы Notice.
 *
 * @param string $key Ключ параметра
 * @return array Список непустых строк; пустой массив, если параметра нет
 */
if (!function_exists('get_param_array')) {
function get_param_array(string $key): array {
    if (!isset($_GET[$key])) {
        return [];
    }

    $raw = $_GET[$key];
    if (!is_array($raw)) {
        if (!is_scalar($raw)) {
            return [];
        }
        $raw = explode(',', (string)$raw);
    }

    $out = [];
    foreach ($raw as $value) {
        if (!is_scalar($value)) {
            continue;
        }
        $value = trim((string)$value);
        if ($value !== '') {
            $out[] = $value;
        }
    }

    return $out;
}
}

/**
 * Подпись на кнопке списка статусов в фильтре.
 *
 * Выбран один статус — показываем его имя: переходя со статуса на статус,
 * человек сразу видит, где он. Два и больше — «Выбрано: N».
 * Та же логика в браузере — labelFor() в assets/js/modules/status-filter.js;
 * совпадение стерегут tests/test_status_filter_markup.php и
 * tests/status-filter.test.cjs (одинаковые наборы случаев).
 *
 * @param array $statuses       выбранные статусы (как из get_param_array('status'))
 * @param bool  $emptySelected  отмечен ли «Пустой статус» (empty_status=1)
 * @return string подпись без экранирования — выводить через e()
 */
if (!function_exists('status_filter_label')) {
function status_filter_label(array $statuses, bool $emptySelected): string {
    $names = array();
    foreach ($statuses as $status) {
        if (is_string($status) && $status !== '' && !in_array($status, $names, true)) {
            $names[] = $status;
        }
    }
    $count = count($names) + ($emptySelected ? 1 : 0);
    if ($count === 0) {
        return 'Все статусы';
    }
    if ($count === 1) {
        return count($names) === 1 ? $names[0] : 'Пустой статус';
    }
    return 'Выбрано: ' . $count;
}
}

/**
 * Данные для поля статуса «выбери или впиши свой» (assets/js/modules/status-picker.js):
 * список статусов таблицы и сколько в каждом аккаунтов — те же числа (вся
 * таблица, без фильтра), что в списке фильтра статусов.
 *
 * Поле стоит в окнах «Изменить статус», «Массовый перенос» и в обеих группах
 * окна проверки; данные считаются один раз и уходят в атрибуты
 * data-statuses / data-status-counts каждого поля (на клиенте их читает
 * DashboardStatusPicker.readData()). Пустой статус в список не входит: это
 * не статус, а его отсутствие, и переносить «в пустой» поле не умеет.
 *
 * @param array $statuses статусы таблицы, как их отдаёт DashboardController
 * @param array $byStatus статус => число аккаунтов (getStatistics()['byStatus'])
 * @return array{statuses: string, counts: string} готовый JSON без
 *   экранирования — выводить через e(). Числа — объект даже для пустой
 *   таблицы: json_encode пустого массива дал бы «[]», а поле ждёт «{}».
 */
if (!function_exists('status_picker_json')) {
function status_picker_json(array $statuses, array $byStatus): array {
    $list = array();
    $counts = new stdClass();
    foreach ($statuses as $st) {
        $st = (string)$st;
        if ($st === '' || isset($counts->{$st})) continue;
        $list[] = $st;
        $counts->{$st} = isset($byStatus[$st]) ? (int)$byStatus[$st] : 0;
    }
    // Битый UTF-8 в одном имени без SUBSTITUTE обнулил бы весь список (json_encode → false)
    $flags = JSON_UNESCAPED_UNICODE | (defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0);
    $statusesJson = json_encode($list, $flags);
    $countsJson = json_encode($counts, $flags);
    return array(
        'statuses' => $statusesJson === false ? '[]' : $statusesJson,
        'counts'   => $countsJson === false ? '{}' : $countsJson,
    );
}
}

/**
 * Построение URL с изменением параметров
 * 
 * @param array $patch Параметры для изменения/добавления
 * @return string
 */
if (!function_exists('url_with')) {
function url_with(array $patch): string {
    $params = $_GET;
    
    foreach ($patch as $key => $value) {
        if ($value === null || $value === '') {
            unset($params[$key]);
        } else {
            $params[$key] = (string)$value;
        }
    }
    
    $basePath = strtok($_SERVER['REQUEST_URI'], '?');
    
    if (empty($params)) {
        return $basePath;
    }
    
    return $basePath . '?' . http_build_query($params);
}
}

/**
 * Генерация ссылки для сортировки колонки
 * 
 * @param string $col Колонка для сортировки
 * @return string URL для сортировки
 */
if (!function_exists('sort_link')) {
function sort_link(string $col): string { 
    $current = get_param('sort', 'id'); 
    $dir = strtolower(get_param('dir', 'asc')) === 'asc' ? 'asc' : 'desc'; 
    $nextDir = ($current === $col && $dir === 'asc') ? 'desc' : 'asc'; 
    return e(url_with(['sort' => $col, 'dir' => $nextDir])); 
}
}

/**
 * Разбор тела запроса как JSON. Чистая функция — тестируется без сети и сервера
 * (tests/test_error_http_codes.php).
 *
 * Кидает InvalidArgumentException, а не Exception: кривое тело запроса — это
 * ошибка клиента, и ErrorHandler превращает её в HTTP 400, а не в 500.
 *
 * @param string $raw     Сырое тело запроса
 * @param int    $maxSize Максимальный размер в байтах
 * @return array|null Декодированный массив; null для пустого тела и для
 *                    валидного JSON, который не является массивом
 * @throws InvalidArgumentException При превышении размера или битом JSON
 */
if (!function_exists('decode_json_body')) {
function decode_json_body(string $raw, int $maxSize = 1048576): ?array {
    if ($raw === '') {
        return null;
    }

    if (strlen($raw) > $maxSize) {
        require_once __DIR__ . '/Logger.php';
        Logger::warning('JSON input size exceeded', [
            'size' => strlen($raw),
            'max_size' => $maxSize
        ]);
        throw new InvalidArgumentException('Input size exceeds maximum allowed size');
    }

    $data = json_decode($raw, true);

    if (json_last_error() !== JSON_ERROR_NONE) {
        // Причину забираем ДО любого вызова Logger: внутри него json_encode
        // контекста сбрасывает json_last_error(), и в сообщение раньше улетало
        // бессмысленное «Invalid JSON format: No error».
        $reason = json_last_error_msg();

        require_once __DIR__ . '/Logger.php';
        Logger::warning('JSON decode error', ['error' => $reason]);

        throw new InvalidArgumentException('Invalid JSON format: ' . $reason);
    }

    return is_array($data) ? $data : null;
}
}

/**
 * Безопасное чтение JSON из php://input с ограничением размера
 *
 * @param int $maxSize Максимальный размер в байтах (по умолчанию 1MB)
 * @return array|null Декодированный JSON или null, если тела нет
 * @throws InvalidArgumentException При превышении размера или ошибке декодирования
 */
if (!function_exists('read_json_input')) {
function read_json_input(int $maxSize = 1048576): ?array {
    // Для GET запросов возвращаем null, так как php://input пустой
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'GET') {
        return null;
    }

    // Читаем на байт больше лимита, чтобы отличить «ровно лимит» от «больше лимита»
    $input = file_get_contents('php://input', false, null, 0, $maxSize + 1);
    if ($input === false) {
        return null;
    }

    return decode_json_body($input, $maxSize);
}
}

/**
 * Стрелка направления сортировки
 * 
 * @param string $currentSort Текущая колонка сортировки
 * @param string $dir Направление сортировки
 * @param string $thCol Колонка заголовка
 * @return string Символ стрелки или пустая строка
 */
if (!function_exists('dir_arrow')) {
function dir_arrow(string $currentSort, string $dir, string $thCol): string { 
    if ($currentSort !== $thCol) return ''; 
    return $dir === 'ASC' ? ' ▲' : ' ▼'; 
}
}

/**
 * JSON-ответ с корректными заголовками
 * 
 * @param array $data Данные для отправки
 * @param int $status HTTP-статус
 */
if (!function_exists('json_response')) {
function json_response(array $data, int $status = 200): void {
    // Долгая операция могла отпустить сессию (SessionManager::releaseLock) —
    // дописываем в неё отметку записи, пока заголовки ещё не ушли.
    if (class_exists('SessionManager') && method_exists('SessionManager', 'finishReleasedRequest')) {
        SessionManager::finishReleasedRequest();
    }

    // Используем ResponseHeaders если доступен
    if (class_exists('ResponseHeaders')) {
        ResponseHeaders::setJsonHeaders();
    } else {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');
    }
    
    if ($status !== 200) {
        http_response_code($status);
    }
    
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
}

/**
 * JSON-ответ об ошибке
 * 
 * @param string $message Сообщение об ошибке
 * @param int $status HTTP-статус
 */
if (!function_exists('json_error')) {
function json_error(string $message, int $status = 400): void {
    json_response(['success' => false, 'error' => $message], $status);
}
}

/**
 * JSON-ответ об успехе
 * 
 * @param array $data Дополнительные данные
 */
if (!function_exists('json_success')) {
function json_success(array $data = []): void {
    json_response(array_merge(['success' => true], $data));
}
}

