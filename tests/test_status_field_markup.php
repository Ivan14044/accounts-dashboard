<?php
/**
 * Тест: статус в окнах «Изменить статус» и «Массовый перенос» выбирается
 * ОДНИМ полем — тем же, что в окне «Проверка на валидность».
 *
 * Зачем (07.12.2026, просьба владельца). В обоих окнах было два поля:
 * выпадающий список «Выберите статус» и отдельная строка «Новый статус»
 * («или» между ними). Подсказок при наборе не было, числа аккаунтов у
 * статусов не было, а набранное в строке молча побеждало выбранное в
 * списке. Теперь одно поле: набираешь — под ним существующие статусы с
 * числом аккаунтов; есть такой — переносим в него, нет — он создаётся;
 * отличие только в регистре — берётся существующее написание.
 * Поведение поля — assets/js/modules/status-picker.js (одно на все окна),
 * его чистую логику стережёт tests/status-picker.test.cjs.
 *
 * Окна живут в двух файлах (шаблон и dashboard-modals.js), и связаны они
 * только строками id: переименуй id в шаблоне — модуль молча не найдёт
 * поле, и окно останется без статуса. Поэтому тест сверяет обе стороны.
 *
 * Запуск:  php tests/test_status_field_markup.php
 * Код выхода: 0 — прошло, 1 — есть падения.
 */

