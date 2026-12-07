<?php
/**
 * Тест: в окне «Проверка на валидность» у валидных и невалидных свой перенос,
 * а «не проверены» не трогаются ничем.
 *
 * Зачем (06.12.2026). До этого после проверки можно было что-то сделать только
 * с невалидными; валидные приходилось искать и переносить отдельно. Теперь у
 * каждой из двух групп своё поле статуса, своя кнопка с числом и свой расчёт
 * «сколько переедет» до переноса. Окно живёт в двух файлах (шаблон и
 * dashboard-validate.js), и связаны они только строками id: переименуй id в
 * шаблоне — модуль молча не найдёт элемент, и группа останется без кнопки.
 *
 * Главное, что стережёт тест:
 *   - у группы «не проверены» нет ни поля, ни кнопки. Сбой сервиса проверки —
 *     это «не знаем», а не «невалидный» (правило valid/invalid/errored из
 *     CLAUDE.md): статус им менять нельзя ни по какой кнопке;
 *   - перенос идёт через расчёт и сверку отпечатка (preview → expect): если
 *     пока человек смотрел на число, аккаунты сдвинули, сервер ответит 409 и
 *     ничего не поменяет;
 *   - у валидных своя запись последних статусов (scope 'valid'), а у
 *     невалидных — прежняя, без scope: накопленные до 06.12.2026 недавние
 *     статусы невалидных не теряются (ключ стережёт tests/status-picker.test.cjs).
 *
 * Тексты на кнопках и под полем стережёт tests/validate-move.test.cjs, живое
 * поведение (расчёт, 409, повторное нажатие) проверено на стенде в браузере.
 *
 * Запуск:  php tests/test_validate_move_markup.php
 * Код выхода: 0 — прошло, 1 — есть падения.
 */

