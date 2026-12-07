<?php
/**
 * Боковая колонка главной «как Почта на Маке»: разделы, статусы с числами,
 * выбор таблицы и темы.
 *
 * На широком экране (≥1200px, см. assets/css/core-mac.css) стоит слева всегда
 * и заменяет карточки статусов, кнопки разделов и выбор таблицы в шапке.
 * Уже 1200px (с 05.12.2026) — шторка слева по кнопке #sbOpenBtn в шапке
 * (partials/dashboard/header.php); остальная страница там как раньше.
 *
 * Ничего не фильтрует сама: щелчок по статусу ведёт modules/sidebar.js в тот
 * же список статусов фильтра (DashboardStatusFilter.selectOnlyStatus), числа
 * обновляет тот же updateCounts — поэтому у элементов с числом класс
 * status-count и data-status. Без JS ссылки «Аккаунты/Избранное/Корзина» и
 * таблицы работают как обычные ссылки.
 *
 * Та же колонка стоит в избранном и корзине (с 05.12.2026). Там фильтровать
 * на месте нечего, и щелчок по статусу ведёт на главную с этим статусом;
 * страницу колонка знает по data-page. Статус в адресе там НЕ подсвечивается:
 * в корзине status[] — фильтр самой корзины, а не выбор в колонке.
 *
 * Выбор нескольких (с 07.12.2026): кружок слева от названия (.sb-mark) —
 * «добавить к выбранным / убрать», щелчок по названию — по-прежнему «только
 * этот». Когда что-то выбрано, у колонки метка has-pick: кружки становятся
 * галочками (core-mac.css), внизу — «Выбрано N статусов · Сбросить»
 * (#sbPicked). Ведёт modules/sidebar.js (onPick).
 *
 * Длинные имена переносятся на вторую строку, а не обрезаются
 * (SidebarModel::nameHtml — места переноса после «_», «-», «.», «/»).
 *
 * Папки статусов (с 06.12.2026): общие для всех в панели, лежат на сервере
 * (StatusFoldersStore). У папки может быть свой значок (<symbol id="sb-fi-*">
 * ниже) и цвет (метка data-fcolor, цвет даёт core-mac.css из палитры --st-*).
 * Раскладку считает SidebarModel::folderLayout(), какие папки раскрыты —
 * cookie этого браузера sbOpen_<таблица> (поэтому список не прыгает после
 * загрузки), «Мелкие» выключаются cookie sbSmall=0. Строки
 * статусов те же, что без папок, — просто лежат во вложенных списках внутри
 * #sbStatuses: числа, закреплённые и поиск находят их как раньше. Правку
 * папок, меню и перетаскивание ведёт modules/sidebar-folders.js, данные —
 * modules/status-folders.js (берёт их из script#sbFoldersData).
 *
 * Вход (партиал самодостаточен, всё нормализуется здесь):
 *   $byStatus        статус => число (вся таблица, без фильтра)
 *   $totals          ['all' => число]
 *   $availableTables список таблиц
 *   $currentTable    текущая таблица
 *   $statusFolders   ['version' => int, 'folders' => [...]] (StatusFoldersStore::load)
 *
 * Наружу (для заголовка «где я» в dashboard.php): $sbLayout — раскладка.
 */
require_once __DIR__ . '/../../../includes/SidebarModel.php';
require_once __DIR__ . '/../../../includes/StatusFolders.php';
require_once __DIR__ . '/../../../includes/Utils.php'; // e(), get_param_array(), format_count()

$sbByStatus = isset($byStatus) && is_array($byStatus) ? $byStatus : array();
$sbTotal = isset($totals) && is_array($totals) && isset($totals['all']) ? (int)$totals['all'] : 0;
$sbTables = isset($availableTables) && is_array($availableTables) ? array_values($availableTables) : array();
$sbTable = isset($currentTable) && is_string($currentTable) && $currentTable !== '' ? $currentTable : 'accounts';
$sbModel = SidebarModel::statusRows($sbByStatus);
$sbTableQuery = $sbTable !== 'accounts' ? '?table=' . urlencode($sbTable) : '';

