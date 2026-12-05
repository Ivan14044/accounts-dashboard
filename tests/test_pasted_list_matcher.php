<?php
/**
 * Тесты «Найти по списку»: разбор вставленных строк и сопоставление их с
 * найденными аккаунтами ({@see PastedListMatcher}).
 *
 * Почему это покрыто тестом: по итогу поиска человек отмечает аккаунты и
 * дальше меняет им статус или удаляет. Лишний аккаунт в отмеченных — это
 * испорченные данные, потерянный — недоделанная работа. Поэтому отдельно
 * стережём: регистр, корзину, строки, которые нашли больше одного аккаунта,
 * и то, что номера строк сходятся с исходным текстом (по ним окно собирает
 * «не найдено» для копирования).
 *
 * Запуск: php tests/test_pasted_list_matcher.php   (код выхода 0 = успех)
 */

set_error_handler(function ($errno, $errstr, $errfile, $errline) {
    throw new ErrorException($errstr, 0, $errno, $errfile, $errline);
});

require_once __DIR__ . '/../includes/PastedListMatcher.php';

$failures = 0;
$checks   = 0;

function check($condition, $message, $detail = '') {
    global $failures, $checks;
    $checks++;
    if ($condition) {
        echo "  ✓ $message\n";
    } else {
        echo "  ✗ $message" . ($detail !== '' ? " — $detail" : '') . "\n";
        $failures++;
    }
}

function tokensOf($line) {
    $p = PastedListMatcher::parse($line);
    return $p['lines'] ? $p['lines'][0]['tokens'] : [];
}

echo "── Разбор строки\n";
check(tokensOf('user42|pass|https://x') === ['user42'], 'логин|пароль|ссылка → логин', json_encode(tokensOf('user42|pass|https://x')));
check(in_array('mail@ex.com', tokensOf('mail@ex.com:secret'), true) && !in_array('secret', tokensOf('mail@ex.com:secret'), true),
    'почта:пароль → почта, пароль не ищем', json_encode(tokensOf('mail@ex.com:secret')));
// Цифры без «+» тоже ищутся (правило «11+ цифр» общее с переносом): в базе
// телефон-логин часто лежит без плюса
$t = tokensOf('+79991234567:pw');
check($t[0] === '+79991234567' && !in_array('pw', $t, true), 'телефон:пароль → телефон, пароль не ищем', json_encode($t));
$t = tokensOf('https://www.facebook.com/profile.php?id=61579160816458');
check(in_array('61579160816458', $t, true), 'ссылка на профиль → номер профиля', json_encode($t));
$t = tokensOf('100012345678901');
check(in_array('100012345678901', $t, true), 'голый номер профиля', json_encode($t));
$t = tokensOf("login7\tpass\tc_user=100099988877766; xs=abc");
check(in_array('login7', $t, true) && in_array('100099988877766', $t, true), 'логин и номер из кук (c_user)', json_encode($t));
$t = tokensOf('Some.User@Mail.COM');
check(in_array('Some.User@Mail.COM', $t, true), 'почта целиком, регистр сохраняется', json_encode($t));
$t = tokensOf('john smith');
check($t === ['john'], 'через пробел — первое слово', json_encode($t));
$p = PastedListMatcher::parse('4054');
check($p['lines'][0]['panel_id'] === 4054, 'короткое число — ещё и номер строки панели');
$p = PastedListMatcher::parse('100012345678901');
check($p['lines'][0]['panel_id'] === null, 'длинное число номером строки панели не считается');
$p = PastedListMatcher::parse('user1|x');
check($p['lines'][0]['panel_id'] === null, 'не число — не номер строки панели');
check(tokensOf(str_repeat('a', 300)) === [], 'слишком длинное значение не ищем');

echo "── Номера строк и пустые строки\n";
$p = PastedListMatcher::parse("a1\r\n\r\n  \nb2\n");
$ns = array_map(function ($l) { return $l['n']; }, $p['lines']);
check($ns === [1, 4], 'номера строк — по исходному тексту, пустые пропущены', json_encode($ns));
check($p['total_lines'] === 2, 'непустых строк 2', (string)$p['total_lines']);
check($p['truncated'] === false, 'обрезки нет');
$big = implode("\n", array_map(function ($i) { return "u$i"; }, range(1, 12)));
$p = PastedListMatcher::parse($big, 10);
check(count($p['lines']) === 10 && $p['truncated'] === true && $p['total_lines'] === 12,
    'больше лимита — обрезано и честно сказано', json_encode(['n' => count($p['lines']), 'tr' => $p['truncated'], 'tot' => $p['total_lines']]));

echo "── Сбор значений для поиска\n";
$p = PastedListMatcher::parse("User1|p\nuser1|p\n77\n61579160816458");
$all = PastedListMatcher::collectTokens($p['lines']);
check(count($all['tokens']) === 3, 'одинаковые без учёта регистра ищем один раз', json_encode($all['tokens']));
check($all['panel_ids'] === [77], 'номера строк панели отдельно', json_encode($all['panel_ids']));

