<?php
// Привязка флажков настроек к реальным карточкам. php tests/test_status_card_options.php
require_once __DIR__ . '/../includes/Utils.php';

$ALL_COLUMNS = ['id' => 'ID'];
$byStatus = ['' => 118, 'Новые' => 2178, 'Готовы' => 6, 'a-b' => 7, 'a_b' => 8, 'ready' => 5, '0' => 2];
$totals = ['all' => array_sum($byStatus)];
$recentAll = null;
$emptyStatusCount = $byStatus[''];
$countEmailTwoFa = 0;
ob_start();
include __DIR__ . '/../templates/partials/dashboard/stats-cards.php';
include __DIR__ . '/../templates/partials/dashboard/modals/settings-modal.php';
$html = ob_get_clean();

$doc = new DOMDocument();
$doc->loadHTML('<meta charset="utf-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
$xpath = new DOMXPath($doc);
function checkOption($ok, $name) {
    if (!$ok) throw new RuntimeException($name);
}

foreach ($byStatus as $status => $number) {
    $key = status_card_key((string)$status);
    $cards = $xpath->query("//div[@data-card='$key']");
    $inputs = $xpath->query("//input[@data-card='$key']");
    checkOption($cards->length === 1 && $inputs->length === 1, "Карточка и флажок для «{$status}»");
    $id = $inputs->item(0)->getAttribute('id');
    $labels = $xpath->query("//label[@for='$id']");
    checkOption($labels->length === 1 && $xpath->query("//*[@id='$id']")->length === 1, "Подпись для «{$status}»");
    $name = $status === '' ? 'Пустые статусы' : (string)$status;
    checkOption(trim($labels->item(0)->textContent) === $name . ' ' . format_count($number), "Название и число у «{$status}»");
    checkOption($xpath->query("//button[@data-card='$key']")->length === 1, "Кнопка скрытия «{$status}»");
    if ($status !== '') {
        checkOption($cards->item(0)->getAttribute('data-status') === $name, "Исходное имя для обновления «{$status}»");
    }
}
checkOption(status_card_key('') === 'empty_status' && status_card_key('ready') === 'status:ready', 'Однозначные ключи сохранены');
checkOption($xpath->query("//div[@data-card-legacy='status:_']")->length === 2, 'Поддержка прежнего общего ключа для кириллицы');
checkOption($xpath->query("//div[@data-card-legacy='status:a_b']")->length === 2, 'Дефис и подчёркивание раньше совпадали');
echo "OK: статусы, карточки и настройки совпадают\n";