set_error_handler(static function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

$ROOT = dirname(__DIR__);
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

function src(string $rel): string {
    global $ROOT;
    $path = $ROOT . '/' . $rel;
    if (!is_file($path)) {
        throw new RuntimeException("нет файла $rel");
    }
    return (string)file_get_contents($path);
}

/** Кусок разметки от открывающего тега с этим id до его закрывающего </section>. */
function sectionById(string $html, string $id): string {
    $re = '~<section\b[^>]*\bid="' . preg_quote($id, '~') . '"[^>]*>(.*?)</section>~s';
    return preg_match($re, $html, $m) ? $m[1] : '';
}

$template = src('templates/dashboard.php');
$module   = src('assets/js/modules/dashboard-validate.js');

// Окно целиком: от его <div class="modal fade"> до следующего окна
$start = strpos($template, 'id="validateAccountsModal"');
$end   = $start === false ? false : strpos($template, 'class="modal fade"', $start + 1);
$modal = ($start !== false && $end !== false) ? substr($template, $start, $end - $start) : '';

echo "── Окно\n";
check('окно проверки найдено', $modal !== '');
check('заголовок окна связан для чтения с экрана',
    strpos($template, 'id="validateAccountsModal" tabindex="-1" aria-labelledby="validateAccountsTitle"') !== false
    && substr_count($modal, 'id="validateAccountsTitle"') === 1);
check('окно прокручивается внутри, а не страница целиком', strpos($modal, 'modal-dialog-scrollable') !== false);
check('шапка и подвал — общие, как у остальных окон',
    preg_match('~class="modal-header"~', $modal) === 1 && preg_match('~class="modal-footer"~', $modal) === 1);

echo "── Три группы\n";
$valid   = sectionById($modal, 'vldGroupValid');
$invalid = sectionById($modal, 'vldGroupInvalid');
$skipped = sectionById($modal, 'vldResSkippedCard');
check('группа «Валидные» есть', $valid !== '');
check('группа «Невалидные» есть', $invalid !== '');
check('группа «не проверены» есть', $skipped !== '');

// Поля и кнопки каждой группы лежат ВНУТРИ своей группы — иначе кнопка
// «Перенести 28 валидных» могла бы оказаться под числом невалидных.
$groups = array(
    'валидных' => array($valid, array(
        'vldValidActions', 'vldValidStatusInput', 'vldValidApplyBtn',
        'vldValidStatusHint', 'vldValidPlan', 'vldValidResult',
    )),
    'невалидных' => array($invalid, array(
        'vldActionsBlock', 'vldActionStatusInput', 'vldActionSetStatusBtn',
        'vldActionDeleteBtn', 'vldActionStatusHint', 'vldInvalidPlan', 'vldActionResult',
    )),
);
foreach ($groups as $word => $g) {
    list($html, $ids) = $g;
    foreach ($ids as $id) {
        check("#{$id} — один раз на странице и в группе {$word}",
            substr_count($template, 'id="' . $id . '"') === 1 && strpos($html, 'id="' . $id . '"') !== false);
        check("модуль знает #{$id}", strpos($module, "'" . $id . "'") !== false);
    }
}
check('у обоих полей статуса есть список статусов и числа',
    preg_match_all('~class="[^"]*vld-status-input[^"]*"[^>]*data-statuses="[^"]*"[^>]*data-status-counts="~s', $modal) === 2);
check('под полем валидных читаются подсказка и расчёт',
    strpos($valid, 'aria-describedby="vldValidStatusHint vldValidPlan"') !== false);
check('под полем невалидных читаются подсказка и расчёт',
    strpos($invalid, 'aria-describedby="vldActionStatusHint vldInvalidPlan"') !== false);
check('расчёт объявляется вслух при изменении',
    preg_match('~id="vldValidPlan"[^>]*aria-live="polite"~', $valid) === 1
    && preg_match('~id="vldInvalidPlan"[^>]*aria-live="polite"~', $invalid) === 1);

check('у «не проверены» нет ни поля, ни кнопки',
    $skipped !== '' && stripos($skipped, '<button') === false && stripos($skipped, '<input') === false
    && stripos($skipped, '<select') === false);
check('у «не проверены» сказано, что их не трогаем', strpos($skipped, 'не трогаем') !== false);

echo "── Перенос в модуле\n";
check('валидные помнят свои статусы отдельно (scope \'valid\')',
    preg_match("~group:\s*'valid',\s*scope:\s*'valid'~", $module) === 1);
check('у невалидных запись прежняя, без scope',
    preg_match("~createMover\(\{\s*group:\s*'invalid',\s*input:~", $module) === 1);
check('перед переносом — расчёт (preview)', preg_match('~preview:\s*true~', $module) === 1);
check('перенос сверяет отпечаток расчёта (expect)', strpos($module, 'body.expect = ') !== false);
check('ответ 409 «набор изменился» разбирается, а не считается ошибкой',
    strpos($module, "code === 'plan_changed'") !== false);
check('группы получают id только своих аккаунтов',
    strpos($module, 'movers.valid.setIds(idsOf(state.valid))') !== false
    && strpos($module, 'movers.invalid.setIds(idsOf(state.invalid))') !== false
    && preg_match('~setIds\([^)]*(errored|skipped)~', $module) === 0);

echo "── Окно не прыгает\n";
// Жалоба владельца 07.12.2026: при выборе статуса и после переноса окно
// «прыгает». Окно стояло посередине экрана по высоте, и любая новая строка
// внутри (расчёт, итог) сдвигала весь лист вверх на половину своей высоты:
// замер на стенде 1707×1213 — верх листа 332 → 310 при выборе статуса и
// 310 → 299 после переноса. Окно, прибитое к верху, растёт только вниз.
$dialogTag = '';
if (preg_match('~id="validateAccountsModal"[^>]*>\s*(?:<style>.*?</style>\s*)?(?:<\?php\s*/\*.*?\*/\s*\?>\s*)?<div class="(modal-dialog[^"]*)"~s', $template, $dm)) {
    $dialogTag = $dm[1];
}
check('окно проверки найдено', $dialogTag !== '', 'не нашёл .modal-dialog окна проверки');
check('окно проверки не центрируется по высоте (иначе каждая новая строка двигает весь лист)',
    $dialogTag !== '' && strpos($dialogTag, 'modal-dialog-centered') === false, $dialogTag);

echo "── Клавиатура\n";
// Кнопка, ставшая disabled или ушедшая со своим шагом, роняла фокус на <body>,
// и окно после проверки не закрывалось по Esc (так было и до 06.12.2026).
check('после смены шага фокус возвращается в окно',
    preg_match('~function showPane\(id\)\s*\{.*?keepFocusInModal\(\);\s*\}~s', $module) === 1);
check('после расчёта, переноса и удаления — тоже', substr_count($module, 'keepFocusInModal(btn);') >= 3);

echo "\n" . ($failures === 0 ? "OK" : "FAIL") . ": {$passed} прошло, {$failures} упало\n";
exit($failures === 0 ? 0 : 1);