echo "── Сопоставление\n";
$text = implode("\n", [
    'alpha|pw',                          // 1: по логину, другой регистр в базе
    'beta@mail.com:pw',                  // 2: по почте
    'https://facebook.com/profile.php?id=61500000000001', // 3: по номеру профиля
    'gamma|pw',                          // 4: только в корзине
    'nobody|pw',                         // 5: не найден
    'dup|pw',                            // 6: два живых аккаунта с одним логином
    'ALPHA|pw2',                         // 7: тот же аккаунт, что в строке 1
    '12',                                // 8: номер строки панели
]);
$rows = [
    ['id' => 1, 'login' => 'Alpha', 'email' => '', 'id_soc_account' => null, 'in_trash' => 0],
    ['id' => 2, 'login' => 'b', 'email' => 'Beta@Mail.com', 'id_soc_account' => '', 'in_trash' => 0],
    ['id' => 3, 'login' => 'c', 'email' => null, 'id_soc_account' => '61500000000001', 'in_trash' => 0],
    ['id' => 4, 'login' => 'gamma', 'email' => null, 'id_soc_account' => null, 'in_trash' => 1],
    ['id' => 5, 'login' => 'dup', 'email' => null, 'id_soc_account' => null, 'in_trash' => 0],
    ['id' => 6, 'login' => 'dup', 'email' => null, 'id_soc_account' => null, 'in_trash' => 0],
    ['id' => 12, 'login' => 'twelve', 'email' => null, 'id_soc_account' => null, 'in_trash' => 0],
];
$r = PastedListMatcher::match(PastedListMatcher::parse($text)['lines'], $rows);
check($r['ids'] === [1, 2, 3, 5, 6, 12], 'отмечаются только живые найденные, без повторов', json_encode($r['ids']));
check($r['found_lines'] === 6, 'найдено по 6 строкам (1, 2, 3, 6, 7, 8)', (string)$r['found_lines']);
check($r['not_found'] === [5], 'не найдена строка 5', json_encode($r['not_found']));
check($r['in_trash'] === [4], 'строка 4 — только в корзине, отдельно от «не найдено»', json_encode($r['in_trash']));
check($r['ambiguous'] === [['n' => 6, 'count' => 2]],
    'строка 6 нашла два аккаунта — помечена', json_encode($r['ambiguous']));
check($r['repeated_lines'] === 1, 'строка 7 — повтор уже найденного аккаунта', (string)$r['repeated_lines']);
check(!in_array(4, $r['ids'], true), 'аккаунт из корзины не отмечается');

$r = PastedListMatcher::match([], []);
check($r['ids'] === [] && $r['found_lines'] === 0 && $r['not_found'] === [], 'пустой ввод — пустой итог');

$r = PastedListMatcher::match(PastedListMatcher::parse("x|1\ny|2")['lines'], []);
check(count($r['not_found']) === 2 && $r['ids'] === [], 'база ничего не вернула — все строки «не найдено»');

$p = PastedListMatcher::parse('  ok-line  ');
check($p['lines'][0]['tokens'] === ['ok-line'], 'пробелы по краям строки не мешают');
check(!array_key_exists('preview', $p['lines'][0]) && !array_key_exists('text', $p['lines'][0]),
    'самих строк в итоге нет — только номера (длинные куки не гоняем по сети)');

echo "── Невидимые символы по краям (прод 05.12.2026: логин « 100…» с пробелом впереди)\n";
// Значение в базе с пробелом/табуляцией/неразрывным пробелом по краям — тот же аккаунт
$lines = PastedListMatcher::parse("100011112222\nmail9@ex.com\nuser_nb")['lines'];
$r = PastedListMatcher::match($lines, [
    ['id' => 1, 'login' => ' 100011112222', 'email' => null, 'id_soc_account' => null, 'in_trash' => 0],
    ['id' => 2, 'login' => 'x2', 'email' => "\tmail9@ex.com\r", 'id_soc_account' => null, 'in_trash' => 0],
    ['id' => 3, 'login' => "\u{00A0}user_nb\u{00A0}", 'email' => null, 'id_soc_account' => null, 'in_trash' => 0],
]);
check($r['ids'] === [1, 2, 3] && $r['not_found'] === [],
    'пробел, табуляция, перевод строки и неразрывный пробел по краям значения в базе не мешают',
    json_encode(['ids' => $r['ids'], 'nf' => $r['not_found']]));

// Текст, скопированный из файла с меткой порядка байтов (BOM) и с неразрывными пробелами
$p = PastedListMatcher::parse("\u{FEFF}first_login|pw\n\u{00A0}second_login\u{00A0}|pw");
check($p['lines'][0]['tokens'] === ['first_login'], 'метка BOM в начале текста не прилипает к первому логину',
    json_encode($p['lines'][0]['tokens']));
check($p['lines'][1]['tokens'] === ['second_login'], 'неразрывные пробелы по краям строки не мешают',
    json_encode($p['lines'][1]['tokens']));
$p = PastedListMatcher::parse("\u{00A0}");
check($p['total_lines'] === 0, 'строка из одного неразрывного пробела — пустая', (string)$p['total_lines']);

echo "\n";
if ($failures > 0) {
    echo "ПРОВАЛ: $failures из $checks проверок\n";
    exit(1);
}
echo "OK: $checks проверок\n";
exit(0);