$sbPage = basename(isset($_SERVER['SCRIPT_NAME']) ? (string)$_SERVER['SCRIPT_NAME'] : 'index.php');
// Какая это страница — для sidebar.js: на главной статус фильтрует таблицу,
// в избранном и корзине ведёт на главную
$sbPageKey = $sbPage === 'favorites.php' ? 'favorites' : ($sbPage === 'trash.php' ? 'trash' : 'index');

// Какие статусы сейчас в фильтре — подсветка до запуска JS (дальше её ведёт
// sidebar.js). Только на главной: в корзине status[] — фильтр корзины.
$sbSelected = array();
$sbEmptySelected = false;
if ($sbPageKey === 'index') {
    foreach (function_exists('get_param_array') ? get_param_array('status') : array() as $sbSt) {
        $sbSelected[$sbSt] = true;
    }
    $sbEmptySelected = isset($_GET['empty_status']) && is_scalar($_GET['empty_status']) && (string)$_GET['empty_status'] !== '';
}
$sbAllActive = !$sbSelected && !$sbEmptySelected;
// Сколько выбрано и сколько в этом аккаунтов — строка «Выбрано N статусов»
// внизу колонки рисуется сразу, чтобы не появляться рывком после загрузки
$sbPickedN = count($sbSelected) + ($sbEmptySelected ? 1 : 0);
$sbPickedSum = 0;
foreach (array_keys($sbSelected) as $sbSt) {
    if (isset($sbByStatus[$sbSt]) && is_numeric($sbByStatus[$sbSt])) {
        $sbPickedSum += max(0, (int)$sbByStatus[$sbSt]);
    }
}
if ($sbEmptySelected && isset($sbByStatus['']) && is_numeric($sbByStatus[''])) {
    $sbPickedSum += max(0, (int)$sbByStatus['']);
}

// Папки: что пришло — через тот же разбор, что сохранённое в базе (битая
// папка пропускается, а не роняет колонку)
$sbFoldersIn = isset($statusFolders) && is_array($statusFolders) ? $statusFolders : array();
$sbFolders = StatusFolders::normalize(isset($sbFoldersIn['folders']) ? $sbFoldersIn['folders'] : array(), false);
$sbFoldersVersion = isset($sbFoldersIn['version']) && is_numeric($sbFoldersIn['version']) ? max(0, (int)$sbFoldersIn['version']) : 0;
// Имя cookie — только [A-Za-z0-9_]: PHP сам меняет «.» и пробел в именах cookie
$sbOpenCookie = 'sbOpen_' . preg_replace('~[^A-Za-z0-9_]~', '_', $sbTable);
$sbOpenIds = array();
if (isset($_COOKIE[$sbOpenCookie]) && is_string($_COOKIE[$sbOpenCookie])) {
    foreach (explode(',', $_COOKIE[$sbOpenCookie]) as $sbId) {
        if (preg_match('~^[a-z0-9_-]{1,32}$~', $sbId) === 1) {
            $sbOpenIds[] = $sbId;
        }
    }
}
$sbSmallOn = !(isset($_COOKIE['sbSmall']) && $_COOKIE['sbSmall'] === '0');
$sbLayout = SidebarModel::folderLayout($sbModel['rows'], $sbFolders, $sbOpenIds, $sbSmallOn);

/** Строка статуса — одна разметка и в общем списке, и в папке. */
$sbRenderRow = function (array $sbRow) use ($sbSelected) {
    ?>
        <li class="sb-row" data-status="<?= e($sbRow['name']) ?>">
          <button type="button" class="sb-item sb-status" data-status="<?= e($sbRow['name']) ?>" style="--c: var(--st-<?= e($sbRow['color']) ?>)"<?= isset($sbSelected[$sbRow['name']]) ? ' aria-current="true"' : '' ?> title="<?= e($sbRow['name']) ?>">
            <span class="sb-mark" aria-hidden="true" title="<?= isset($sbSelected[$sbRow['name']]) ? 'Убрать из выбранных' : 'Добавить к выбранным' ?>"><span class="sb-dot"></span></span>
            <span class="sb-name"><?= SidebarModel::nameHtml($sbRow['name']) ?></span>
            <span class="sb-count status-count" data-status="<?= e($sbRow['name']) ?>"><?= format_count($sbRow['count']) ?></span>
            <span class="sb-mag" aria-hidden="true"><i style="transform: scaleX(<?= $sbRow['share'] ?>)"></i></span>
          </button>
          <button type="button" class="sb-pin" tabindex="-1" data-status="<?= e($sbRow['name']) ?>" aria-pressed="false" aria-label="Закрепить «<?= e($sbRow['name']) ?>»" title="Закрепить">
            <svg class="sb-i" aria-hidden="true"><use href="#sb-i-pin"/></svg>
          </button>
        </li>
    <?php
};