set_error_handler(static function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

$ROOT = dirname(__DIR__);
require_once $ROOT . '/includes/Utils.php';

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

/** Кусок шаблона от метки $from до метки $to (без неё); нет меток — ''. */
function chunk(string $html, string $from, string $to): string {
    $start = strpos($html, $from);
    if ($start === false) return '';
    $end = strpos($html, $to, $start + strlen($from));
    return $end === false ? '' : substr($html, $start, $end - $start);
}

/**
 * Открывающий тег <input …> с этим id; нет — ''. Внутри тега бывают
 * вставки <?= … ?>, а в них свой «>», поэтому простое [^>]* обрывало тег
 * на первой же вставке.
 */
function inputTag(string $html, string $id): string {
    if (!preg_match_all('~<input\b(?:<\?=.*?\?>|[^>])*>~s', $html, $m)) return '';
    foreach ($m[0] as $tag) {
        if (strpos($tag, 'id="' . $id . '"') !== false) return $tag;
    }
    return '';
}

$template = src('templates/dashboard.php');
$modals   = src('assets/js/modules/dashboard-modals.js');
$validate = src('assets/js/modules/dashboard-validate.js');
$picker   = src('assets/js/modules/status-picker.js');

echo "── Список статусов и числа для поля\n";
check('есть общая функция данных для поля статуса', function_exists('status_picker_json'));
if (function_exists('status_picker_json')) {
    $out = status_picker_json(array('ban', '', 'king', 'Ёж', 123), array('ban' => 5, '' => 3, 'king' => '7', 'other' => 2));
    check('пустой статус не попадает в список — он не статус, а его отсутствие',
        json_decode($out['statuses'], true) === array('ban', 'king', 'Ёж', '123'), $out['statuses']);
    check('числа — по каждому статусу списка, нет данных — 0, строка из базы — число',
        json_decode($out['counts'], true) === array('ban' => 5, 'king' => 7, 'Ёж' => 0, '123' => 0), $out['counts']);
    check('кириллица пишется как есть, а не \\u-кодами (меньше байт на странице)',
        strpos($out['statuses'], 'Ёж') !== false);
    $empty = status_picker_json(array(), array());
    check('пустая таблица: список «[]», числа — объект «{}», а не массив',
        $empty['statuses'] === '[]' && $empty['counts'] === '{}', $empty['statuses'] . ' ' . $empty['counts']);
    $bad = status_picker_json(array("ok", "x\xC3"), array("x\xC3" => 1));
    check('битый UTF-8 в имени статуса не обнуляет весь список',
        is_array(json_decode($bad['statuses'], true)) && count(json_decode($bad['statuses'], true)) === 2, $bad['statuses']);
}

$pickDef = strpos($template, '$statusPick = status_picker_json(');
check('данные для поля считаются один раз', substr_count($template, 'status_picker_json(') === 1);
check('данные посчитаны ДО окна смены статуса',
    $pickDef !== false && strpos($template, 'id="statusModal"') !== false && $pickDef < strpos($template, 'id="statusModal"'));
check('старых переменных окна проверки не осталось', strpos($template, '$vldStatusesAttr') === false);

$fields = array(
    'смены статуса' => array(chunk($template, 'id="statusModal"', 'id="actionJournal"'), 'statusInput', 'statusInputHint', 'statusInputHint statusPreview'),
    'переноса'      => array(chunk(chunk($template, 'id="transferAccountsModal"', 'id="applyTransferBtn"'), '<!-- Выбор статуса', '<!-- Дополнительные опции поиска -->'), 'transferStatusInput', 'transferStatusHint', 'transferStatusHint'),
);
foreach ($fields as $word => $f) {
    list($html, $id, $hint, $describedby) = $f;
    echo "── Окно {$word}\n";
    check('окно найдено', $html !== '');
    $tag = inputTag($html, $id);
    check("поле #{$id} — одно на странице и в своём окне",
        substr_count($template, 'id="' . $id . '"') === 1 && $tag !== '');
    check('выпадающего списка статусов больше нет', stripos($html, '<select') === false);
    check('«или» между двумя полями больше нет', preg_match('~>\s*или\s*<~u', $html) === 0);
    check('подпись поля — «Статус» и связана с полем',
        preg_match('~<label\b[^>]*for="' . preg_quote($id, '~') . '"[^>]*>\s*(?:<i\b[^>]*></i>\s*)?Статус\s*</label>~u', $html) === 1);
    check('у поля есть список статусов и числа аккаунтов',
        strpos($tag, 'data-statuses="<?= e($statusPick[\'statuses\']) ?>"') !== false
        && strpos($tag, 'data-status-counts="<?= e($statusPick[\'counts\']) ?>"') !== false);
    check('подсказка под полем читается вместе с полем',
        strpos($tag, 'aria-describedby="' . $describedby . '"') !== false);
    check("подсказка #{$hint} есть и объявляется вслух",
        preg_match('~<div\b[^>]*class="status-picker-hint[^"]*"[^>]*id="' . preg_quote($hint, '~') . '"[^>]*aria-live="polite"~', $html) === 1
        || preg_match('~<div\b[^>]*id="' . preg_quote($hint, '~') . '"[^>]*class="status-picker-hint[^"]*"[^>]*aria-live="polite"~', $html) === 1);
    check("модуль окон знает #{$id} и #{$hint}",
        strpos($modals, "'" . $id . "'") !== false && strpos($modals, "'" . $hint . "'") !== false);
}
check('расчёт «сколько изменится» в окне смены статуса остался',
    strpos($fields['смены статуса'][0], 'id="statusPreview"') !== false);

echo "── Окно проверки на валидность\n";
check('оба поля окна проверки берут те же данные',
    substr_count($template, 'data-statuses="<?= e($statusPick[\'statuses\']) ?>"') === 4
    && substr_count($template, 'data-status-counts="<?= e($statusPick[\'counts\']) ?>"') === 4);
check('окно проверки читает данные общим помощником, а не своим разбором',
    strpos($validate, 'DashboardStatusPicker.readData(') !== false
    && strpos($validate, "getAttribute('data-statuses')") === false);

echo "── Модуль окон\n";
foreach (array('statusSelect', 'statusNewInput', 'transferStatusSelect', 'transferStatusCustom') as $old) {
    check("старого поля #{$old} в модуле нет", strpos($modals, "'" . $old . "'") === false);
}
check('оба окна ставят общее поле статуса одним помощником',
    strpos($modals, 'attachStatusPicker(statusInput,') !== false
    && strpos($modals, 'attachStatusPicker(transferStatusInput,') !== false
    && substr_count($modals, 'DashboardStatusPicker') === 1 && strpos($modals, 'SP.attach(input,') !== false);
check('окна помнят свои недавние статусы отдельно от окна проверки (scope \'change\')',
    substr_count($modals, "scope: 'change'") === 1);
check('поле во всю ширину окна', substr_count($modals, 'wide: true') === 1);
check('уходит существующее написание, а имя, которое сервер не примет, — не уходит',
    strpos($modals, "res.kind === 'invalid'") !== false && strpos($modals, 'res.value') !== false);
check('применённый статус запоминается и становится известен всем полям',
    substr_count($modals, '.applied(') >= 2);
// applied() зовёт onChange поля, а выбор к этому времени уже снят: расчёт,
// запущенный отсюда, уходил с пустым списком строк и получал 400 «IDs are
// required» — по два на каждое «Применить» (живая проверка 07.12.2026).
check('пока идёт применение, поле не запускает новый расчёт',
    preg_match('~function onPickerChange\(res\)\s*\{\s*if \(!modalOpen \|\| applying\) return;~', $modals) === 1
    && preg_match('~applying = true;~', $modals) === 1
    && preg_match('~finally \{\s*applying = false;~', $modals) === 1);
check('модуль поля отдаёт помощник данных наружу', preg_match('~readData:\s*readData~', $picker) === 1);

echo "\nИтого: {$passed} прошло, {$failures} упало\n";
exit($failures === 0 ? 0 : 1);
