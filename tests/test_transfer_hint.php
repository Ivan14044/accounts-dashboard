<?php
/**
 * Тест: подсказка в окне «Массовый перенос» говорит то же, что делает разбор.
 *
 * Зачем (06.12.2026). Подсказка обещала: «Чистые числа будут искаться по полю
 * id» — то есть по номеру строки в таблице. На деле разбор текста
 * (includes/FbIdExtractor.php) берёт только числа от 11 цифр, номера после
 * profile.php?id= и facebook.com/ и ID вида 10…/61…; ищет их по номеру
 * профиля, затем по логину (MassTransferService::findAccounts). Короткий номер
 * строки вроде 701 окно отвергало с «Не найдено ни одного валидного ID» —
 * проверено на стенде. Номер строки понимает «Найти по списку»
 * (PastedListMatcher: 1–9 цифр), туда подсказка и отправляет.
 *
 * Тест связывает текст и поведение: примеры из подсказки обязаны разбираться,
 * короткий номер — нет, и обещания «по полю id» в окне быть не должно.
 *
 * Запуск:  php tests/test_transfer_hint.php
 * Код выхода: 0 — прошло, 1 — есть падения.
 */

set_error_handler(static function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

$ROOT = dirname(__DIR__);
require_once $ROOT . '/includes/FbIdExtractor.php';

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

$template = (string)file_get_contents($ROOT . '/templates/dashboard.php');
$start = strpos($template, 'id="transferAccountsModal"');
$end   = $start === false ? false : strpos($template, 'class="modal fade"', $start + 1);
$modal = ($start !== false && $end !== false) ? substr($template, $start, $end - $start) : '';

echo "── Подсказка окна переноса\n";
check('окно переноса найдено', $modal !== '');
check('нет обещания искать короткие числа «по полю id»',
    $modal !== '' && strpos($modal, 'по полю <code>id</code>') === false);
check('сказано, что короткий номер строки не распознаётся',
    strpos($modal, 'не распознаётся') !== false && strpos($modal, 'Найти по списку') !== false);

echo "── Подсказка совпадает с разбором\n";
// Примеры из подсказки — все должны разбираться
preg_match('~<strong>Примеры:</strong>(.*?)<br>~s', $modal, $m);
$examples = isset($m[1]) && preg_match_all('~<code>([^<]+)</code>~', $m[1], $cm) ? $cm[1] : array();
check('в подсказке есть примеры', count($examples) >= 2, 'найдено: ' . count($examples));
foreach ($examples as $ex) {
    $r = FbIdExtractor::extract($ex);
    check("пример «{$ex}» разбирается", in_array($ex, $r['ids'], true), json_encode($r['ids']));
}

// «Длинные числа (от 11 цифр)» — граница ровно там
$r10 = FbIdExtractor::extract('1234567890');
$r11 = FbIdExtractor::extract('12345678901');
check('10 цифр — не номер профиля', $r10['ids'] === array(), json_encode($r10['ids']));
check('11 цифр — номер профиля', in_array('12345678901', $r11['ids'], true), json_encode($r11['ids']));

// «Короткий номер строки … не распознаётся»
$short = FbIdExtractor::extract('701');
check('номер строки 701 не разбирается', $short['ids'] === array() && $short['parsed'] === false,
    json_encode($short));

// «…и ссылки на профиль»
$url = FbIdExtractor::extract('https://www.facebook.com/profile.php?id=100000000701');
check('ссылка на профиль разбирается', in_array('100000000701', $url['ids'], true), json_encode($url['ids']));

echo "\n" . ($failures === 0 ? "OK" : "FAIL") . ": {$passed} прошло, {$failures} упало\n";
exit($failures === 0 ? 0 : 1);
