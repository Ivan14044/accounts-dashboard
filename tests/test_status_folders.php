<?php
/**
 * Тест: папки статусов — проверка присланного и предложение раскладки
 * (includes/StatusFolders.php).
 *
 * Зачем (06.12.2026). Папки общие для всех в панели и лежат одной строкой
 * JSON в user_settings (колонка TEXT, 65 535 байт). Всё, что приходит из
 * браузера, проходит через normalize(): кривое имя, повтор статуса в двух
 * папках или раздутый список не должны ни лечь в базу, ни сломать колонку у
 * всех сразу. Предложение раскладки (suggest) — правило «по началу имени»,
 * о котором договорились с владельцем; на нём держится первое впечатление от
 * функции, поэтому краевые случаи (king9 → king, bm5 остаётся bm5, 100_days)
 * зафиксированы здесь.
 *
 * Запуск:  php tests/test_status_folders.php
 * Код выхода: 0 — прошло, 1 — есть падения.
 */

set_error_handler(static function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

$ROOT = dirname(__DIR__);
require_once $ROOT . '/includes/StatusFolders.php';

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

/** Бросает ли normalize() ошибку ввода (InvalidArgumentException). */
function rejects($input): bool {
    try {
        StatusFolders::normalize($input);
        return false;
    } catch (InvalidArgumentException $e) {
        return true;
    }
}

function names(array $folders): array {
    return array_map(function ($f) { return $f['name']; }, $folders);
}

echo "── normalize: обычный случай\n";
$out = StatusFolders::normalize([
    ['id' => 'f1', 'name' => '  setup  ', 'statuses' => ['setup_1', 'setup_2']],
    ['id' => 'f2', 'name' => "Мои\t\tфермы", 'statuses' => ['farm_a']],
]);
check('две папки', count($out) === 2, json_encode($out, JSON_UNESCAPED_UNICODE));
check('имя без пробелов по краям', $out[0]['name'] === 'setup');
check('пробельные внутри имени — один пробел', $out[1]['name'] === 'Мои фермы', $out[1]['name']);
check('id сохранён', $out[0]['id'] === 'f1' && $out[1]['id'] === 'f2');
check('статусы на месте и в том же порядке', $out[0]['statuses'] === ['setup_1', 'setup_2']);
check('пустой список — можно (все папки удалены)', StatusFolders::normalize([]) === []);

echo "── normalize: id\n";
$out = StatusFolders::normalize([
    ['name' => 'a', 'statuses' => []],
    ['id' => 'BAD ID!', 'name' => 'b', 'statuses' => []],
    ['id' => 'same', 'name' => 'c', 'statuses' => []],
    ['id' => 'same', 'name' => 'd', 'statuses' => []],
]);
$ids = array_map(function ($f) { return $f['id']; }, $out);
check('у каждой папки есть id', count(array_filter($ids, function ($i) { return preg_match('~^[a-z0-9_-]{1,32}$~', $i) === 1; })) === 4, json_encode($ids));
check('id не повторяются', count(array_unique($ids)) === 4, json_encode($ids));
check('нормальный id не меняется', $ids[2] === 'same');

echo "── normalize: статусы\n";
$out = StatusFolders::normalize([
    ['id' => 'a', 'name' => 'A', 'statuses' => ['x', 'y', 'x', '']],
    ['id' => 'b', 'name' => 'B', 'statuses' => ['y', 'z']],
]);
check('повтор внутри папки убран, пустой статус в папку не кладётся', $out[0]['statuses'] === ['x', 'y'], json_encode($out[0]['statuses']));
check('статус только в одной папке — первая побеждает', $out[1]['statuses'] === ['z'], json_encode($out[1]['statuses']));
check('статус не обрезается и регистр не меняется',
    StatusFolders::normalize([['id' => 'a', 'name' => 'A', 'statuses' => [' Trend_X ']]])[0]['statuses'] === [' Trend_X ']);
check('статус длиннее 100 байт — ошибка', rejects([['name' => 'A', 'statuses' => [str_repeat('я', 51)]]]));
check('статус ровно 100 байт — можно', !rejects([['name' => 'A', 'statuses' => [str_repeat('я', 50)]]]));
check('статус не строка — ошибка', rejects([['name' => 'A', 'statuses' => [['x']]]]));
check('statuses не список — ошибка', rejects([['name' => 'A', 'statuses' => 'x']]));
check('число как статус — строка «1»',
    StatusFolders::normalize([['id' => 'a', 'name' => 'A', 'statuses' => [1]]])[0]['statuses'] === ['1']);

echo "── normalize: имя\n";
check('пустое имя — ошибка', rejects([['name' => '   ', 'statuses' => []]]));
check('без имени — ошибка', rejects([['statuses' => []]]));
check('имя 40 знаков — можно', !rejects([['name' => str_repeat('ж', 40), 'statuses' => []]]));
check('имя 41 знак — ошибка', rejects([['name' => str_repeat('ж', 41), 'statuses' => []]]));
check('управляющие символы из имени убираются',
    StatusFolders::normalize([['id' => 'a', 'name' => "a\x00b\x1Fc", 'statuses' => []]])[0]['name'] === 'abc');
check('одинаковые имена (без учёта регистра) — ошибка',
    rejects([['name' => 'Setup', 'statuses' => []], ['name' => 'setup', 'statuses' => []]]));
check('одинаковые имена кириллицей в разном регистре — ошибка',
    rejects([['name' => 'Фермы', 'statuses' => []], ['name' => 'ФЕРМЫ', 'statuses' => []]]));

echo "── normalize: границы\n";
check('не массив — ошибка', rejects('x') && rejects(null) && rejects(5));
check('папка не массив — ошибка', rejects(['x']));
$many = [];
for ($i = 0; $i < 201; $i++) { $many[] = ['name' => 'p' . $i, 'statuses' => []]; }
check('201 папка — ошибка', rejects($many));
array_pop($many);
check('200 папок — можно', !rejects($many));
$big = [];
for ($i = 0; $i < 10; $i++) {
    $st = [];
    for ($j = 0; $j < 80; $j++) { $st[] = 'status_' . $i . '_' . $j . '_' . str_repeat('x', 60); }
    $big[] = ['name' => 'big' . $i, 'statuses' => $st];
}
check('больше 60 000 байт JSON — ошибка (колонка TEXT)', rejects($big));

echo "── lenient: битые сохранённые данные не роняют колонку\n";
$state = StatusFolders::decode('{"version":3,"folders":[{"id":"a","name":"A","statuses":["x"]},{"name":""},"мусор",{"id":"b","name":"a","statuses":["y"]}]}');
check('версия прочитана', $state['version'] === 3);
check('годные папки остались, битые и повтор имени выкинуты', names($state['folders']) === ['A'], json_encode($state, JSON_UNESCAPED_UNICODE));
check('не JSON — пусто', StatusFolders::decode('{oops') === ['version' => 0, 'folders' => []]);
check('null — пусто', StatusFolders::decode(null) === ['version' => 0, 'folders' => []]);
$enc = StatusFolders::encode(7, [['id' => 'a', 'name' => 'Фермы', 'statuses' => ['farm_1']]]);
check('encode → decode сохраняет всё', StatusFolders::decode($enc) === ['version' => 7, 'folders' => [['id' => 'a', 'name' => 'Фермы', 'statuses' => ['farm_1']]]], $enc);
check('кириллица не превращается в \\u', strpos($enc, 'Фермы') !== false);

echo "── prefixOf\n";
$cases = [
    'setup_king_1'   => 'setup',
    'king9_fp'       => 'king',
    'king_2025'      => 'king',
    'bm5_ready'      => 'bm5',
    'bm_ban'         => 'bm',
    '100_days_x'     => '100_days',
    '100_days'       => '100_days',
    'Trend_x'        => 'trend',
    'recover1'       => 'recover',
    'recover'        => 'recover',
    'used'           => 'used',
    'fp-2019'        => 'fp',
    'perechek new'   => 'perechek',
    '2024'           => '2024',
    '_x'             => '_x',
    'ab1'            => 'ab1',
];
foreach ($cases as $status => $want) {
    $got = StatusFolders::prefixOf($status);
    check("«{$status}» → «{$want}»", $got === $want, $got);
}

echo "── suggest\n";
$statuses = ['setup_1', 'Setup_2', 'setup_king', 'king9_a', 'king_b', 'bm5_x', 'bm_ban',
    'ban', 'sold', '100_days_a', '100_days_b', '', 'farm_1', 'farm_2'];
$groups = StatusFolders::suggest($statuses, []);
$byName = [];
foreach ($groups as $g) { $byName[$g['name']] = $g; }
check('группы по началу имени', isset($byName['setup'], $byName['king'], $byName['100_days'], $byName['farm']), implode(', ', array_keys($byName)));
check('без учёта регистра: Setup_2 в «setup»', in_array('Setup_2', $byName['setup']['statuses'], true));
check('одиночки не предлагаются (ban, sold, bm5, bm)', !isset($byName['ban']) && !isset($byName['sold']) && !isset($byName['bm5']) && !isset($byName['bm']));
check('пустой статус не предлагается', !in_array('', array_merge(...array_values(array_map(function ($g) { return $g['statuses']; }, $groups))), true));
check('группы по алфавиту', array_keys($byName) === ['100_days', 'farm', 'king', 'setup'], implode(', ', array_keys($byName)));
check('статусы внутри — по алфавиту без учёта регистра', $byName['setup']['statuses'] === ['setup_1', 'Setup_2', 'setup_king'], json_encode($byName['setup']['statuses']));
check('имя группы — как в первом статусе', StatusFolders::suggest(['Trend_x', 'trend_y'], [])[0]['name'] === 'Trend');

$withFolders = StatusFolders::suggest($statuses, [
    ['id' => 'mine', 'name' => 'Setup', 'statuses' => ['setup_1']],
    ['id' => 'farms', 'name' => 'Мои фермы', 'statuses' => ['farm_1', 'farm_2']],
]);
$byName = [];
foreach ($withFolders as $g) { $byName[mb_strtolower($g['name'], 'UTF-8')] = $g; }
check('статусы из папок не предлагаются', !isset($byName['farm']), implode(', ', array_keys($byName)));
check('совпадение имени с папкой — «добавить в неё»', isset($byName['setup']) && $byName['setup']['folder_id'] === 'mine', json_encode($byName['setup'] ?? null));
check('…и предлагаются только недостающие', isset($byName['setup']) && $byName['setup']['statuses'] === ['Setup_2', 'setup_king'], json_encode($byName['setup']['statuses'] ?? null));
check('в «добавить в папку» хватает одного статуса', count(StatusFolders::suggest(['setup_9'], [['id' => 'm', 'name' => 'setup', 'statuses' => ['setup_1']]])) === 1);
check('новой группе нужно два', StatusFolders::suggest(['zzz_1'], []) === []);
check('пустой вход — пусто', StatusFolders::suggest([], []) === []);
check('не строки во входе пропускаются', StatusFolders::suggest([null, ['x'], 'a_1', 'a_2'], [])[0]['statuses'] === ['a_1', 'a_2']);

echo "── Значок и цвет папки (с 06.12.2026)\n";
// Владелец: «чтобы можно было какие-то им давать иконки, также чтобы цвета
// можно было менять этих папок». Значок и цвет — ключи из списков
// StatusFolders::ICONS / COLORS; всё прочее не должно лечь в базу, но и не
// должно ронять сохранение папок: кривой значок — просто папка без значка.
$looks = StatusFolders::normalize([
    ['id' => 'a', 'name' => 'A', 'statuses' => ['x'], 'icon' => 'phone', 'color' => 'red'],
    ['id' => 'b', 'name' => 'B', 'statuses' => [], 'icon' => 'folder', 'color' => ''],
    ['id' => 'c', 'name' => 'C', 'statuses' => [], 'icon' => 'unicorn', 'color' => '#00ff00'],
    ['id' => 'd', 'name' => 'D', 'statuses' => [], 'icon' => ['star'], 'color' => 5],
    ['id' => 'e', 'name' => 'E', 'statuses' => []],
]);
check('значок и цвет из списков сохраняются', isset($looks[0]['icon'], $looks[0]['color']) && $looks[0]['icon'] === 'phone' && $looks[0]['color'] === 'red', json_encode($looks[0], JSON_UNESCAPED_UNICODE));
check('значок «папка» и «без цвета» не пишутся — это и есть обычная папка', array_keys($looks[1]) === ['id', 'name', 'statuses'], json_encode($looks[1], JSON_UNESCAPED_UNICODE));
check('незнакомый значок и цвет (в том числе зелёный) отбрасываются, папка цела', array_keys($looks[2]) === ['id', 'name', 'statuses'] && $looks[2]['name'] === 'C', json_encode($looks[2], JSON_UNESCAPED_UNICODE));
check('значок-не-строка не роняет строгую проверку', array_keys($looks[3]) === ['id', 'name', 'statuses']);
check('папка без оформления — прежний вид', array_keys($looks[4]) === ['id', 'name', 'statuses']);
check('регистр важен: «Red» — не цвет', !isset(StatusFolders::normalize([['id' => 'a', 'name' => 'A', 'color' => 'Red']])[0]['color']));
$round = StatusFolders::decode(StatusFolders::encode(3, $looks));
check('сохранили → прочитали: значок и цвет на месте', $round['folders'][0]['icon'] === 'phone' && $round['folders'][0]['color'] === 'red' && $round['version'] === 3);
$old = StatusFolders::decode('{"version":2,"folders":[{"id":"f1","name":"Регистрация телефоны","statuses":["a","b"]}]}');
check('старая запись без оформления читается как раньше', $old['folders'] === [['id' => 'f1', 'name' => 'Регистрация телефоны', 'statuses' => ['a', 'b']]], json_encode($old, JSON_UNESCAPED_UNICODE));
$bad = StatusFolders::decode('{"version":1,"folders":[{"id":"f1","name":"F","statuses":[],"icon":"<svg>","color":"red"}]}');
check('битый значок в базе: папка и цвет остаются, значка нет', !isset($bad['folders'][0]['icon']) && $bad['folders'][0]['color'] === 'red');

$keyRe = '~^[a-z]{1,16}$~';
$iconsOk = count(StatusFolders::ICONS) >= 12;
foreach (StatusFolders::ICONS as $k => $label) {
    $iconsOk = $iconsOk && preg_match($keyRe, (string)$k) === 1 && is_string($label) && $label !== '';
}
check('список значков: ключи [a-z] (их пропускает браузер), у каждого подпись', $iconsOk);
check('первый значок — «папка», он же обычный', array_keys(StatusFolders::ICONS)[0] === 'folder');
$colorsOk = count(StatusFolders::COLORS) >= 6;
foreach (StatusFolders::COLORS as $k => $label) {
    $colorsOk = $colorsOk && preg_match($keyRe, (string)$k) === 1 && is_string($label) && $label !== '';
}
check('список цветов: ключи [a-z], у каждого подпись', $colorsOk);
check('зелёного, синего и фиолетового нет (палитра главной)',
    !array_intersect(array_keys(StatusFolders::COLORS), ['green', 'blue', 'purple', 'violet', 'teal', 'cyan', 'mint']));
check('адрес значка: обычная папка — прежний знак колонки', StatusFolders::iconHref(null) === '#sb-i-folder' && StatusFolders::iconHref('folder') === '#sb-i-folder');
check('адрес значка: из списка — свой знак', StatusFolders::iconHref('phone') === '#sb-fi-phone');
check('адрес значка: незнакомый — обычная папка', StatusFolders::iconHref('unicorn') === '#sb-i-folder' && StatusFolders::iconHref('"><x') === '#sb-i-folder');

echo "\n" . ($failures === 0 ? "OK" : "FAIL") . ": {$passed} прошло, {$failures} упало\n";
exit($failures === 0 ? 0 : 1);
