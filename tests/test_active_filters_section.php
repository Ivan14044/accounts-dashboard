<?php
/**
 * Тест: блок «Активные фильтры» без фильтров не занимает места, а счётчик
 * фильтров совпадает с чипами.
 *
 * Зачем (06.12.2026). Владелец: «если не выбраны активные фильтры, там много
 * пустого пространства». Разбор показал:
 *   - с 09.09.2026 блок стоял всегда (display: block) и держал высоту под
 *     чипы заранее — 121px пустоты на ширине от 768px;
 *   - строка объявлений об обновлении (#resultsFeedback) жила ВНУТРИ подписи
 *     блока: спрячь блок — пропадёт и «Не удалось обновить»;
 *   - фильтр «Только избранные» рисовал чип, но в счётчик не входил: сервер
 *     не ставил блоку has-filters, значок числа фильтров показывал 0.
 *
 * Запуск:  php tests/test_active_filters_section.php
 * Код выхода: 0 — прошло, 1 — есть падения.
 */

set_error_handler(static function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

$ROOT = dirname(__DIR__);
$failures = 0;
$passed = 0;

function check(string $name, bool $ok, string $detail = ''): void {
    global $failures, $passed;
    if ($ok) { $passed++; echo "  ✓ $name\n"; }
    else { $failures++; echo "  ✗ $name" . ($detail !== '' ? " — $detail" : '') . "\n"; }
}

function src(string $rel): string {
    global $ROOT;
    $p = $ROOT . '/' . $rel;
    return is_file($p) ? (string)file_get_contents($p) : '';
}

require_once $ROOT . '/includes/Utils.php';
require_once $ROOT . '/includes/RequestHandler.php';

$plugins = preg_replace('~/\*.*?\*/~s', '', src('assets/css/core-plugins.css'));
$filters = src('templates/partials/dashboard/filters.php');
$modern  = src('assets/js/filters-modern.js');
$refresh = src('assets/js/modules/dashboard-refresh.js');

echo "── Пустой блок спрятан\n";
check('по умолчанию блок не показывается (display: none), показывает класс has-filters',
    (bool)preg_match('~\.active-filters-section\s*\{[^}]*display\s*:\s*none~', $plugins)
    && (bool)preg_match('~\.active-filters-section\.has-filters\s*\{[^}]*display\s*:\s*block~', $plugins));
check('списку чипов не зарезервирована высота заранее (нет height: 48px)',
    preg_match('~\.active-filters-list\s*\{[^}]*(^|[;{\s])height\s*:~', $plugins) === 0);
check('нет заглушки «Все аккаунты» в пустом списке',
    strpos($plugins, ".active-filters-list:empty::before") === false);
check('показ/скрытие из скрипта идёт через setActiveFiltersShown (плавно)',
    strpos($modern, 'function setActiveFiltersShown(') !== false
    && preg_match('~sectionEl\.classList\.(add|remove)\(\'has-filters\'\)~', $modern) === 0);

echo "── Объявления об обновлении\n";
$sectionStart = strpos($filters, 'id="activeFiltersSection"');
$sectionEnd = strpos($filters, '<!-- Тело фильтров -->');
$section = ($sectionStart !== false && $sectionEnd !== false) ? substr($filters, $sectionStart, $sectionEnd - $sectionStart) : '';
$feedbackPos = strpos($filters, 'id="resultsFeedback"');
check('#resultsFeedback есть и стоит ВНЕ подписи блока', $feedbackPos !== false
    && strpos($filters, '<div class="active-filters-label">Активные фильтры</div>') !== false);
check('#resultsFeedback — область объявлений (role="status", aria-live)',
    (bool)preg_match('~id="resultsFeedback"[^>]*role="status"[^>]*aria-live="polite"~', $filters));
check('ошибка обновления видна глазу: скрипт ставит is-error, стиль его показывает',
    strpos($refresh, "classList.add('is-error')") !== false
    && (bool)preg_match('~\.results-feedback:not\(\.is-error\)\s*\{[^}]*clip~', $plugins)
    && (bool)preg_match('~\.results-feedback\.is-error\s*\{~', $plugins));

echo "── Счётчик совпадает с чипами\n";
check('чип «Только избранные» есть в разметке', strpos($filters, 'data-filter="favorites_only"') !== false);
check('«Только избранные» входит в число фильтров', RequestHandler::countActiveFilters(array('favorites_only' => '1')) === 1);
check('без фильтров — ноль', RequestHandler::countActiveFilters(array()) === 0);
// Как на странице: параметры берутся из адреса через getFilterParams()
$_GET = array('favorites_only' => '1');
check('«Только избранные» из адреса доходит до счётчика (getFilterParams)',
    RequestHandler::countActiveFilters(RequestHandler::getFilterParams()) === 1);
$_GET = array();
check('пустой адрес — ноль', RequestHandler::countActiveFilters(RequestHandler::getFilterParams()) === 0);

echo "\n" . ($failures === 0 ? "OK" : "FAIL") . ": {$passed} прошло, {$failures} упало\n";
exit($failures === 0 ? 0 : 1);
