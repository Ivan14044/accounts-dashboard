<?php
// Неудачное подключение должно вернуть ошибку для формы, а не исключение
// при закрытии уже закрытого соединения (PHP 8). Сеть и база не нужны.
if (!extension_loaded('mysqli') || DIRECTORY_SEPARATOR !== '/') {
    exit("SKIP: требуется mysqli с поддержкой Unix-сокетов\n");
}
require_once __DIR__ . '/../auth.php';

// Обычный файл не может быть каталогом с сокетом.
if (ini_set('mysqli.default_socket', __FILE__ . '/missing.sock') === false) {
    throw new RuntimeException('Не удалось подменить путь Unix-сокета');
}
$result = testDatabaseConnection([
    'host' => 'localhost',
    'user' => 'test',
    'database' => 'test',
]);
if ($result['success'] !== false || empty($result['error'])) {
    throw new RuntimeException('Форма входа не получила причину ошибки');
}
echo "OK: недоступная база — штатная ошибка входа\n";
