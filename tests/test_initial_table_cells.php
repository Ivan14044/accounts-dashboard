<?php
// php tests/test_initial_table_cells.php — начальная разметка до применения настроек колонок.
require_once __DIR__ . '/../includes/Utils.php';

$example = [
    'id' => 8, 'status' => '', 'login' => 'user', 'email' => 'user@example.org',
    'password' => null, 'email_password' => 'example', 'token' => 'token',
    'score' => 0, 'name' => '<img src=x> & "текст"', 'note' => '—',
    'bundle' => 8, 'social_url' => 'https://example.org/', 'cookies' => 'short',
    'message' => str_repeat('A', 100) . 'TAIL',
];
$rows = [$example, ['id' => 9, 'score' => null, 'name' => '', 'email' => null] + $example];
$ALL_COLUMNS = array_combine(array_keys($example), array_keys($example));
$LONG_FIELDS = ['cookies'];
$NUMERIC_COLS = ['score'];
ob_start();
include __DIR__ . '/../templates/partials/table/rows.php';
$html = ob_get_clean();
$doc = new DOMDocument();
$doc->loadHTML('<meta charset="utf-8"><table>' . $html . '</table>', LIBXML_NOERROR | LIBXML_NOWARNING);
$xpath = new DOMXPath($doc);
function checkCell($ok, $label) {
    if (!$ok) throw new RuntimeException($label);
}

$first = "//tr[@data-id='8']";
$second = "//tr[@data-id='9']";
checkCell($xpath->query("$first/td[@data-plain]")->length === 3, 'Только обычные значения переданы без редакторов');
checkCell($xpath->query('//td[@data-plain]/*')->length === 0, 'Нет вложенных элементов и неэкранированного HTML');
checkCell($xpath->evaluate("string($first/td[@data-col='name'][@data-plain])") === $example['name'], 'Текст совпадает до символа');
checkCell($xpath->query("$first/td[@data-col='score' and @data-field-type='numeric' and @data-plain='' and .='0']")->length === 1, 'Ноль остаётся числом');
checkCell($xpath->query("$first/td[@data-col='note' and @data-plain='' and .='—']")->length === 1, 'Тире как значение');
checkCell($xpath->query("$second/td[@data-plain='empty' and .='—']")->length === 3, 'Пустые значения отмечены явно');
checkCell($xpath->query("$second/td[@data-col='score' and @data-plain='empty' and @data-field-type='numeric']")->length === 1, 'Пустое числовое поле');
checkCell($xpath->query("$first/td/div[@class='pw-mask']")->length === 2, 'Сохранены обе маски паролей');
checkCell($xpath->query("$first//a[@href='mailto:user@example.org' or @href='?q=8' or @href='https://example.org/']")->length === 3, 'Ссылки доступны');
checkCell($xpath->query("$first//span[contains(@class,'badge-empty-status')]")->length === 1, 'Пустой статус сохраняет значок');
checkCell($xpath->query("$first//*[@data-clipped='1']")->length === 2 && strpos($html, 'TAIL') === false, 'Токен и длинное поле остаются сокращёнными');
echo "OK: начальная разметка ячеек таблицы\n";
