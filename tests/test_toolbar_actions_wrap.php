<?php
/**
 * Тест: ряд главных кнопок над таблицей переносится на вторую строку, а не
 * вылезает за край страницы.
 *
 * Зачем: с кнопками «Найти по списку» и «Журнал» ряд «Добавить аккаунт /
 * Проверка на валидность / Перенос / Найти по списку / Отменить последнее /
 * Журнал» занимает ~970px. Пока у .toolbar-actions__main не было переноса,
 * на ширине 768–1100 у всей страницы появлялась прокрутка вбок: замер на
 * стенде 05.12.2026 — +234px на 768, +122px на 900, +22px на 1000. На
 * телефоне (≤767) перенос давал core-mobile.css, на 1280+ ряд влезал, поэтому
 * на глаз поломка была видна только на планшете и узком окне ноутбука.
 * Перенос без min-width: 0 не включается: flex-элемент не ужимается уже
 * своего содержимого.
 *
 * Запуск:  php tests/test_toolbar_actions_wrap.php
 * Код выхода: 0 — прошло, 1 — есть падения.
 */

set_error_handler(static function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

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

/** Тело первого правила верхнего уровня с ровно этим селектором (без медиазапросов). */
function topLevelRule(string $css, string $selector): ?string {
    $css = preg_replace('~/\*.*?\*/~s', '', $css);
    $depth = 0;
    $len = strlen($css);
    $start = 0;
    for ($i = 0; $i < $len; $i++) {
        $ch = $css[$i];
        if ($ch === '{') {
            if ($depth === 0) {
                $sel = trim(substr($css, $start, $i - $start));
                if ($sel === $selector) {
                    $end = strpos($css, '}', $i);
                    return $end === false ? null : substr($css, $i + 1, $end - $i - 1);
                }
            }
            $depth++;
        } elseif ($ch === '}') {
            $depth--;
            if ($depth === 0) {
                $start = $i + 1;
            }
        } elseif ($ch === ';' && $depth === 0) {
            $start = $i + 1; // @import, @charset
        }
    }
    return null;
}

$base = (string)file_get_contents(dirname(__DIR__) . '/assets/css/core-base.css');
$rule = topLevelRule($base, '.toolbar-actions__main');

echo "── Ряд главных кнопок (core-base.css, без медиазапросов)\n";
check('правило есть', $rule !== null);
$rule = (string)$rule;
check('flex-wrap: wrap', preg_match('/flex-wrap\s*:\s*wrap\s*[;}]?/', $rule) === 1, trim($rule));
check('min-width: 0 — иначе перенос не включится', preg_match('/min-width\s*:\s*0\b/', $rule) === 1, trim($rule));
check('на широком экране ряд по-прежнему прижат вправо',
    preg_match('/margin-left\s*:\s*auto/', $rule) === 1 && preg_match('/justify-content\s*:\s*flex-end/', $rule) === 1,
    trim($rule));

echo "\n";
if ($failures > 0) {
    echo "ПРОВАЛ: $failures (пройдено $passed)\n";
    exit(1);
}
echo "OK: $passed проверок\n";
exit(0);
