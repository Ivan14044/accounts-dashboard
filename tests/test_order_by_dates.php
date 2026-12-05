<?php
/**
 * Тест: сортировка таблицы по колонке даты не сравнивает дату с пустой строкой.
 *
 * Зачем: AccountsService::buildOrderBy() для «текстовых» колонок отправляет
 * пустые значения в конец выражением (`col` IS NULL OR `col` = ''). Для
 * TIMESTAMP/DATETIME/DATE MySQL 8 на `col` = '' отвечает «Incorrect TIMESTAMP
 * value: ''» ещё на prepare — и страница, отсортированная по «Создан» или
 * «Обновлено», падала с 500 целиком (index.php, refresh.php, выгрузка).
 * Воспроизведено на проде и на стенде 05.12.2026: ?sort=updated_at → 500,
 * ?sort=status → 200. На настоящем MySQL то же стережёт
 * tests/integration_order_by_dates_mysql.php.
 *
 * Запуск:  php tests/test_order_by_dates.php
 * Код выхода: 0 — прошло, 1 — есть падения.
 */

set_error_handler(static function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

require_once __DIR__ . '/../includes/AccountsService.php';

$failures = 0;
$passed   = 0;

function check(string $name, bool $ok, string $detail = ''): void {
    global $failures, $passed;
    if ($ok) {
        $passed++;
        echo "  ✓ $name\n";
    } else {
        $failures++;
        echo "  ✗ $name" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

/** Подставная ColumnMetadata: только то, что читает buildOrderBy(). */
class FakeColumnMetadata
{
    private $columns;
    public function __construct(array $columns) { $this->columns = $columns; }
    public function getColumnTitles() { return []; }
    public function getAllColumns() { return array_keys($this->columns); }
    public function getNumericColumns() {
        return array_keys(array_filter($this->columns, function ($c) {
            return (bool)preg_match('/(int|decimal|float|double|numeric)/', $c['type']);
        }));
    }
    public function getTextColumns() {
        return array_keys(array_filter($this->columns, function ($c) {
            return (bool)preg_match('/(char|text|varchar)/', $c['type']);
        }));
    }
    public function getColumn($name) { return $this->columns[$name] ?? null; }
}

$svc = (new ReflectionClass('AccountsService'))->newInstanceWithoutConstructor();
$prop = new ReflectionProperty('AccountsService', 'metadata');
$prop->setAccessible(true);
$prop->setValue($svc, new FakeColumnMetadata([
    'id'          => ['type' => 'int(11)', 'null' => 'NO'],
    'login'       => ['type' => 'varchar(255)', 'null' => 'YES'],
    'created_at'  => ['type' => 'timestamp', 'null' => 'YES'],
    'updated_at'  => ['type' => 'timestamp', 'null' => 'NO'],
    'deleted_at'  => ['type' => 'timestamp', 'null' => 'YES'],
    'birth_date'  => ['type' => 'date', 'null' => 'YES'],
    'seen_at'     => ['type' => 'datetime(3)', 'null' => 'YES'],
]));

echo "── даты не сравниваются с ''\n";
foreach (['created_at', 'updated_at', 'deleted_at', 'birth_date', 'seen_at'] as $col) {
    foreach (['ASC', 'DESC'] as $dir) {
        $sql = $svc->buildOrderBy($col, $dir);
        check("{$col} {$dir}: нет сравнения с ''", strpos($sql, "''") === false, $sql);
        check("{$col} {$dir}: сортировка по самой колонке и id", strpos($sql, "`{$col}` {$dir}") !== false
            && substr($sql, -strlen("`id` {$dir}")) === "`id` {$dir}", $sql);
    }
}

echo "── NOT NULL дата — голая колонка (может идти по индексу)\n";
check('updated_at DESC', $svc->buildOrderBy('updated_at', 'DESC') === '`updated_at` DESC, `id` DESC',
    $svc->buildOrderBy('updated_at', 'DESC'));
check('updated_at ASC', $svc->buildOrderBy('updated_at', 'ASC') === '`updated_at` ASC, `id` ASC',
    $svc->buildOrderBy('updated_at', 'ASC'));

echo "── пустые даты — там же, где пустые строки у текста\n";
check('created_at ASC: пустые в конце', $svc->buildOrderBy('created_at', 'ASC')
    === '(`created_at` IS NULL), `created_at` ASC, `id` ASC', $svc->buildOrderBy('created_at', 'ASC'));
check('created_at DESC: пустые в начале', $svc->buildOrderBy('created_at', 'DESC')
    === '(`created_at` IS NULL) DESC, `created_at` DESC, `id` DESC', $svc->buildOrderBy('created_at', 'DESC'));

echo "── остальное не изменилось\n";
check('текст по-прежнему уводит пустые строки в конец', $svc->buildOrderBy('login', 'ASC')
    === "(`login` IS NULL OR `login` = ''), `login` ASC, `id` ASC", $svc->buildOrderBy('login', 'ASC'));
check('id — простая сортировка', $svc->buildOrderBy('id', 'DESC') === '`id` DESC');
check('неизвестная колонка — по id', $svc->buildOrderBy('nope', 'ASC') === '`id` ASC');

echo "\n";
if ($failures > 0) {
    echo "ПРОВАЛ: $failures (пройдено $passed)\n";
    exit(1);
}
echo "OK: $passed проверок\n";
exit(0);