/**
 * Папка: строка (стрелка, значок, имя, сумма) и вложенный список строк.
 * Строка папки — та же остановка Tab, что статусы; стрелка — часть строки,
 * щелчок по ней только раскрывает (sidebar.js различает по .sb-fold-chev).
 */
$sbRenderFolder = function (array $sbF) use ($sbRenderRow, $sbSelected, $sbEmptySelected, $sbByStatus) {
    $sbFid = (string)$sbF['id'];
    $sbIsSmall = $sbFid === SidebarModel::SMALL_ID;
    $sbMembers = isset($sbF['statuses']) ? $sbF['statuses'] : array_map(function ($r) { return (string)$r['name']; }, $sbF['rows']);
    $sbWhole = !$sbEmptySelected && count($sbSelected) >= 2
        && SidebarModel::isWholeGroup($sbSelected, array('name' => $sbF['name'], 'statuses' => $sbMembers), $sbByStatus);
    $sbHolds = false;
    foreach ($sbF['rows'] as $sbR) {
        if (isset($sbSelected[$sbR['name']])) {
            $sbHolds = true;
        }
    }
    $sbCls = 'sb-item sb-fold' . (!$sbWhole && $sbHolds && !$sbF['open'] ? ' has-current' : '');
    // Цвет — только из списка: метку читает core-mac.css ([data-fcolor] → --st-*)
    $sbColor = !$sbIsSmall && isset($sbF['color']) && is_string($sbF['color']) && isset(StatusFolders::COLORS[$sbF['color']])
        ? $sbF['color'] : null;
    ?>
        <li class="sb-folder<?= $sbIsSmall ? ' sb-folder--small' : '' ?>" data-folder="<?= e($sbFid) ?>"<?= $sbColor !== null ? ' data-fcolor="' . e($sbColor) . '"' : '' ?>>
          <button type="button" class="<?= $sbCls ?>" data-folder="<?= e($sbFid) ?>" aria-expanded="<?= $sbF['open'] ? 'true' : 'false' ?>" aria-controls="sbFold-<?= e($sbFid) ?>"<?= $sbWhole ? ' aria-current="true"' : '' ?> title="<?= e($sbIsSmall ? 'Статусы, где 1–2 аккаунта' : $sbF['name']) ?>">
            <span class="sb-fold-chev" aria-hidden="true"><svg class="sb-i"><use href="#sb-i-chev"/></svg></span>
            <svg class="sb-i sb-fold-i" aria-hidden="true"><use href="<?= $sbIsSmall ? '#sb-i-small' : e(StatusFolders::iconHref(isset($sbF['icon']) ? $sbF['icon'] : null)) ?>"/></svg>
            <span class="sb-name"><?= SidebarModel::nameHtml((string)$sbF['name']) ?></span>
            <span class="sb-count sb-fold-count"><?= format_count($sbF['count']) ?></span>
          </button>
          <ul class="sb-list sb-fold-body" id="sbFold-<?= e($sbFid) ?>" role="group" aria-label="<?= e($sbF['name']) ?>"<?= $sbF['open'] ? '' : ' hidden' ?>>
            <?php foreach ($sbF['rows'] as $sbRow) { $sbRenderRow($sbRow); } ?>
            <?php if (!$sbF['rows']): ?>
            <li class="sb-fold-empty">Пусто</li>
            <?php endif; ?>
          </ul>
        </li>
    <?php
};
?>
<aside class="sb<?= $sbPickedN > 0 ? ' has-pick' : '' ?>" id="macSidebar" aria-label="Разделы и статусы" data-table="<?= e($sbTable) ?>" data-page="<?= e($sbPageKey) ?>">
  <svg width="0" height="0" style="position:absolute" aria-hidden="true" focusable="false">
    <defs>
      <symbol id="sb-i-inbox" viewBox="0 0 24 24"><path d="M3.5 13.5h4.6l1.4 2.5h5l1.4-2.5h4.6"/><path d="M5.6 5.5h12.8l2.1 8v4a2 2 0 0 1-2 2h-13a2 2 0 0 1-2-2v-4z"/></symbol>
      <symbol id="sb-i-star" viewBox="0 0 24 24"><path d="M12 3.6l2.6 5.3 5.8.8-4.2 4.1 1 5.8L12 16.9l-5.2 2.7 1-5.8-4.2-4.1 5.8-.8z"/></symbol>
      <symbol id="sb-i-trash" viewBox="0 0 24 24"><path d="M4.5 7h15M10 4h4M6.5 7l.9 12.2a1.5 1.5 0 0 0 1.5 1.3h6.2a1.5 1.5 0 0 0 1.5-1.3L17.5 7M10 11v6M14 11v6"/></symbol>
      <symbol id="sb-i-search" viewBox="0 0 24 24"><circle cx="11" cy="11" r="6.5"/><path d="M16 16l4.5 4.5"/></symbol>
      <symbol id="sb-i-pin" viewBox="0 0 24 24"><path d="M9 4h6l-1 5 3 3v1.5H7V12l3-3z"/><path d="M12 13.5V20"/></symbol>
      <symbol id="sb-i-db" viewBox="0 0 24 24"><ellipse cx="12" cy="6" rx="7" ry="2.8"/><path d="M5 6v12c0 1.5 3.1 2.8 7 2.8s7-1.3 7-2.8V6M5 12c0 1.5 3.1 2.8 7 2.8s7-1.3 7-2.8"/></symbol>
      <symbol id="sb-i-chev" viewBox="0 0 24 24"><path d="M7 10l5 5 5-5"/></symbol>
      <symbol id="sb-i-folder" viewBox="0 0 24 24"><path d="M3.5 7.2a2 2 0 0 1 2-2h3.8l2 2.2h7.2a2 2 0 0 1 2 2v8.4a2 2 0 0 1-2 2h-13a2 2 0 0 1-2-2z"/></symbol>
      <?php /* Значки папок (StatusFolders::ICONS). Внутренние линии — fill="none":
               у цветной папки значок слегка залит её цветом (core-mac.css), и
               незамкнутая линия иначе залилась бы треугольником. */ ?>
      <symbol id="sb-fi-star" viewBox="0 0 24 24"><path d="M12 3.6l2.6 5.3 5.8.8-4.2 4.1 1 5.8L12 16.9l-5.2 2.7 1-5.8-4.2-4.1 5.8-.8z"/></symbol>
      <symbol id="sb-fi-flag" viewBox="0 0 24 24"><path d="M5.5 4.5h11.7l-2.4 4.3 2.4 4.3H5.5z"/><path d="M5.5 3.5v17" fill="none"/></symbol>
      <symbol id="sb-fi-tag" viewBox="0 0 24 24"><path d="M3.8 11.9V5.3a1.5 1.5 0 0 1 1.5-1.5h6.6l8.1 8.1a1.5 1.5 0 0 1 0 2.1l-6.6 6.6a1.5 1.5 0 0 1-2.1 0z"/><circle cx="8.3" cy="8.3" r="1.4" fill="none"/></symbol>
      <symbol id="sb-fi-crown" viewBox="0 0 24 24"><path d="M4 8l4.3 3.8L12 5.5l3.7 6.3L20 8l-1.7 10.5H5.7z"/></symbol>
      <symbol id="sb-fi-briefcase" viewBox="0 0 24 24"><path d="M3.5 9a2 2 0 0 1 2-2h13a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2h-13a2 2 0 0 1-2-2z"/><path d="M9 7V5.5A1.5 1.5 0 0 1 10.5 4h3A1.5 1.5 0 0 1 15 5.5V7M3.5 12.8h17" fill="none"/></symbol>
      <symbol id="sb-fi-diamond" viewBox="0 0 24 24"><path d="M7 4.5h10l3.5 5L12 20 3.5 9.5z"/><path d="M3.5 9.5h17M10 4.5l-2 5 4 10.5 4-10.5-2-5" fill="none"/></symbol>
      <symbol id="sb-fi-gift" viewBox="0 0 24 24"><path d="M4.5 11.5h15v8a1 1 0 0 1-1 1h-13a1 1 0 0 1-1-1zM3.5 8h17v3.5h-17z"/><path d="M12 8v12.5M12 8c-1.2-2.6-4.8-3.4-4.8-1.3C7.2 8 9.5 8 12 8zM12 8c1.2-2.6 4.8-3.4 4.8-1.3C16.8 8 14.5 8 12 8z" fill="none"/></symbol>
      <symbol id="sb-fi-cart" viewBox="0 0 24 24"><path d="M6.4 8.5h13.6l-1.6 6.4a1.5 1.5 0 0 1-1.4 1.1H9.1a1.5 1.5 0 0 1-1.5-1.2z"/><path d="M3 4.5h2.3l1.1 4" fill="none"/><circle cx="9.5" cy="19.5" r="1.3"/><circle cx="17" cy="19.5" r="1.3"/></symbol>
      <symbol id="sb-fi-box" viewBox="0 0 24 24"><path d="M4 7.5l8-4 8 4v9l-8 4-8-4z"/><path d="M4 7.5l8 4 8-4M12 11.5v9" fill="none"/></symbol>
      <symbol id="sb-fi-sprout" viewBox="0 0 24 24"><path d="M12 13.5c-4.6 0-7-2.4-7-6.6 4.6 0 7 2.4 7 6.6zM12 11.2c0-3.8 2.3-6.1 6.6-6.1 0 3.8-2.3 6.1-6.6 6.1z"/><path d="M12 20.5v-9.3" fill="none"/></symbol>
      <symbol id="sb-fi-flame" viewBox="0 0 24 24"><path d="M12 3c.7 3.3 5.6 5.3 5.6 10.1a5.6 5.6 0 0 1-11.2 0c0-2.4 1.2-4.1 2.7-5.3.2 1.9 1 3 2.2 3.4-.4-2.8-.3-5.5.7-8.2z"/></symbol>
      <symbol id="sb-fi-bolt" viewBox="0 0 24 24"><path d="M13.5 3L5.5 13.5h6L10.5 21l8-10.5h-6z"/></symbol>
      <symbol id="sb-fi-clock" viewBox="0 0 24 24"><circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2" fill="none"/></symbol>
      <symbol id="sb-fi-calendar" viewBox="0 0 24 24"><path d="M4 6.5A1.5 1.5 0 0 1 5.5 5h13A1.5 1.5 0 0 1 20 6.5v12a1.5 1.5 0 0 1-1.5 1.5h-13A1.5 1.5 0 0 1 4 18.5z"/><path d="M4 10h16M8.5 3.5v3M15.5 3.5v3" fill="none"/></symbol>
      <symbol id="sb-fi-check" viewBox="0 0 24 24"><circle cx="12" cy="12" r="8.5"/><path d="M8.3 12.3l2.6 2.6 4.9-5.2" fill="none"/></symbol>
      <symbol id="sb-fi-shield" viewBox="0 0 24 24"><path d="M12 3.5l7 2.6v5.4c0 4.4-2.9 7.6-7 9-4.1-1.4-7-4.6-7-9V6.1z"/></symbol>
      <symbol id="sb-fi-ban" viewBox="0 0 24 24"><circle cx="12" cy="12" r="8.5"/><path d="M6 6l12 12" fill="none"/></symbol>
      <symbol id="sb-fi-warning" viewBox="0 0 24 24"><path d="M10.7 4.8a1.5 1.5 0 0 1 2.6 0l7.6 13.2a1.5 1.5 0 0 1-1.3 2.2H4.4a1.5 1.5 0 0 1-1.3-2.2z"/><path d="M12 9.5v4M12 16.9v.1" fill="none"/></symbol>
      <symbol id="sb-fi-key" viewBox="0 0 24 24"><circle cx="8" cy="15.5" r="4"/><path d="M10.9 12.6L19.5 4M16.5 7l2.5 2.5M14 9.5l2 2" fill="none"/></symbol>
      <symbol id="sb-fi-lock" viewBox="0 0 24 24"><path d="M5.5 11A1.5 1.5 0 0 1 7 9.5h10a1.5 1.5 0 0 1 1.5 1.5v8a1.5 1.5 0 0 1-1.5 1.5H7A1.5 1.5 0 0 1 5.5 19z"/><path d="M8.5 9.5V7a3.5 3.5 0 0 1 7 0v2.5" fill="none"/></symbol>
      <symbol id="sb-fi-cookie" viewBox="0 0 24 24"><path d="M20.4 12.6a8.5 8.5 0 1 1-9-9 3 3 0 0 0 3.9 3.7 3 3 0 0 0 5.1 5.3z"/><path d="M8.5 10.5v.01M11 15.2v.01M15.5 14.5v.01" fill="none"/></symbol>
      <symbol id="sb-fi-globe" viewBox="0 0 24 24"><circle cx="12" cy="12" r="8.5"/><path d="M3.5 12h17M12 3.5c2.4 2.4 3.6 5.2 3.6 8.5s-1.2 6.1-3.6 8.5c-2.4-2.4-3.6-5.2-3.6-8.5s1.2-6.1 3.6-8.5z" fill="none"/></symbol>
      <symbol id="sb-fi-phone" viewBox="0 0 24 24"><path d="M7 4.5A1.5 1.5 0 0 1 8.5 3h7A1.5 1.5 0 0 1 17 4.5v15a1.5 1.5 0 0 1-1.5 1.5h-7A1.5 1.5 0 0 1 7 19.5z"/><path d="M11 17.5h2" fill="none"/></symbol>
      <symbol id="sb-fi-mail" viewBox="0 0 24 24"><path d="M3.5 7A1.5 1.5 0 0 1 5 5.5h14A1.5 1.5 0 0 1 20.5 7v10a1.5 1.5 0 0 1-1.5 1.5H5A1.5 1.5 0 0 1 3.5 17z"/><path d="M4 7l8 6 8-6" fill="none"/></symbol>
      <symbol id="sb-fi-user" viewBox="0 0 24 24"><circle cx="12" cy="8.5" r="3.6"/><path d="M5 20a7 7 0 0 1 14 0z"/></symbol>
      <symbol id="sb-fi-users" viewBox="0 0 24 24"><circle cx="9.5" cy="9" r="3.2"/><path d="M3.5 19.5a6 6 0 0 1 12 0z"/><path d="M15.5 5.9a3.2 3.2 0 0 1 0 6.2M17.6 13.7a6 6 0 0 1 2.9 5.8" fill="none"/></symbol>
      <symbol id="sb-i-small" viewBox="0 0 24 24"><circle cx="7" cy="12" r="1.6"/><circle cx="12" cy="12" r="1.6"/><circle cx="17" cy="12" r="1.6"/></symbol>
      <symbol id="sb-i-sun" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"/><path d="M12 2.5v2M12 19.5v2M4.6 4.6L6 6M18 18l1.4 1.4M2.5 12h2M19.5 12h2M4.6 19.4L6 18M18 6l1.4-1.4"/></symbol>
      <symbol id="sb-i-moon" viewBox="0 0 24 24"><path d="M19.5 14.6A7.8 7.8 0 0 1 9.4 4.5a7.8 7.8 0 1 0 10.1 10.1z"/></symbol>
      <symbol id="sb-i-auto" viewBox="0 0 24 24"><circle cx="12" cy="12" r="8"/><path d="M12 4a8 8 0 0 1 0 16z" fill="currentColor" stroke="none"/></symbol>
    </defs>
  </svg>

  <div class="sb-top">
    <a class="sb-brand" href="index.php<?= $sbTableQuery ?>">
      <span class="sb-logo"><?= SidebarModel::brandMarkSvg('sbLogo') ?></span>
      <span class="sb-brand-name">Dashboard</span>
    </a>
  </div>

  <div class="sb-scroll" id="sbScroll">
    <nav aria-label="Разделы панели">
      <ul class="sb-list">
        <li>
          <a class="sb-item" id="sbAll" href="index.php<?= $sbTableQuery ?>"<?= $sbPage === 'index.php' && $sbAllActive ? ' aria-current="page"' : '' ?>>
            <svg class="sb-i" aria-hidden="true"><use href="#sb-i-inbox"/></svg>
            <span class="sb-name">Аккаунты</span>
            <span class="sb-count" id="sbTotal"><?= format_count($sbTotal) ?></span>
          </a>
        </li>
        <li>
          <a class="sb-item" href="favorites.php<?= $sbTableQuery ?>"<?= $sbPage === 'favorites.php' ? ' aria-current="page"' : '' ?>>
            <svg class="sb-i" aria-hidden="true"><use href="#sb-i-star"/></svg>
            <span class="sb-name">Избранное</span>
          </a>
        </li>
        <li>
          <a class="sb-item" href="trash.php<?= $sbTableQuery ?>"<?= $sbPage === 'trash.php' ? ' aria-current="page"' : '' ?>>
            <svg class="sb-i" aria-hidden="true"><use href="#sb-i-trash"/></svg>
            <span class="sb-name">Корзина</span>
          </a>
        </li>
      </ul>
    </nav>

    <?php /* Закреплённые — те же, что в списке статусов фильтра (хранятся в
             браузере на таблицу). Строки сюда копирует sidebar.js. */ ?>
    <section class="sb-section" id="sbPinnedSection" aria-labelledby="sbPinnedTitle" hidden>
      <h2 class="sb-heading" id="sbPinnedTitle">Закреплённые</h2>
      <ul class="sb-list" id="sbPinned"></ul>
    </section>

    <section class="sb-section" aria-labelledby="sbStatusesTitle">
      <div class="sb-heading-row">
        <h2 class="sb-heading" id="sbStatusesTitle">Статусы <span class="sb-heading-count"><?= format_count(count($sbModel['rows'])) ?></span></h2>
        <button type="button" class="sb-heading-btn" id="sbFoldersBtn" aria-haspopup="menu" aria-expanded="false" title="Папки статусов: создать, предложить раскладку">
          <svg class="sb-i" aria-hidden="true"><use href="#sb-i-folder"/></svg><span>Папки</span>
        </button>
      </div>
      <?php if (count($sbModel['rows']) > 8): ?>
      <label class="sb-search">
        <svg class="sb-i" aria-hidden="true"><use href="#sb-i-search"/></svg>
        <input type="search" id="sbSearch" placeholder="Найти статус" autocomplete="off" spellcheck="false" aria-label="Найти статус" aria-controls="sbStatuses">
      </label>
      <?php endif; ?>
      <ul class="sb-list" id="sbStatuses">
        <?php foreach ($sbLayout['folders'] as $sbF) { $sbRenderFolder($sbF); } ?>
        <?php foreach ($sbLayout['loose'] as $sbRow) { $sbRenderRow($sbRow); } ?>
        <?php if ($sbLayout['small'] !== null) { $sbRenderFolder($sbLayout['small']); } ?>
        <?php if ($sbModel['empty'] > 0): ?>
        <li class="sb-row sb-row--empty" data-status="">
          <button type="button" class="sb-item sb-status" data-status="" style="--c: var(--st-gray)"<?= $sbEmptySelected ? ' aria-current="true"' : '' ?>>
            <span class="sb-mark" aria-hidden="true" title="<?= $sbEmptySelected ? 'Убрать из выбранных' : 'Добавить к выбранным' ?>"><span class="sb-dot sb-dot--hollow"></span></span>
            <span class="sb-name">Без статуса</span>
            <span class="sb-count status-count" data-status="__empty__"><?= format_count($sbModel['empty']) ?></span>
          </button>
        </li>
        <?php endif; ?>
      </ul>
      <p class="sb-nothing" id="sbNothing" hidden>Такого статуса нет</p>
      <?php /* Заготовка папки — из неё sidebar-folders.js делает новую папку
               после правки (та же разметка, что выше). */ ?>
      <template id="sbFolderTpl"><?php $sbRenderFolder(array('id' => 'tpl', 'name' => '', 'statuses' => array(), 'rows' => array(), 'count' => 0, 'open' => false)); ?></template>
      <script type="application/json" id="sbFoldersData"><?= json_encode(
          array(
              'version' => $sbFoldersVersion,
              'folders' => $sbFolders,
              // Списки для окна «Значок и цвет» (sidebar-folders.js): один
              // источник — StatusFolders, парами [ключ, подпись], чтобы порядок
              // не зависел от того, как браузер обходит ключи объекта
              'icons' => array_map(null, array_keys(StatusFolders::ICONS), array_values(StatusFolders::ICONS)),
              'colors' => array_map(null, array_keys(StatusFolders::COLORS), array_values(StatusFolders::COLORS)),
          ),
          JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
      ) ?></script>
    </section>
  </div>

  <?php /* Выбрано несколько: сколько и «Сбросить». При одном выбранном здесь
           же подсказка про кружок — её показывает sidebar.js, пока человек
           ни разу им не пользовался (память браузера). Стоит под списком, а
           не над ним: появляясь, строка не сдвигает статусы под мышью. */ ?>
  <div class="sb-picked" id="sbPicked" role="status"<?= $sbPickedN >= 2 ? '' : ' hidden' ?>>
    <p class="sb-picked-text" id="sbPickedText"><?php if ($sbPickedN >= 2): ?><b><?= e(SidebarModel::pickedCaption($sbPickedN)) ?></b> <span><?= e(SidebarModel::countCaption($sbPickedSum)) ?></span><?php endif; ?></p>
    <button type="button" class="sb-picked-btn" id="sbPickedClear">Сбросить</button>
  </div>

  <div class="sb-foot">
    <?php if (count($sbTables) > 1): ?>
    <div class="dropup sb-tables">
      <button type="button" class="sb-tsel" id="sbTableSelect" data-bs-toggle="dropdown" aria-expanded="false" title="Выбор таблицы">
        <svg class="sb-i" aria-hidden="true"><use href="#sb-i-db"/></svg>
        <span class="sb-tsel-name"><?= e($sbTable) ?></span>
        <svg class="sb-i sb-i--small" aria-hidden="true"><use href="#sb-i-chev"/></svg>
      </button>
      <ul class="dropdown-menu sb-tables-menu" aria-labelledby="sbTableSelect">
        <?php foreach ($sbTables as $sbT): ?>
        <li><a class="dropdown-item<?= $sbT === $sbTable ? ' active' : '' ?>" href="?table=<?= urlencode($sbT) ?>"<?= $sbT === $sbTable ? ' aria-current="true"' : '' ?>><?= e($sbT) ?></a></li>
        <?php endforeach; ?>
      </ul>
    </div>
    <?php else: ?>
    <span class="sb-tsel sb-tsel--static"><svg class="sb-i" aria-hidden="true"><use href="#sb-i-db"/></svg><span class="sb-tsel-name"><?= e($sbTable) ?></span></span>
    <?php endif; ?>

    <?php /* Какая кнопка нажата, видно ещё до JS: скрипт в <head> ставит
             data-theme-mode на <html>, ползунок двигает CSS. */ ?>
    <div class="sb-seg" role="group" aria-label="Тема">
      <span class="sb-seg-thumb" aria-hidden="true"></span>
      <button type="button" data-theme-mode="light" aria-pressed="false" aria-label="Светлая тема" title="Светлая"><svg class="sb-i" aria-hidden="true"><use href="#sb-i-sun"/></svg></button>
      <button type="button" data-theme-mode="dark" aria-pressed="false" aria-label="Тёмная тема" title="Тёмная"><svg class="sb-i" aria-hidden="true"><use href="#sb-i-moon"/></svg></button>
      <button type="button" data-theme-mode="auto" aria-pressed="false" aria-label="Как в системе" title="Как в системе"><svg class="sb-i" aria-hidden="true"><use href="#sb-i-auto"/></svg></button>
    </div>
  </div>
</aside>
<?php /* Затемнение под шторкой (уже 1200px): щелчок закрывает. Закрыть можно и
         Esc, и кнопкой в шапке, поэтому вслух его не читаем. */ ?>
<div class="sb-scrim" id="sbScrim" hidden aria-hidden="true"></div>
