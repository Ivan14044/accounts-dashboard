<?php
// Манифест бандлов CSS/JS. Шаблон самодостаточен: не полагаемся на то, что
// контроллер уже подключил класс.
require_once __DIR__ . '/../includes/AssetBundles.php';
require_once __DIR__ . '/../includes/SidebarModel.php'; // заголовок «где я» и значок
require_once __DIR__ . '/../includes/AnimatedIcons.php'; // значки кнопок с движением
?>
<!DOCTYPE html>
<html lang="ru" data-bs-theme="light" class="mac-ui">
<head>
  <meta charset="utf-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <!-- Тема: выставляем data-bs-theme ДО отрисовки (no-flash). data-theme-mode —
       режим «светлая / тёмная / как в системе» для переключателя в колонке;
       правила те же, что resolveMode() в theme-toggle.js. -->
  <script>
    (function(){try{var d=document.documentElement,t=localStorage.getItem('dashboard-theme'),m=localStorage.getItem('dashboard-theme-mode');
      if(m!=='auto'&&m!=='light'&&m!=='dark'){m=(t==='light'||t==='dark')?t:'auto';}
      t=m!=='auto'?m:((window.matchMedia&&matchMedia('(prefers-color-scheme: dark)').matches)?'dark':'light');
      d.setAttribute('data-bs-theme',t);d.setAttribute('data-theme-mode',m);}catch(e){}})();
  </script>
  <?php /* Плавная смена страниц «Аккаунты / Избранное / Корзина» (с 05.12.2026).
           Браузер сменяет страницу мягко, только если правило объявили ОБЕ
           стороны перехода, поэтому оно здесь, а не в общем файле стилей:
           вход, журналы и карточка аккаунта открываются мгновенно, как
           раньше. Колонка стоит на месте — у неё своё имя (core-mac.css,
           раздел 8). Старые браузеры правило пропускают. */ ?>
  <style>@view-transition { navigation: auto; } @media (prefers-reduced-motion: reduce) { @view-transition { navigation: none; } }</style>
  <?php /* Скрытые карточки — ДО первой отрисовки.
           cards-hide-sync.js подключён с defer и прячет их уже после того, как
           браузер показал страницу: карточка мелькала и исчезала, а всё ниже неё
           (фильтры, таблица) подпрыгивало. На телефоне карточки идут по одной в
           ряд, и прыжок был на всю её высоту — замер 2026-09-26: сдвиг вёрстки
           0,07 при загрузке. Здесь только временный <style> по тому же списку из
           localStorage; как только defer-скрипты отработали и повесили своё
           скрытие, стиль снимается — иначе он мешал бы вернуть карточку из
           настроек. Логика «что скрыто» по-прежнему целиком в cards-hide-sync.js. */ ?>
  <script>
    (function(){try{var a=JSON.parse(localStorage.getItem('dashboard_hidden_cards')||'[]');
      if(!Array.isArray(a)||!a.length)return;
      var css=a.map(function(id){
        var key=String(id).replace(/["\\]/g,'\\$&');
        return '.stat-card[data-card="'+key+'"],.stat-card[data-card-legacy="'+key+'"]';
      }).join(',')+'{display:none!important}';
      var s=document.createElement('style');s.id='preHiddenCards';s.textContent=css;document.head.appendChild(s);
      document.addEventListener('DOMContentLoaded',function(){s.remove();});}catch(e){}})();
  </script>
  <?php /* Свёрнутые карточки статусов — тоже ДО первой отрисовки, по той же
           причине: иначе на каждой загрузке экран карточек показывался и
           схлопывался, а фильтры и таблица прыгали вверх. Класс на <html>
           прячет карточки и переключает надпись кнопки через CSS; остальное —
           modules/status-cards-toggle.js. Ключ = LS_KEY_STATUS_CARDS_COLLAPSED. */ ?>
  <script>
    (function(){try{if(localStorage.getItem('dashboard_status_cards_collapsed_v1')==='1'){document.documentElement.classList.add('status-cards-collapsed');}}catch(e){}})();
  </script>
  <meta http-equiv="Cache-Control" content="no-cache, no-store, must-revalidate">
  <meta http-equiv="Pragma" content="no-cache">
  <meta http-equiv="Expires" content="0">
  <title>Accounts Dashboard</title>
  <link rel="icon" type="image/svg+xml" href="assets/favicon.svg">
  <link rel="alternate icon" href="assets/favicon.svg">
  <link href="assets/vendor/bootstrap/bootstrap.min.css" rel="stylesheet">
  <link href="assets/vendor/fontawesome/css/all.min.css" rel="stylesheet">
  <!-- Свой CSS: один бандл, если он собран, иначе исходные core-*.css (см. AssetBundles) -->
<?= AssetBundles::tags('core.css') ?>
  <!-- Скрипты подключены в конце body; preload даёт браузеру начать качать их сразу -->
  <link rel="preload" href="<?= AssetBundles::preloadHref('dashboard.sync.js', 'assets/js/dashboard-init.js') ?>" as="script">













  <!-- cards-hide-sync.js перенесён в конец body (defer) — убрали блокировку парсинга HTML -->

  <style>
    /* ================================================================
       DASHBOARD-SPECIFIC STYLES
       Only styles unique to the dashboard page.
       All base/component styles live in assets/css/core-*.css
       ================================================================ */

    /* ── Performance: Low-end devices ── */
    .low-end-device * { animation-duration: 0.01ms !important; transition-duration: 0.01ms !important; }
    @media (prefers-reduced-motion: reduce) {
      *, *::before, *::after { animation-duration: 0.01ms !important; transition-duration: 0.01ms !important; }
    }

    /* ── Stat card per-type accent bars (solid, семантика — без градиентов) ── */
    .stat-card[data-card="total"]::before             { background: var(--primary-500); }
    .stat-card[data-card="custom:email_twofa"]::before { background: var(--primary-500); }
    .stat-card[data-status="INVALID_EMAIL"]::before    { background: var(--danger-500); }
    .stat-card[data-status="NEW_TAR"]::before          { background: var(--success-500); }
    .stat-card[data-card="empty_status"]::before       { background: var(--warning-500); }
    .stat-card[data-card^="custom:"][style*="--card-color"]::before {
      background: var(--card-color);
    }

    /* ── Окно своей карточки: статусы галочками (с 06.12.2026) ──
       Раньше здесь был <select multiple> на пять строк: выбрать несколько
       статусов можно было только Ctrl/Cmd-щелчком, а выбранные Хром красил
       системным синим. Логика — initStatusChecklist() в custom-cards.js. */
    #customCardModal .cc-statuses { border: 0; margin: 0; padding: 0; min-width: 0; }
    #customCardModal .cc-statuses__list {
      max-height: 232px;
      overflow-y: auto;
      overscroll-behavior: contain;
      margin-top: 6px;
      padding: 4px;
      border: 1px solid var(--mac-sep, var(--gray-200));
      border-radius: 10px;
    }
    #customCardModal .cc-statuses__item {
      display: flex; align-items: center; gap: 10px;
      margin: 0; padding: 6px 8px; border-radius: 6px;
      font-size: 0.875rem; cursor: pointer;
    }
    #customCardModal .cc-statuses__item[hidden] { display: none; }
    #customCardModal .cc-statuses__item:hover { background: var(--mac-fill-2, var(--gray-50)); }
    #customCardModal .cc-statuses__item .form-check-input { flex: 0 0 auto; margin: 0; }
    #customCardModal .cc-statuses__name { flex: 1 1 auto; min-width: 0; overflow-wrap: anywhere; }
    #customCardModal .cc-statuses__count { color: var(--mac-ink-2, var(--gray-500)); font-variant-numeric: tabular-nums; }
    #customCardModal .cc-statuses__empty { margin: 6px 8px; font-size: 0.8125rem; color: var(--mac-ink-2, var(--gray-500)); }
    #customCardModal .cc-statuses__foot {
      display: flex; align-items: baseline; justify-content: space-between; gap: 8px;
      margin-top: 6px; font-size: 0.8125rem; color: var(--mac-ink-2, var(--gray-500));
    }
    /* Не .btn: тёмная тема даёт любой .btn фон и рамку (core-dark.css), а
       телефонный слой — рамку и высоту 44px; здесь нужна тихая ссылка. */
    #customCardModal .cc-statuses__clear {
      padding: 0; border: 0; background: none; font: inherit; cursor: pointer;
      color: var(--mac-ink, inherit); text-decoration: underline; text-underline-offset: 2px;
    }
    #customCardModal .cc-statuses__clear[hidden] { display: none; }
    /* «Взять статусы из папки» (с 06.12.2026): видно, только если папки есть */
    #customCardModal .cc-folder { margin-bottom: 8px; }
    #customCardModal .cc-folder[hidden] { display: none; }
    #customCardModal .cc-folder__note { margin: 4px 0 0; font-size: 0.8125rem; color: var(--mac-ink-2, var(--gray-500)); }
    #customCardModal .cc-folder__note[hidden] { display: none; }
    #customCardModal .cc-statuses__clear:focus-visible { outline: 2px solid var(--mac-accent, currentColor); outline-offset: 2px; border-radius: 4px; }
    @media (pointer: coarse) {
      #customCardModal .cc-statuses__item { min-height: 44px; }
      #customCardModal .cc-statuses__clear { min-height: 44px; padding: 0 4px; }
    }

    /* ── Dropdown checkbox items (status, currency, geo, etc.) ── */
    .status-dropdown-menu,
    .currency-dropdown-menu,
    .geo-dropdown-menu,
    .status-rk-dropdown-menu,
    .status-marketplace-dropdown-menu {
      box-shadow: 0 4px 20px rgba(0, 0, 0, 0.12);
      border: 1px solid var(--gray-200);
      border-radius: 12px;
      padding: 0.5rem;
    }

    .status-checkbox-item,
    .currency-item,
    .geo-item,
    .status-rk-item,
    .status-marketplace-item {
      padding: 8px 12px;
      margin: 1px 0;
      border-radius: 6px;
      transition: background-color 150ms ease;
      cursor: pointer;
      min-height: 36px;
      display: flex;
      align-items: center;
      color: var(--gray-900);
    }
    .status-checkbox-item:hover,
    .currency-item:hover,
    .geo-item:hover,
    .status-rk-item:hover,
    .status-marketplace-item:hover {
      background-color: var(--gray-50);
    }

    /* Dropdown badges always indigo */
    .status-checkbox-item .badge,
    .status-checkbox-item .status-count,
    .currency-item .badge,
    .geo-item .badge,
    .status-rk-item .badge,
    .status-marketplace-item .badge {
      background-color: var(--primary-600, #4f46e5) !important;
      color: white !important;
      font-size: 0.7rem;
      padding: 0.15rem 0.4rem;
      border-radius: 10px;
      min-width: 20px;
      text-align: center;
    }

    .status-checkbox-item .form-check-input {
      cursor: pointer;
      margin-right: 10px;
      margin-left: 0;
      flex-shrink: 0;
      width: 16px;
      height: 16px;
    }
    .status-checkbox-item .form-check-label {
      cursor: pointer;
      user-select: none;
      font-size: 0.875rem;
      flex: 1;
      line-height: 1.3;
      color: var(--gray-900);
    }
    .status-checkbox-item .form-check-input:checked ~ .form-check-label {
      font-weight: 500;
      color: var(--primary-600);
    }

    /* Dropdown button unified style */
    #statusDropdown, #currencyDropdown, #geoDropdown, #statusRkDropdown, #statusMarketplaceDropdown {
      min-height: 31px;
      border-color: var(--gray-300);
      font-size: 0.875rem;
      color: var(--gray-900);
    }

    .currency-item label, .geo-item label, .status-rk-item label, .status-marketplace-item label {
      cursor: pointer; user-select: none; font-size: 0.875rem; color: var(--gray-900);
    }

    .currency-item.active, .geo-item.active, .status-rk-item.active, .status-marketplace-item.active {
      background-color: rgba(37, 99, 235, 0.08);
      font-weight: 500;
    }

    /* Scrollbar for dropdown */
    .status-dropdown-menu::-webkit-scrollbar { width: 5px; }
    .status-dropdown-menu::-webkit-scrollbar-track { background: var(--gray-50); border-radius: 3px; }
    .status-dropdown-menu::-webkit-scrollbar-thumb { background: var(--gray-300); border-radius: 3px; }
    .status-dropdown-menu::-webkit-scrollbar-thumb:hover { background: var(--gray-400); }

    /* ── Password field ── */
    .pw-mask { display: flex; align-items: center; gap: var(--space-2); }
    .pw-dots { letter-spacing: 0.1em; font-weight: 600; color: var(--gray-500); }
    .pw-text:empty::before { content: '(пусто)'; color: var(--gray-400); font-style: italic; }

    /* .cha-copy — «Копировать» из плавающей панели ячейки: выглядит так же, как
       соседние кнопки. Прозрачности 0.6 у неё нет — панель и так видна только
       под курсором. */
    .pw-toggle, .pw-edit, .cha-copy {
      border: 1px solid var(--gray-300);
      background: var(--gray-50);
      padding: 2px 6px;
      border-radius: 6px;
      cursor: pointer;
      color: var(--gray-500);
      font-size: 0.875rem;
      opacity: 0.6;
    }
    .pw-mask:hover .pw-toggle, .pw-mask:hover .pw-edit { opacity: 1; }
    .cha-copy { opacity: 1; }
    .cha-copy:hover { background: var(--primary-50); color: var(--primary-600); border-color: var(--primary-300); }
    .pw-toggle:hover { background: var(--primary-50); color: var(--primary-600); border-color: var(--primary-300); }
    .pw-edit:hover   { background: var(--success-50); color: var(--success-600); border-color: var(--success-500); }

    /* ── Editable fields ── */
    .editable-field-wrap { display: flex; align-items: center; gap: var(--space-2); }
    .field-edit-btn {
      border: 1px solid var(--gray-300);
      background: var(--gray-50);
      padding: 2px 6px;
      border-radius: 6px;
      cursor: pointer;
      color: var(--gray-500);
      font-size: 0.875rem;
      opacity: 0.5;
    }
    .editable-field-wrap:hover .field-edit-btn { opacity: 1; }
    .field-edit-btn:hover { background: var(--success-50); color: var(--success-600); border-color: var(--success-500); }

    .copy-btn {
      border: none;
      background: rgba(37, 99, 235, 0.08);
      color: var(--primary-600);
      padding: 2px 6px;
      border-radius: 6px;
      font-size: 0.75rem;
      cursor: pointer;
    }
    .copy-btn:hover { background: rgba(37, 99, 235, 0.15); }

    .truncate { max-width: 200px; display: inline-block; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; cursor: pointer; }
    .truncate:hover { color: var(--primary-600); }

    /* ── Selected rows ── */
    .table tbody tr[data-id] { cursor: pointer; }
    .table tbody tr[data-id]:hover:not(.row-selected) { background: var(--gray-100) !important; }
    .table tbody tr[data-id].row-selected { background-color: var(--primary-50) !important; border-left: 4px solid var(--primary-600) !important; }
    .table tbody tr[data-id].row-selected td { background-color: var(--primary-50) !important; }
    .table tbody tr[data-id].row-selected:hover { background-color: var(--primary-100) !important; }
    .table tbody tr[data-id].row-selected:hover td { background-color: var(--primary-100) !important; }

    /* ── Compact filters ── */
    .filters-compact .card-body { padding: 0.75rem; }
    .filters-compact .row { --bs-gutter-x: 0.75rem; --bs-gutter-y: 0.5rem; }
    .filters-compact .form-label { font-size: 0.75rem; margin-bottom: 0.125rem; font-weight: 500; }
    .filters-compact .form-control, .filters-compact .form-select { padding: 0.25rem 0.5rem; font-size: 0.8125rem; }
    .filters-compact .btn-sm { padding: 0.25rem 0.5rem; font-size: 0.75rem; }

    /* ── Loading overlays ── */
    .loading-overlay {
      position: absolute; inset: 0;
      display: flex; align-items: center; justify-content: center;
      background: rgba(255,255,255,0.92);
      z-index: 1000;
      opacity: 0; pointer-events: none;
      transition: opacity 300ms ease;
    }
    .loading-overlay.show { opacity: 1; pointer-events: all; }
    .loading-overlay .loader { width: 48px; height: 48px; }
    .loading-overlay .loading-text { font-size: 0.875rem; color: var(--gray-600); margin-top: 0.5rem; }

    .stats-loading-overlay { display: none !important; }

    .force-hidden { display: none !important; visibility: hidden !important; }

    /* ── Scroll-to-top ── */
    .scroll-to-top {
      position: fixed; bottom: 2rem; right: 2rem;
      width: 3rem; height: 3rem;
      background: var(--primary-600);
      color: white; border: none; border-radius: 50%;
      box-shadow: 0 4px 16px rgba(37, 99, 235, 0.28);
      cursor: pointer; z-index: 1000;
      opacity: 0; visibility: hidden; transform: translateY(20px);
      transition: opacity 180ms ease, transform 180ms ease, visibility 180ms ease;
      display: flex; align-items: center; justify-content: center;
      font-size: 1.125rem;
    }
    .scroll-to-top.show { opacity: 1; visibility: visible; transform: translateY(0); }
    /* Раскрытый выпадающий список лежит на кнопке — она уходит, как без
       прокрутки (класс ставит modules/selection-dock.js) */
    .scroll-to-top.show.is-yielding { opacity: 0; visibility: hidden; transform: translateY(20px); pointer-events: none; }
    .scroll-to-top:hover { background: var(--primary-700); transform: translateY(-2px); box-shadow: 0 8px 24px rgba(37, 99, 235, 0.36); }

    /* ── Page loader ── */
    .page-loader {
      position: fixed; inset: 0;
      background: var(--bg-primary);
      z-index: 9999;
      display: flex; align-items: center; justify-content: center;
      transition: opacity 40ms ease-out, visibility 40ms;
    }
    .page-loader.hidden { opacity: 0; visibility: hidden; pointer-events: none; }
    .page-loader .middle { position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%); }

    /* ── Textarea inside table ── */
    #accountsTable td textarea { min-height: 80px; font-family: var(--font-family-mono); font-size: 0.875rem; }

    /* ── Responsive ── */
    @media (max-width: 768px) {
      .scroll-to-top { bottom: 1rem; right: 1rem; width: 2.5rem; height: 2.5rem; font-size: 1rem; }
    }
  </style>
</head>
<body>
<div class="mac-wall" aria-hidden="true"></div>
  <?php /* Боковая колонка «как Почта на Маке» — видна только от 1200px (core-mac.css) */ ?>
  <?php include __DIR__ . '/partials/dashboard/sidebar.php'; ?>
  <!-- Прелоадер страницы -->
  <div class="page-loader" id="pageLoader" role="status" aria-live="polite">
    <div class="middle">
      <span class="ring-loader ring-loader--lg" aria-hidden="true"><i></i><i></i><i></i><i></i></span>
      <span class="ring-loader-text">
        <span class="ring-loader-title">Открываем панель</span>
        <span class="ring-loader-sub">Загружаем аккаунты и счётчики</span>
      </span>
    </div>
  </div>
  <!-- Современный хедер -->
  <?php include __DIR__ . '/partials/dashboard/header.php'; ?>

  <!-- Основной контент -->
  <main class="container-fluid">
    <?php
    /*
     * Сообщение об ошибке прошлого действия.
     *
     * DashboardController кладёт его в сессию в двух местах (протухший CSRF при
     * клике по кастомной карточке и сбой массовой смены статуса), но до
     * 2026-08-10 его НИКТО не читал: grep по всему проекту находил только записи.
     * То есть массовая смена статуса могла упасть, а пользователь видел обычную
     * страницу и думал, что всё применилось.
     * Показываем один раз и сразу забываем — это flash-сообщение.
     */
    if (!empty($_SESSION['error_message'])):
        $dashboardFlashError = $_SESSION['error_message'];
        unset($_SESSION['error_message']);
    ?>
      <div class="alert alert-danger shadow-sm rounded-xl" role="alert">
        <i class="fas fa-triangle-exclamation me-2"></i><?= e($dashboardFlashError) ?>
      </div>
    <?php endif; ?>

    <?php
    // Сколько карточек статусов нарисует stats-cards.php (пустой статус там
    // пропускается). Нет ни одной — кнопке «Свернуть» нечего сворачивать.
    $statusCardsCount = 0;
    foreach ((isset($byStatus) && is_array($byStatus) ? $byStatus : array()) as $stName => $stCnt) {
        if ($stName !== '' && $stName !== null) {
            $statusCardsCount++;
        }
    }
    ?>
    <?php
    // Заголовок «где я» для широкого экрана (виден от 1200px, core-mac.css):
    // выбранный статус и число в нём, как имя ящика в «Почте». После
    // обновления таблицы его переписывает modules/sidebar.js тем же правилом.
    $viewStatuses = function_exists('get_param_array') ? get_param_array('status') : array();
    $viewEmpty = isset($_GET['empty_status']) && is_scalar($_GET['empty_status']) && (string)$_GET['empty_status'] !== '';
    $view = SidebarModel::viewTitle(
        $viewStatuses,
        $viewEmpty,
        isset($byStatus) && is_array($byStatus) ? $byStatus : array(),
        isset($totals['all']) ? $totals['all'] : null,
        // Папки — из раскладки колонки (sidebar.php выше): выбрана вся папка — её имя
        isset($sbLayout) && is_array($sbLayout) ? SidebarModel::titleGroups($sbLayout) : array()
    );
    ?>
    <section class="workspace-intro" aria-labelledby="workspaceTitle">
      <div><p class="workspace-eyebrow"><span class="wt-default">Рабочее пространство</span><span class="wt-view" id="viewCaption"><?= e(SidebarModel::countCaption($view['count'])) ?></span></p><h1 id="workspaceTitle"><span class="wt-default">Аккаунты</span><span class="wt-view" id="viewTitle" title="<?= e($view['title']) ?>"><?= e($view['title']) ?></span></h1></div>
      <div class="workspace-intro-aside">
        <p class="workspace-description">Обзор базы и управление аккаунтами</p>
        <?php if ($statusCardsCount > 0): ?>
        <?php /* Обе надписи в разметке: какая видна, решает класс на <html> из
                 скрипта в <head>, так что до запуска JS надпись уже верная.
                 aria-expanded и число уточняет modules/status-cards-toggle.js
                 (вычитает карточки, скрытые пользователем). */ ?>
        <button type="button" class="status-cards-toggle" id="statusCardsToggle" aria-controls="statsRow" aria-expanded="true" title="Свернуть карточки статусов">
          <i class="fas fa-chevron-up status-cards-toggle-icon" aria-hidden="true"></i>
          <?php /* -long/-short: на телефоне полная надпись рядом с заголовком
                   не влезала и давала прокрутку вбок (замер на 375px). */ ?>
          <span class="status-cards-toggle-open">Свернуть<span class="status-cards-toggle-long"> статусы</span></span>
          <span class="status-cards-toggle-closed"><span class="status-cards-toggle-long">Показать статусы</span><span class="status-cards-toggle-short">Статусы</span> <span class="status-cards-toggle-count"><?= number_format($statusCardsCount) ?></span></span>
        </button>
        <?php endif; ?>
      </div>
    </section>
    <!-- Статистические карточки -->
    <?php include __DIR__ . '/partials/dashboard/stats-cards.php'; ?>
    


  <!-- Фильтры (Современный дизайн) -->
  <?php include __DIR__ . '/partials/dashboard/filters.php'; ?>

    <!-- Панель инструментов — один ряд -->
    <div class="toolbar">
      <h2 class="toolbar-title">Управление аккаунтами</h2>

      <?php /* Две осознанные строки вместо переноса «как получится».
               Сверху — название раздела и действия, которые доступны всегда
               (добавить, проверить, перенести). Снизу — состояние выбора и
               кнопки, которые без выбора неактивны: они относятся к выделенным
               строкам, поэтому стоят рядом со счётчиком, а не вперемешку с
               главными действиями. Раньше счётчик «Выбрано» уезжал один на
               вторую строку, и половина панели пустовала. */ ?>

      <div class="toolbar-actions__main">
        <?php /* Обёртки .toolbar-capsule и .toolbar-history — только для вида
                 «как Почта на Маке» от 1200px (капсула и группа справа). Ниже
                 у них display: contents, и кнопки раскладываются как прямые
                 дети ряда, ровно как раньше (стережёт test_toolbar_dock.php).
                 title у каждой кнопки: на узком окне в капсуле остаются значки. */ ?>
        <button class="btn btn-sm btn-primary" id="addAccountBtn" data-bs-toggle="modal" data-bs-target="#addAccountModal" title="Добавить аккаунты">
          <?= AnimatedIcons::html('plus') ?> Добавить аккаунт
        </button>
        <div class="toolbar-capsule">
        <button class="btn btn-sm btn-outline-primary" id="validateAccountsBtn" disabled title="Проверка аккаунтов на валидность (check.fb.tools)">
          <?= AnimatedIcons::html('check-check') ?> Проверка на валидность
        </button>
        <button class="btn btn-sm btn-outline-secondary" id="transferAccountsBtn" title="Массовый перенос аккаунтов в другой статус">
          <?= AnimatedIcons::html('transfer') ?> Перенос
        </button>
        <button class="btn btn-sm btn-outline-secondary" id="findByListBtn" type="button"
                data-bs-toggle="modal" data-bs-target="#findByListModal"
                title="Вставить список логинов, почт или ссылок — найти и отметить эти аккаунты">
          <?= AnimatedIcons::html('clipboard-check') ?> Найти по списку
        </button>
        </div>
        <div class="toolbar-history">
        <button class="btn btn-sm btn-outline-warning" id="undoLastActionBtn" style="display: none;" disabled title="Отменить последнее действие">
          <?= AnimatedIcons::html('undo') ?> Отменить последнее
        </button>
        <button class="btn btn-sm btn-outline-secondary" id="actionJournalBtn" type="button"
                aria-controls="actionJournal" title="Последние операции — любую можно отменить">
          <?= AnimatedIcons::html('history') ?> Журнал
        </button>
        </div>
      </div>

      <?php /* От 1200px эта строка — стеклянная панель у нижнего края, которая
               выезжает по body.has-selection (тот же класс двигает её на
               телефоне, core-touch.css). Порядок: самое частое первым,
               удаление — последним и отдельно. */ ?>
      <div class="toolbar-row toolbar-row--selection" role="group" aria-label="Действия с выбранными">
      <div class="toolbar-selected" id="toolbarSelected">
        <span class="toolbar-selected__label">Выбрано:</span>
        <span class="toolbar-selected__count" id="selectedCount">0</span>
        <button class="btn btn-sm btn-outline-dark toolbar-selected__clear" id="clearAllSelectedBtn" style="display: none;" aria-label="Снять выбор" title="Снять выбор">
          <?= AnimatedIcons::html('x') ?> Сбросить
        </button>
      </div>

      <div class="toolbar-actions__bulk">
        <button class="btn btn-sm btn-outline-secondary" id="changeStatusSelected" disabled>
          <?= AnimatedIcons::html('tag') ?> Статус
        </button>
        <button class="btn btn-sm btn-outline-secondary" id="bulkEditFieldBtn" disabled>
          <?= AnimatedIcons::html('square-pen') ?> Поле
        </button>
        <span class="toolbar-bulk-sep" aria-hidden="true"></span>
        <button class="btn btn-sm btn-outline-secondary" id="exportSelectedCsv" disabled>
          <?= AnimatedIcons::html('file-sheet') ?> CSV
        </button>
        <button class="btn btn-sm btn-outline-secondary" id="exportSelectedTxt" disabled>
          <?= AnimatedIcons::html('file-text') ?> TXT
        </button>
        <span class="toolbar-bulk-sep" aria-hidden="true"></span>
        <button class="btn btn-sm btn-outline-danger" id="deleteSelected" disabled>
          <?= AnimatedIcons::html('trash') ?> Удалить
        </button>
      </div>
      </div><!-- /.toolbar-row--selection -->

    </div>

  <!-- Таблица -->
  <?php include __DIR__ . '/partials/table/table.php'; ?>
  </main>

  <!-- Кнопка "Наверх" -->
  <button id="scrollToTop" class="scroll-to-top" title="Наверх">
    <i class="fas fa-chevron-up"></i>
  </button>

<!-- Модалка полного значения -->
<div class="modal fade" id="cellModal" tabindex="-1" aria-labelledby="cellModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="cellModalTitle">Полное значение</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Закрыть"></button>
      </div>
      <div class="modal-body">
        <pre class="mono bg-light p-3 rounded" id="cellModalBody" 
             style="white-space: pre-wrap; word-break: break-word;">—</pre>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" id="cellCopyBtn">
          <i class="fas fa-copy me-2"></i>Скопировать
        </button>
        <button type="button" class="btn btn-primary" data-bs-dismiss="modal">Закрыть</button>
      </div>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/partials/dashboard/modals/settings-modal.php'; ?>

<!-- Модалка подтверждения удаления -->
<div class="modal fade" id="deleteConfirmModal" tabindex="-1" aria-labelledby="deleteConfirmTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title text-danger" id="deleteConfirmTitle">
          <i class="fas fa-exclamation-triangle me-2"></i>Подтверждение удаления
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Закрыть"></button>
      </div>
      <div class="modal-body">
        <p>Вы действительно хотите удалить <strong id="deleteCount">0</strong> выбранных аккаунтов?</p>
        <p class="text-muted small">Это действие нельзя отменить.</p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
        <button type="button" class="btn btn-danger" id="confirmDelete">
          <i class="fas fa-trash me-2"></i>Удалить
        </button>
      </div>
    </div>
  </div>
</div>

<!-- Модальное окно добавления аккаунта -->
<div class="modal fade" id="addAccountModal" tabindex="-1" aria-labelledby="addAccountTitle" aria-hidden="true">
  <?php /* Порядок (с 06.12.2026): сначала файл, потом что делать с дублями,
           инструкция — свёрнутой в конце. До этого окно открывалось
           инструкцией на весь первый экран телефона, выбор файла был ниже,
           оранжевой была вспомогательная «Скачать шаблон», а системный выбор
           файла писал по-английски «Choose File / No file chosen» (так его
           рисует браузер на английском). Теперь само поле выбора спрятано, а
           нажимается подпись-кнопка «Выбрать файл»; имя файла пишет
           dashboard-upload.js в #accountsFileName (и стирает при сбросе
           формы). Поле #accountsFile осталось тем же — на нём держится
           загрузка (tests/test_upload_dom_contract.php, test_lazy_upload.js). */ ?>
  <style>
    #addAccountModal .add-acc-file__row { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; }
    #addAccountModal .add-acc-file__pick { margin: 0; cursor: pointer; }
    #addAccountModal .add-acc-file__input:focus-visible + .add-acc-file__pick { box-shadow: var(--shadow-focus); }
    #addAccountModal .add-acc-file__name { min-width: 0; flex: 1 1 160px; overflow-wrap: anywhere; font-weight: 600; color: var(--mac-ink, inherit); }
    #addAccountModal .add-acc-file__name.is-empty { font-weight: 400; color: var(--mac-ink-2, inherit); }
    #addAccountModal .add-acc-file__tpl { margin-left: auto; }
    #addAccountModal .add-acc-help { margin-top: 4px; padding: 10px 14px; border-radius: 10px; background: var(--mac-fill-2, transparent); }
    #addAccountModal .add-acc-help > summary { cursor: pointer; font-weight: 600; }
    #addAccountModal .add-acc-help[open] > summary { margin-bottom: 8px; }
    #addAccountModal .add-acc-help ol { margin: 0; padding-left: 1.25rem; }
    #addAccountModal .add-acc-help__tip { margin: 8px 0 0; font-size: 13px; color: var(--mac-ink-2, inherit); }
    @media (max-width: 575.98px) {
      #addAccountModal .add-acc-file__tpl { margin-left: 0; }
    }
  </style>
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="addAccountTitle">
          <i class="fas fa-plus-circle me-2" aria-hidden="true"></i>Добавить аккаунты из файла
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Закрыть"></button>
      </div>
      <div class="modal-body">
        <div id="addAccountErrors" class="alert alert-danger d-none" role="alert"></div>
        <div id="addAccountSuccess" class="alert alert-success d-none" role="alert"></div>

        <form id="uploadAccountsForm" method="POST" enctype="multipart/form-data" action="import_accounts.php" onsubmit="return false;">
          <?php 
          require_once __DIR__ . '/../auth.php';
          $csrfToken = getCsrfToken();
          ?>
          <input type="hidden" name="csrf" value="<?= e($csrfToken) ?>">
          <input type="hidden" name="format" value="csv">

          <div class="mb-4 add-acc-file">
            <div class="form-label fw-semibold" id="accountsFileLabel">Файл с аккаунтами</div>
            <div class="add-acc-file__row">
              <input
                type="file"
                class="visually-hidden add-acc-file__input"
                id="accountsFile"
                name="import_file"
                accept=".csv,.txt"
                aria-labelledby="accountsFileLabel accountsFileName"
                aria-describedby="accountsFileHelp"
                required
              >
              <label for="accountsFile" class="btn btn-outline-secondary add-acc-file__pick">
                <i class="fas fa-file-csv me-2" aria-hidden="true"></i>Выбрать файл
              </label>
              <span class="add-acc-file__name is-empty" id="accountsFileName" aria-live="polite">Файл не выбран</span>
              <a href="download_account_template.php" class="btn btn-sm btn-outline-secondary add-acc-file__tpl" id="downloadTemplateBtn">
                <i class="fas fa-download me-1" aria-hidden="true"></i>Скачать шаблон CSV
              </a>
            </div>
            <div class="form-text" id="accountsFileHelp">
              CSV или TXT, до 20 МБ. Обязательные колонки — <strong>login</strong> и <strong>status</strong>.
            </div>
          </div>

          <?php
          /*
           * Выбор действия при дубликатах.
           *
           * До 2026-08-10 здесь стояло скрытое поле duplicate_action="skip", и
           * пользователь не мог выбрать ничего: бэкенд поддерживал три режима, а
           * интерфейс жёстко слал один. Полноценные радиокнопки при этом лежали в
           * отдельном партиале modals/add-account-modal.php, который не был
           * подключён ниоткуда, — правка той копии ничего не меняла для
           * пользователя. Партиал удалён (восстанавливается из истории git),
           * чтобы копия формы не расходилась с этой снова.
           *
           * «Пропустить» остаётся значением по умолчанию как самое безопасное:
           * оно ничего не перезаписывает. Для «Обновить» модуль загрузки
           * спрашивает подтверждение — импорт НЕ пишет в журнал отмены, откатить
           * перезапись нечем.
           *
           * Инвариант стережёт tests/test_import_duplicate_action_ui.php.
           */
          ?>
          <div class="mb-3">
            <label class="form-label fw-semibold">
              <i class="fas fa-copy me-2"></i>
              Если аккаунт из файла уже есть в базе:
            </label>

            <div class="form-check">
              <input class="form-check-input" type="radio" name="duplicate_action" id="dupSkip" value="skip" checked>
              <label class="form-check-label" for="dupSkip">
                <strong>Пропустить</strong> — не трогать существующий аккаунт (рекомендуется)
              </label>
            </div>

            <div class="form-check">
              <input class="form-check-input" type="radio" name="duplicate_action" id="dupUpdate" value="update">
              <label class="form-check-label" for="dupUpdate">
                <strong>Обновить</strong> — записать в существующий аккаунт значения из файла
              </label>
            </div>

            <div class="form-check">
              <input class="form-check-input" type="radio" name="duplicate_action" id="dupError" value="error">
              <label class="form-check-label" for="dupError">
                <strong>Показать ошибку</strong> — ничего не менять и перечислить дубликаты
              </label>
            </div>

            <div class="form-text mt-2">
              <i class="fas fa-info-circle me-1"></i>
              Дубликаты ищутся по <code>login</code>, а также по <code>id_soc_account</code>,
              ID профиля в <code>social_url</code> и <code>c_user</code> из cookies.
              При «Обновить» меняются только колонки, заполненные в файле: пустая ячейка
              означает «не трогать это поле», а не «очистить». Отменить импорт нельзя —
              он не попадает в журнал отмены.
            </div>
          </div>

          <details class="add-acc-help mb-3">
            <summary>Как подготовить файл</summary>
            <ol>
              <li>Скачайте шаблон — кнопка «Скачать шаблон CSV» выше.</li>
              <li>Откройте его в Excel, Google Sheets или текстовом редакторе.</li>
              <li>Заполните аккаунты: <strong>login</strong> и <strong>status</strong> обязательны,
                остальные колонки — по необходимости.</li>
              <li>Выберите, что делать с аккаунтами, которые уже есть в базе.</li>
              <li>Сохраните файл в формате CSV и выберите его выше.</li>
            </ol>
            <p class="add-acc-help__tip">
              <i class="fas fa-lightbulb me-1" aria-hidden="true"></i>
              Большой файл (больше 500 строк) может загружаться несколько минут — дождитесь конца.
            </p>
          </details>

          <?php
          /*
           * Предпросмотр выбранного файла и прогресс импорта.
           *
           * Разметку сюда перенесли 2026-08-10. До этого она существовала только
           * в неподключённом партиале modals/add-account-modal.php, то есть на
           * странице её не было вовсе: dashboard-upload.js искал эти элементы,
           * не находил и молча ничего не показывал. Ошибки при этом не было —
           * все обращения в модуле защищены проверками на существование, поэтому
           * пропажа разметки не проявляла себя ничем.
           *
           * Контракт с dashboard-upload.js (менять только вместе с ним):
           *   #csvPreviewContainer     — модуль кладёт в него HTML предпросмотра
           *                              и снимает d-none (showCsvPreview);
           *   #importProgressContainer — показывается на время импорта;
           *   #importProgressBar       — модуль меняет style.width и aria-valuenow;
           *   #importProgressPercent   — текст с процентами;
           *   #cancelImportBtn         — прерывает запрос через AbortController.
           * Разметку стережёт tests/test_upload_dom_contract.php: он собирает id
           * из самого JS и требует их наличия в подключённых шаблонах.
           *
           * Счётчика «Обработано: N / M» здесь осознанно НЕТ: в старой копии он
           * был, но модуль его никогда не обновлял — показывать пользователю
           * вечный «0 / 0» хуже, чем не показывать ничего.
           */
          ?>
          <div id="csvPreviewContainer" class="d-none mt-3"></div>

          <div id="importProgressContainer" class="d-none mt-3">
            <div class="alert alert-info d-flex align-items-center mb-2">
              <i class="fas fa-spinner fa-spin me-2"></i>
              <strong>Импорт в процессе…</strong>
            </div>
            <div class="progress" style="height: 30px;">
              <div id="importProgressBar"
                   class="progress-bar progress-bar-striped progress-bar-animated bg-success"
                   role="progressbar"
                   style="width: 0%"
                   aria-valuenow="0" aria-valuemin="0" aria-valuemax="100"
                   aria-label="Прогресс импорта">
                <span id="importProgressPercent">0%</span>
              </div>
            </div>
            <div class="mt-2 text-center">
              <button type="button" class="btn btn-sm btn-outline-danger" id="cancelImportBtn">
                <i class="fas fa-times me-1"></i>Отменить импорт
              </button>
            </div>
          </div>

        </form>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
        <button type="submit" form="uploadAccountsForm" class="btn btn-primary" id="uploadAccountsBtn">
          <i class="fas fa-upload me-2"></i>Загрузить аккаунты
        </button>
      </div>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/partials/dashboard/modals/import-results-modal.php'; ?>
<?php require_once __DIR__ . '/partials/dashboard/modals/export-settings-modal.php'; ?>

<!-- Модалка предварительного просмотра отключена -->

<!-- Модальное окно создания/редактирования кастомной карточки -->
<?php /* Ширина — modal-lg (до 06.12.2026 было modal-xl: на широком экране
         окно растягивалось на 1140px, и поля «от/до» стояли далеко друг от
         друга). */ ?>
<div class="modal fade" id="customCardModal" tabindex="-1" aria-labelledby="customCardTitle" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="customCardTitle">
          <i class="fas fa-magic me-2" aria-hidden="true"></i>Своя карточка статистики
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Закрыть"></button>
      </div>
      <div class="modal-body">
        <form id="customCardForm">
          <!-- Название карточки -->
          <div class="mb-3">
            <label class="form-label fw-semibold small" for="customCardName">Название карточки</label>
            <input type="text" class="form-control form-control-sm" id="customCardName" placeholder="Например: Готовые к продаже с Email" required>
          </div>

          <!-- Фильтры -->
          <div class="mb-3">
            <h6 class="mb-2 small">
              <i class="fas fa-filter me-1"></i>Фильтры для подсчета
            </h6>
            
            <!-- Статусы и булевы фильтры -->
            <div class="row mb-2">
              <!-- Статусы (множественный выбор) -->
              <div class="col-md-6 mb-2">
                <fieldset class="cc-statuses">
                  <legend class="form-label small mb-1" id="customCardStatusesTitle">Статусы</legend>
                  <!-- Карточка на папку: отмечает статусы папки и дальше следит за ней
                       (custom-cards.js, status-folders.js). Пункты — из папок колонки. -->
                  <div class="cc-folder" id="customCardFolderRow" hidden>
                    <label class="visually-hidden" for="customCardFolder">Взять статусы из папки</label>
                    <select class="form-select form-select-sm" id="customCardFolder" aria-describedby="customCardFolderNote">
                      <option value="">Взять статусы из папки…</option>
                    </select>
                    <p class="cc-folder__note" id="customCardFolderNote" aria-live="polite" hidden></p>
                  </div>
                  <input type="search" class="form-control form-control-sm" id="customCardStatusSearch"
                         placeholder="Найти статус" autocomplete="off" spellcheck="false"
                         aria-label="Найти статус" aria-controls="customCardStatuses">
                  <div class="cc-statuses__list" id="customCardStatuses" role="group"
                       aria-labelledby="customCardStatusesTitle" aria-describedby="customCardStatusesCount">
                    <?php foreach ($statuses as $st):
                      $statusCount = isset($byStatus[$st]) ? (int)$byStatus[$st] : 0;
                    ?>
                    <label class="cc-statuses__item">
                      <input class="form-check-input" type="checkbox" value="<?= e($st) ?>">
                      <span class="cc-statuses__name"><?= e($st) ?></span>
                      <span class="cc-statuses__count"><?= format_count($statusCount) ?></span>
                    </label>
                    <?php endforeach; ?>
                    <p class="cc-statuses__empty" hidden>Такого статуса нет</p>
                  </div>
                  <div class="cc-statuses__foot">
                    <span id="customCardStatusesCount" aria-live="polite">Ни один не отмечен — статус не важен</span>
                    <button type="button" class="cc-statuses__clear" id="customCardStatusesClear" hidden>Снять все</button>
                  </div>
                </fieldset>
              </div>
              
              <!-- Булевы фильтры -->
              <div class="col-md-6 mb-2">
                <label class="form-label small">Дополнительные условия</label>
                <div class="row g-1">
                  <div class="col-6">
                    <div class="form-check form-check-sm">
                      <input class="form-check-input" type="checkbox" id="customHasEmail">
                      <label class="form-check-label small" for="customHasEmail">Есть Email</label>
                    </div>
                    <div class="form-check form-check-sm">
                      <input class="form-check-input" type="checkbox" id="customHasTwoFa">
                      <label class="form-check-label small" for="customHasTwoFa">Есть 2FA</label>
                    </div>
                    <div class="form-check form-check-sm">
                      <input class="form-check-input" type="checkbox" id="customHasToken">
                      <label class="form-check-label small" for="customHasToken">Есть Token</label>
                    </div>
                    <div class="form-check form-check-sm">
                      <input class="form-check-input" type="checkbox" id="customHasAvatar">
                      <label class="form-check-label small" for="customHasAvatar">Есть Аватар</label>
                    </div>
                  </div>
                  <div class="col-6">
                    <div class="form-check form-check-sm">
                      <input class="form-check-input" type="checkbox" id="customHasCover">
                      <label class="form-check-label small" for="customHasCover">Есть Обложка</label>
                    </div>
                    <div class="form-check form-check-sm">
                      <input class="form-check-input" type="checkbox" id="customHasPassword">
                      <label class="form-check-label small" for="customHasPassword">Есть Пароль</label>
                    </div>
                    <div class="form-check form-check-sm">
                      <input class="form-check-input" type="checkbox" id="customHasFanPage">
                      <label class="form-check-label small" for="customHasFanPage">Есть Fan Page</label>
                    </div>
                    <?php if (isset($ALL_COLUMNS['passkey'])): ?>
                    <div class="form-check form-check-sm">
                      <input class="form-check-input" type="checkbox" id="customHasPasskey">
                      <label class="form-check-label small" for="customHasPasskey">Есть Passkey</label>
                    </div>
                    <?php endif; ?>
                    <div class="form-check form-check-sm">
                      <input class="form-check-input" type="checkbox" id="customFullFilled">
                      <label class="form-check-label small" for="customFullFilled">Полностью заполненные</label>
                    </div>
                  </div>
                </div>
              </div>
            </div>
            
            <!-- Диапазоны -->
            <div class="row g-2 mb-2">
              <?php if (isset($ALL_COLUMNS['phone_removed'])): ?>
              <div class="col-md-3 col-6">
                <label class="form-label small" for="customPhoneRemoved">Телефон</label>
                <select class="form-select form-select-sm" id="customPhoneRemoved">
                  <option value="">Любые</option>
                  <option value="yes">Удалён</option>
                  <option value="no">Не удалён</option>
                </select>
              </div>
              <?php endif; ?>

              <?php if (isset($ALL_COLUMNS['scenario_pharma'])): ?>
              <div class="col-md-3 col-6">
                <label class="form-label small">Сценарий фарма (от)</label>
                <input type="number" inputmode="numeric" class="form-control form-control-sm" id="customPharmaFrom" min="0" max="50" placeholder="От">
              </div>
              <div class="col-md-3 col-6">
                <label class="form-label small">Сценарий фарма (до)</label>
                <input type="number" inputmode="numeric" class="form-control form-control-sm" id="customPharmaTo" min="0" max="50" placeholder="До">
              </div>
              <?php endif; ?>
              
              <?php if (isset($ALL_COLUMNS['quantity_friends'])): ?>
              <div class="col-md-3 col-6">
                <label class="form-label small">Друзья (от)</label>
                <input type="number" inputmode="numeric" class="form-control form-control-sm" id="customFriendsFrom" min="0" placeholder="От">
              </div>
              <div class="col-md-3 col-6">
                <label class="form-label small">Друзья (до)</label>
                <input type="number" inputmode="numeric" class="form-control form-control-sm" id="customFriendsTo" min="0" placeholder="До">
              </div>
              <?php endif; ?>
              
              <?php if (isset($ALL_COLUMNS['year_created'])): ?>
              <div class="col-md-3 col-6">
                <label class="form-label small">Год (от)</label>
                <input type="number" inputmode="numeric" class="form-control form-control-sm" id="customYearCreatedFrom" min="2000" max="2100" placeholder="От">
              </div>
              <div class="col-md-3 col-6">
                <label class="form-label small">Год (до)</label>
                <input type="number" inputmode="numeric" class="form-control form-control-sm" id="customYearCreatedTo" min="2000" max="2100" placeholder="До">
              </div>
              <?php endif; ?>
              
              <?php if (isset($ALL_COLUMNS['limit_rk'])): ?>
              <div class="col-md-3 col-6">
                <label class="form-label small">Limit RK (от)</label>
                <input type="number" inputmode="numeric" class="form-control form-control-sm" id="customLimitRkFrom" min="0" placeholder="От">
              </div>
              <div class="col-md-3 col-6">
                <label class="form-label small">Limit RK (до)</label>
                <input type="number" inputmode="numeric" class="form-control form-control-sm" id="customLimitRkTo" min="0" placeholder="До">
              </div>
              <?php endif; ?>
            </div>
            
            <!-- Одиночные фильтры -->
            <div class="row g-2 mb-2">
              <?php if (isset($ALL_COLUMNS['status_marketplace'])): ?>
              <div class="col-md-3 col-6">
                <label class="form-label small">Marketplace</label>
                <select class="form-select form-select-sm" id="customStatusMarketplace">
                  <option value="">— Не выбрано —</option>
                  <?php if (!empty($statusesMarketplace) && is_array($statusesMarketplace)): ?>
                    <?php foreach ($statusesMarketplace as $st => $count): ?>
                    <option value="<?= e($st) ?>"><?= e($st) ?> (<?= format_count((int)$count) ?>)</option>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </select>
              </div>
              <?php endif; ?>
              
              <?php if (isset($ALL_COLUMNS['status_rk']) && (!empty($statusRkList) || $emptyStatusRkCount > 0)): ?>
              <div class="col-md-3 col-6">
                <label class="form-label small">Status RK</label>
                <select class="form-select form-select-sm" id="customStatusRk">
                  <option value="">— Не выбрано —</option>
                  <?php if (!empty($statusRkList)): ?>
                    <?php foreach ($statusRkList as $st => $count): ?>
                    <option value="<?= e($st) ?>"><?= e($st) ?> (<?= format_count((int)$count) ?>)</option>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </select>
              </div>
              <?php endif; ?>
              
              <?php if (isset($ALL_COLUMNS['currency']) && (!empty($currenciesList) || $emptyCurrencyCount > 0)): ?>
              <div class="col-md-3 col-6">
                <label class="form-label small">Валюта</label>
                <select class="form-select form-select-sm" id="customCurrency">
                  <option value="">— Не выбрано —</option>
                  <?php if (!empty($currenciesList)): ?>
                    <?php foreach ($currenciesList as $code => $count): ?>
                    <option value="<?= e($code) ?>"><?= e($code) ?> (<?= format_count((int)$count) ?>)</option>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </select>
              </div>
              <?php endif; ?>
              
              <?php if (isset($ALL_COLUMNS['geo']) && (!empty($geosList) || $emptyGeoCount > 0)): ?>
              <div class="col-md-3 col-6">
                <label class="form-label small">Гео аккаунта</label>
                <select class="form-select form-select-sm" id="customGeo">
                  <option value="">— Не выбрано —</option>
                  <?php if (!empty($geosList)): ?>
                    <?php foreach ($geosList as $geo => $count): ?>
                    <option value="<?= e($geo) ?>"><?= e($geo) ?> (<?= format_count((int)$count) ?>)</option>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </select>
              </div>
              <?php endif; ?>
            </div>
          </div>

          <!-- Целевой статус -->
          <div class="mb-2">
            <h6 class="mb-2 small">
              <i class="fas fa-tag me-1"></i>Действие при клике
            </h6>
            <div class="mb-2">
              <label class="form-label small" for="customCardTargetStatus">Установить статус</label>
              <select class="form-select form-select-sm" id="customCardTargetStatus" data-status-options>
                <option value="">Не изменять статус</option>
                <?php foreach ($statuses as $st): ?>
                <option value="<?= e($st) ?>"><?= e($st) ?></option>
                <?php endforeach; ?>
                <option value="__new__">+ Создать новый статус</option>
              </select>
              <div id="newStatusInputGroup" class="mt-1" style="display: none;">
                <input type="text" class="form-control form-control-sm" id="customCardNewStatus" placeholder="Введите название нового статуса">
              </div>
            </div>
          </div>

          <!-- Цвет карточки -->
          <div class="mb-2">
            <label class="form-label small" for="customCardColor">Цвет карточки</label>
            <div class="d-flex align-items-center gap-2">
              <input type="color" class="form-control form-control-color" id="customCardColor" value="#b35d27" style="width: 60px; height: 35px;">
              <span class="text-muted" style="font-size: 0.75rem;">Выберите цвет для карточки</span>
            </div>
          </div>
        </form>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
        <button type="button" class="btn btn-primary" id="saveCustomCardBtn">
          <i class="fas fa-save me-2"></i>Сохранить карточку
        </button>
      </div>
    </div>
  </div>
</div>

<?php
  /*
   * Поле статуса «выбери или впиши свой» (modules/status-picker.js) стоит в
   * окнах «Изменить статус», «Массовый перенос» и в обеих группах окна
   * проверки на валидность. Список статусов и числа аккаунтов (вся таблица,
   * те же числа, что в фильтре статусов) считаются здесь один раз и уходят в
   * атрибуты data-statuses / data-status-counts каждого поля.
   */
  $statusPick = status_picker_json(
      isset($statuses) && is_array($statuses) ? $statuses : array(),
      isset($byStatus) && is_array($byStatus) ? $byStatus : array()
  );
?>
<!-- Модалка смены статуса. Статус — одно поле (07.12.2026): набираешь —
     подсказки с числом аккаунтов; есть такой — переносим, нет — создаётся.
     Раньше было два поля через «или», и набранное молча побеждало выбранное. -->
<div class="modal fade" id="statusModal" tabindex="-1" aria-labelledby="statusModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="statusModalTitle">
          <i class="fas fa-tag me-2"></i>Изменить статус
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Закрыть"></button>
      </div>
      <div class="modal-body">
        <p class="status-preview__scope" id="statusScopeLine"></p>
        <!-- Выбранные строки, которых нет на этой странице (с 08.12.2026):
             отметки живут в браузере и переживают перезагрузку и смену
             фильтра. Заполняет renderOffPage() в dashboard-modals.js. -->
        <div class="status-offpage" id="statusOffPage" role="status" hidden>
          <i class="fas fa-triangle-exclamation status-offpage__icon" aria-hidden="true"></i>
          <div class="status-offpage__body">
            <span id="statusOffPageText"></span>
            <button type="button" class="btn btn-sm btn-secondary status-offpage__drop" id="statusOffPageDrop">Снять с них отметку</button>
          </div>
        </div>
        <div class="mb-2">
          <label class="form-label" for="statusInput">Статус</label>
          <input type="text" class="form-control" id="statusInput"
                 placeholder="Начните вводить статус"
                 data-statuses="<?= e($statusPick['statuses']) ?>"
                 data-status-counts="<?= e($statusPick['counts']) ?>"
                 aria-describedby="statusInputHint statusPreview">
          <div class="status-picker-hint is-muted" id="statusInputHint" aria-live="polite"></div>
        </div>
        <!-- Под полем — только когда нажимать нечего («Менять нечего — …»),
             ошибка или «набор изменился». Пока менять есть что, блока нет
             (с 07.12.2026: строки «Изменится N → …» и «Сейчас: …» убраны).
             Заполняет initStatusModal() в dashboard-modals.js. -->
        <div class="status-preview" id="statusPreview" aria-live="polite" hidden>
          <div class="status-preview__alert" id="statusPreviewAlert" role="alert" hidden></div>
          <div class="status-preview__head" id="statusPreviewHead"></div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
        <button type="button" class="btn btn-primary" id="applyStatusBtn">
          <i class="fas fa-save me-2"></i>Применить
        </button>
      </div>
    </div>
  </div>
</div>

<?php /* Журнал действий: последние операции над этой таблицей, любую можно
         отменить (не только последнюю). Список рисует
         assets/js/modules/action-journal.js из undo.php?list=1. Панель лежит
         на уровне body, как и модалки: внутри таблицы или тулбара её обрезали
         бы контейнеры с overflow и transform. */ ?>
<div class="offcanvas offcanvas-end action-journal" tabindex="-1" id="actionJournal" aria-labelledby="actionJournalTitle">
  <div class="offcanvas-header action-journal__header">
    <div>
      <h5 class="offcanvas-title" id="actionJournalTitle">Журнал действий</h5>
      <p class="action-journal__hint">
        Отменить можно любую операцию. Строки, которые после неё уже кто-то
        поменял, останутся как есть.
      </p>
    </div>
    <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Закрыть"></button>
  </div>
  <div class="offcanvas-body action-journal__body">
    <div class="action-journal__notice" id="actionJournalNotice" role="status" aria-live="polite" hidden></div>
    <ol class="action-journal__list" id="actionJournalList" aria-label="Операции, новые сверху"></ol>
    <div class="action-journal__state" id="actionJournalState" aria-live="polite"></div>
    <button type="button" class="btn btn-sm btn-outline-secondary w-100" id="actionJournalMore" hidden>Показать ещё</button>
  </div>
</div>

<!-- Модалка проверки аккаунтов на валидность -->
<div class="modal fade" id="validateAccountsModal" tabindex="-1" aria-labelledby="validateAccountsTitle" aria-hidden="true">
  <style>
    /* ─── Окно «Проверка на валидность» ───
       Цвета — только через палитру главной (--mac-*, assets/css/core-mac.css):
       страница всегда идёт с html.mac-ui. До 05.12.2026 здесь были готовые
       цвета — розовая плитка «Невалидные» и почти белая «Пропущено» светились
       на тёмном листе, шаги и полоса были синими. Готовый цвет сюда не
       возвращать: стережёт tests/test_mac_windows.php. */
    #validateAccountsModal .modal-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      flex-wrap: nowrap;
    }
    /* ── Ход проверки: кольцо, два числа и лента (06.12.2026) ──
       Вместо тонкой полосы с вращающимся значком. Движение — в
       assets/js/modules/validate-motion.js, здесь только вид. Валидные —
       акцентом (выбор владельца по образцу: «тёплый, как в панели»),
       невалидные — «опасным», «не проверен» — серым. Готовых цветов нет:
       тёмную и светлую тему делают токены. Стережёт
       tests/test_validate_motion_markup.php. */
    .vld-run { display: flex; align-items: center; gap: 22px; margin: 4px 0 18px; }
    .vld-ring { position: relative; width: 112px; height: 112px; flex: none; margin-left: 4px; }
    .vld-ring svg { display: block; width: 100%; height: 100%; overflow: visible; }
    .vld-ring__track { fill: none; stroke: var(--mac-fill); stroke-width: 8; }
    /* Длина дуги — 100 (pathLength), поэтому ход = 100 − процент */
    .vld-ring__arc {
      fill: none; stroke: var(--mac-accent); stroke-width: 8; stroke-linecap: round;
      stroke-dasharray: 100; stroke-dashoffset: 100;
      transform: rotate(-90deg); transform-box: view-box; transform-origin: 50% 50%;
      transition: stroke-dashoffset .5s cubic-bezier(.4, 0, .2, 1), stroke .3s ease;
    }
    /* Скруглённый конец рисует точку даже у пустой дуги — прячем её */
    .vld-ring.is-empty .vld-ring__arc { stroke-opacity: 0; }
    /* Подсчёт и загрузка списка: сколько всего — ещё неизвестно, дуга крутится */
    .vld-ring.is-busy .vld-ring__arc { transition: none; animation: vld-ring-spin 1.1s linear infinite; }
    @keyframes vld-ring-spin { from { transform: rotate(-90deg); } to { transform: rotate(270deg); } }
    .vld-ring__pct {
      position: absolute; inset: 0; display: flex; align-items: center; justify-content: center;
      font-size: 22px; font-weight: 600; color: var(--mac-ink); font-variant-numeric: tabular-nums;
    }
    /* Итоговый значок рисуется штрихом: pathLength 1, отступ штриха 1 → 0 */
    .vld-ring__mark {
      display: none; fill: none; stroke: var(--mac-accent); stroke-width: 9;
      stroke-linecap: round; stroke-linejoin: round; stroke-dasharray: 1; stroke-dashoffset: 0;
    }
    .vld-ring.is-done .vld-ring__mark { display: inline; }
    .vld-ring.is-done .vld-ring__pct { opacity: 0; }
    .vld-ring.is-done--invalid .vld-ring__arc,
    .vld-ring.is-done--invalid .vld-ring__mark { stroke: var(--mac-danger); }
    /* Пока идёт проверка, дуга — акцент (это ход); в итоге «есть валидные»
       дуга перетекает в зелёный «валидный» (--mac-ok, просьба владельца 06.12.2026) */
    .vld-ring.is-done--valid .vld-ring__arc,
    .vld-ring.is-done--valid .vld-ring__mark { stroke: var(--mac-ok); }
    .vld-ring__sparks { position: absolute; left: -45%; top: -45%; width: 190%; height: 190%; pointer-events: none; }
    .vld-run__info { flex: 1; min-width: 0; }
    .vld-run__label { font-size: .95rem; font-weight: 600; color: var(--mac-ink); }
    .vld-run__eta { margin-top: 2px; font-size: 12.5px; color: var(--mac-ink-2); }
    .vld-tally { display: flex; gap: 28px; margin-top: 12px; }
    .vld-tally__num { display: block; font-size: 26px; font-weight: 700; line-height: 1.1; font-variant-numeric: tabular-nums; }
    .vld-tally__item.is-valid .vld-tally__num { color: var(--mac-accent); }
    .vld-tally__item.is-invalid .vld-tally__num { color: var(--mac-danger); }
    .vld-tally__label { font-size: 12.5px; color: var(--mac-ink-2); }
    /* Лента — последние проверенные (не больше 24, на телефоне видно 8) */
    .vld-feed {
      list-style: none; margin: 0 0 16px; padding: 0; overflow: hidden; /* высота доезжает плавно */
      display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 6px;
    }
    .vld-feed:empty { display: none; }
    .vld-feed__item {
      display: flex; align-items: center; gap: 7px; min-width: 0; height: 28px; padding: 0 9px;
      border-radius: 8px; background: var(--mac-fill-2); box-shadow: inset 0 0 0 1px var(--mac-sep);
      font-size: 12.5px; color: var(--mac-ink);
    }
    .vld-feed__name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .vld-mark {
      width: 14px; height: 14px; flex: none; fill: none; stroke-width: 2.2;
      stroke-linecap: round; stroke-linejoin: round; stroke-dasharray: 1; stroke-dashoffset: 0;
    }
    .vld-mark--valid { stroke: var(--mac-ok); }
    .vld-mark--invalid { stroke: var(--mac-danger); }
    /* ink-2, а не ink-3: серый ink-3 на плашке давал 2,4–3,0:1 при норме 3 для значков */
    .vld-mark--errored { stroke: var(--mac-ink-2); }
    @media (max-width: 575.98px) {
      .vld-run { gap: 16px; }
      .vld-ring { width: 96px; height: 96px; }
      .vld-tally { gap: 20px; }
      .vld-feed__item:nth-last-child(n+9) { display: none; }
    }
    /* Анимации из скрипта гасит сам validate-motion.js; здесь — CSS-часть */
    @media (prefers-reduced-motion: reduce) {
      .vld-ring__arc { transition: none; }
      .vld-ring.is-busy .vld-ring__arc { animation: none; }
    }
    /* ── Шаги: где сейчас процесс ── */
    .vld-steps {
      display: flex;
      align-items: center;
      gap: 8px;
      font-size: .82rem;
    }
    .vld-step {
      display: flex;
      align-items: center;
      gap: 6px;
      color: var(--mac-ink-2);
      transition: color .25s ease;
      flex-shrink: 0;
    }
    .vld-step-num {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      width: 22px;
      height: 22px;
      border-radius: 50%;
      background: var(--mac-fill);
      color: var(--mac-ink-2);
      font-weight: 600;
      font-size: .75rem;
      font-variant-numeric: tabular-nums;
      transition: background .25s ease, color .25s ease;
    }
    /* Текущий шаг — акцент («включённое»), пройденный — графит («хорошо») */
    .vld-step.active .vld-step-num {
      background: var(--mac-accent);
      color: var(--mac-accent-ink);
      box-shadow: 0 0 0 3px var(--mac-accent-soft);
    }
    .vld-step.active { color: var(--mac-ink); font-weight: 600; }
    .vld-step.done .vld-step-num {
      background: var(--mac-ink);
      color: var(--mac-win);
    }
    .vld-step.done { color: var(--mac-ink); }
    .vld-step-line {
      flex: 1;
      height: 2px;
      background: var(--mac-sep-2);
      border-radius: 1px;
      min-width: 12px;
    }
    .vld-ratio-seg {
      height: 100%;
      transition: width .5s cubic-bezier(.4, 0, .2, 1);
    }
    /* Доли итога: валидные — акцентом, как их галочки (до 06.12.2026 были
       серыми), невалидные — спокойный «опасный». */
    .vld-ratio-valid { background: var(--mac-ok); border-radius: 8px 0 0 8px; }
    .vld-ratio-invalid { background: var(--mac-danger); border-radius: 0 8px 8px 0; }
    .vld-res-ratio-track .vld-ratio-seg {
      transition: width .6s cubic-bezier(.4, 0, .2, 1);
    }
    .vld-res-ratio-track {
      height: 12px; border-radius: 12px; background: var(--mac-fill); overflow: hidden; display: flex;
    }
    /* ── Группы итога: число и действия в одной плашке ── */
    .vld-groups { display: flex; flex-direction: column; gap: 12px; }
    .vld-group {
      border-radius: 12px;
      padding: 14px 18px;
      background: var(--mac-fill-2);
      color: var(--mac-ink);
      box-shadow: inset 0 0 0 1px var(--mac-sep);
    }
    .vld-group__sum { display: flex; align-items: center; gap: 14px; }
    .vld-group .vld-icon {
      position: relative;
      width: 40px; height: 40px; border-radius: 10px;
      display: flex; align-items: center; justify-content: center;
      font-size: 18px; flex-shrink: 0;
      background: var(--mac-fill);
      color: var(--mac-ink-2);
    }
    .vld-group .vld-num {
      font-size: 26px; font-weight: 700; line-height: 1;
      font-variant-numeric: tabular-nums;
    }
    .vld-group .vld-label { font-size: 13px; color: var(--mac-ink-2); margin-top: 3px; }
    /* Плашки групп одинаковые нейтральные; цвет — у числа и значка: у
       валидных акцент (галочка рисуется при показе итога), у невалидных
       «опасный». Значок — SVG, а не шрифтовая иконка: его можно нарисовать. */
    .vld-group .vld-icon .vld-mark { width: 20px; height: 20px; stroke-width: 2.4; }
    .vld-group.vld-card-valid .vld-icon { background: var(--mac-ok-soft); color: var(--mac-ok); }
    .vld-group.vld-card-valid .vld-num { color: var(--mac-ok); }
    /* Волна от плитки при появлении итога (validate-motion.js, marks.celebrate).
       В покое не видна: двигается только анимацией из скрипта. */
    .vld-group .vld-ripple {
      position: absolute; inset: 0; border-radius: inherit; pointer-events: none;
      background: var(--mac-ok-soft); box-shadow: 0 0 0 2px var(--mac-ok-glow); opacity: 0;
    }
    .vld-group.vld-card-invalid .vld-icon { background: var(--mac-danger-soft); color: var(--mac-danger); }
    /* Пустая группа («0 невалидных») — без цвета: цвет только там, где есть что-то */
    .vld-group.is-zero .vld-icon { background: var(--mac-fill); color: var(--mac-ink-2); }
    .vld-group.is-zero .vld-mark { stroke: var(--mac-ink-2); }
    .vld-group.is-zero .vld-num { color: var(--mac-ink-2); }
    .vld-group.vld-card-invalid .vld-num { color: var(--mac-danger); }
    .vld-group__act { margin-top: 12px; }
    .vld-group__row { display: flex; flex-wrap: wrap; gap: 8px; align-items: stretch; }
    .vld-group__row .status-picker { flex: 1 1 220px; min-width: 0; max-width: none; }
    .vld-group__row .btn { display: inline-flex; align-items: center; white-space: nowrap; }
    .vld-group__note { margin: 8px 0 0; font-size: 12.5px; color: var(--mac-ink-2); }
    .vld-plan { margin-top: 8px; font-size: 13px; line-height: 1.45; color: var(--mac-ink); }
    .vld-plan__head { font-weight: 600; }
    .vld-plan__alert { margin-top: 6px; padding: 6px 10px; border-radius: 8px; font-size: 12.5px; }
    .vld-plan__alert.is-warning { background: var(--mac-fill); color: var(--mac-ink); }
    .vld-plan__alert.is-error { background: var(--mac-danger-soft); color: var(--mac-ink); }
    #validateAccountsModal .vld-action-result.is-warning { background: var(--mac-fill); color: var(--mac-ink); }
  </style>
  <?php /* Без modal-dialog-centered (с 07.12.2026): по центру каждая новая
           строка внутри (итог переноса, «Менять нечего») поднимала верх окна
           на половину своей высоты, и окно «прыгало». Сверху окно растёт
           только вниз. Стережёт tests/test_validate_move_markup.php. */ ?>
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">

      <?php /* Шапка, тело и подвал — те же, что у остальных окон (до 06.12.2026
               здесь были свои отступы, жирный крупный заголовок и синий значок). */ ?>
      <div class="modal-header">
        <h5 class="modal-title" id="validateAccountsTitle">
          <i class="fas fa-shield-alt me-2" aria-hidden="true"></i>Проверка на валидность
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Закрыть"></button>
      </div>

      <div class="modal-body">

        <!-- Шаг 1: Выбор scope -->
        <div id="vldScopePane" data-motion-swap>
          <p class="text-muted mb-3 small">
            Проверка аккаунтов через <strong>check.fb.tools</strong> — определяет, активен аккаунт или заблокирован.
          </p>
          <div class="mb-3">
            <label class="form-label fw-semibold small" for="vldScopeSelect">Что проверяем</label>
            <select class="form-select" id="vldScopeSelect">
              <option value="selected">Выбранные строки</option>
              <option value="page">Все на текущей странице</option>
              <option value="filter">Все по текущему фильтру</option>
            </select>
          </div>
          <button type="button" class="btn btn-primary px-4" id="vldStartBtn">
            <i class="fas fa-play me-2"></i>Запустить проверку
          </button>
        </div>

        <!-- ═══ Шаг 2: Прогресс ═══ -->
        <div id="vldProgressPane" class="d-none" data-motion-swap>
          <!-- Stepper: visual pipeline → видно где сейчас процесс -->
          <div class="vld-steps mb-3">
            <div class="vld-step" data-step="count">
              <span class="vld-step-num">1</span>
              <span class="vld-step-label">Подсчёт</span>
            </div>
            <div class="vld-step-line"></div>
            <div class="vld-step" data-step="load">
              <span class="vld-step-num">2</span>
              <span class="vld-step-label">Загрузка списка</span>
            </div>
            <div class="vld-step-line"></div>
            <div class="vld-step" data-step="check">
              <span class="vld-step-num">3</span>
              <span class="vld-step-label">Проверка</span>
            </div>
          </div>

          <?php /* Кольцо хода, подпись и два числа; ниже — лента последних
                   проверенных. Вид — в <style> выше, движение —
                   modules/validate-motion.js. Лента и искры — украшение: итог
                   читается в группах результата, поэтому они скрыты от чтения
                   с экрана. */ ?>
          <div class="vld-run">
            <div class="vld-ring is-empty" id="vldRing" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" aria-labelledby="vldProgressLabel">
              <svg viewBox="0 0 120 120" aria-hidden="true" focusable="false">
                <circle class="vld-ring__track" cx="60" cy="60" r="50"/>
                <circle class="vld-ring__arc" id="vldRingArc" cx="60" cy="60" r="50" pathLength="100"/>
                <path class="vld-ring__mark" id="vldRingMark" pathLength="1" d="M38 62l15 15 30-33"/>
              </svg>
              <span class="vld-ring__pct" id="vldRingPct" aria-hidden="true">0%</span>
              <canvas class="vld-ring__sparks" id="vldSparks" aria-hidden="true"></canvas>
            </div>
            <div class="vld-run__info">
              <div class="vld-run__label" id="vldProgressLabel">Считаем количество записей…</div>
              <div class="vld-run__eta d-none" id="vldEta"></div>
              <div class="vld-tally" id="vldTally" hidden>
                <div class="vld-tally__item is-valid">
                  <span class="vld-tally__num" id="vldTallyValid">0</span>
                  <span class="vld-tally__label">валидные</span>
                </div>
                <div class="vld-tally__item is-invalid">
                  <span class="vld-tally__num" id="vldTallyInvalid">0</span>
                  <span class="vld-tally__label">невалидные</span>
                </div>
              </div>
            </div>
          </div>
          <ol class="vld-feed" id="vldFeed" aria-hidden="true"></ol>

          <button type="button" class="btn btn-outline-danger btn-sm" id="vldCancelBtn">
            <i class="fas fa-stop me-1"></i>Остановить
          </button>
        </div>

        <!-- ═══ Шаг 3: Результаты ═══ -->
        <div id="vldResultPane" class="d-none" data-motion-swap>

          <?php
            /*
             * Результат — три группы, у каждой свои действия (06.12.2026).
             * Раньше переносить можно было только невалидные: валидные были
             * числом на экране, и всё. Теперь у «Валидных» и «Невалидных» своё
             * поле статуса и своя кнопка, на которой написано, сколько и каких
             * аккаунтов уедет («Перенести 1 234 валидных»), — общий переключатель
             * «кого переносим» легко не заметить и перенести не ту группу.
             * Перед переносом окно считает, что изменится (status_update.php,
             * preview), и применяет с отпечатком расчёта (expect): если за время
             * проверки внешняя программа успела сдвинуть аккаунты, сервер
             * ответит 409, и окно покажет новое число, ничего не меняя.
             * «Не проверены» не трогаются никогда: сбой сервиса проверки — не
             * повод менять статус. Логика — assets/js/modules/dashboard-validate.js,
             * стережёт tests/test_validate_move_markup.php.
             *
             * Статусы и числа для полей «выбери или впиши свой» — $statusPick,
             * он посчитан один раз перед окном смены статуса.
             */
          ?>
          <div class="vld-res-ratio-track mb-3" aria-hidden="true">
            <div id="vldResRatioValid" class="vld-ratio-seg vld-ratio-valid" style="width: 0%;"></div>
            <div id="vldResRatioInvalid" class="vld-ratio-seg vld-ratio-invalid" style="width: 0%;"></div>
          </div>

          <div class="vld-groups">
            <section class="vld-group vld-card-valid" id="vldGroupValid" aria-labelledby="vldGroupValidTitle">
              <div class="vld-group__sum">
                <div class="vld-icon" aria-hidden="true"><span class="vld-ripple"></span><svg class="vld-mark vld-mark--valid" viewBox="0 0 16 16" focusable="false"><path pathLength="1" d="M3.5 8.5l3 3 6-7"/></svg></div>
                <div>
                  <div class="vld-num" id="vldResValidNum">0</div>
                  <div class="vld-label" id="vldGroupValidTitle">Валидные <span id="vldResValidPct" class="fw-bold"></span></div>
                </div>
              </div>
              <div class="vld-group__act d-none" id="vldValidActions">
                <div class="vld-group__row">
                  <label class="visually-hidden" for="vldValidStatusInput">Статус для валидных</label>
                  <input type="text" class="form-control form-control-sm vld-status-input" id="vldValidStatusInput"
                         placeholder="Статус: выберите или впишите"
                         data-statuses="<?= e($statusPick['statuses']) ?>"
                         data-status-counts="<?= e($statusPick['counts']) ?>"
                         aria-describedby="vldValidStatusHint vldValidPlan">
                  <button type="button" class="btn btn-sm btn-primary" id="vldValidApplyBtn">
                    <i class="fas fa-tag me-1" aria-hidden="true"></i><span>Перенести валидные</span>
                  </button>
                </div>
                <div class="status-picker-hint is-muted" id="vldValidStatusHint" aria-live="polite"></div>
                <div class="vld-plan" id="vldValidPlan" aria-live="polite" hidden></div>
                <div class="vld-action-result d-none" id="vldValidResult" role="status"></div>
              </div>
            </section>

            <section class="vld-group vld-card-invalid" id="vldGroupInvalid" aria-labelledby="vldGroupInvalidTitle">
              <div class="vld-group__sum">
                <div class="vld-icon" aria-hidden="true"><svg class="vld-mark vld-mark--invalid" viewBox="0 0 16 16" focusable="false"><path pathLength="1" d="M4.5 4.5l7 7M11.5 4.5l-7 7"/></svg></div>
                <div>
                  <div class="vld-num" id="vldResInvalidNum">0</div>
                  <div class="vld-label" id="vldGroupInvalidTitle">Невалидные <span id="vldResInvalidPct" class="fw-bold"></span></div>
                </div>
              </div>
              <div class="vld-group__act d-none" id="vldActionsBlock">
                <div class="vld-group__row">
                  <label class="visually-hidden" for="vldActionStatusInput">Статус для невалидных</label>
                  <input type="text" class="form-control form-control-sm vld-status-input" id="vldActionStatusInput"
                         placeholder="Статус: выберите или впишите"
                         data-statuses="<?= e($statusPick['statuses']) ?>"
                         data-status-counts="<?= e($statusPick['counts']) ?>"
                         aria-describedby="vldActionStatusHint vldInvalidPlan">
                  <button type="button" class="btn btn-sm btn-primary" id="vldActionSetStatusBtn">
                    <i class="fas fa-tag me-1" aria-hidden="true"></i><span>Перенести невалидные</span>
                  </button>
                  <button type="button" class="btn btn-sm btn-outline-danger" id="vldActionDeleteBtn">
                    <i class="fas fa-trash-alt me-1" aria-hidden="true"></i>В корзину
                  </button>
                </div>
                <div class="status-picker-hint is-muted" id="vldActionStatusHint" aria-live="polite"></div>
                <div class="vld-plan" id="vldInvalidPlan" aria-live="polite" hidden></div>
                <div class="vld-action-result d-none" id="vldActionResult" role="status"></div>
              </div>
            </section>

            <section class="vld-group vld-card-skipped d-none" id="vldResSkippedCard" aria-labelledby="vldResSkippedLabel">
              <div class="vld-group__sum">
                <div class="vld-icon" aria-hidden="true"><svg class="vld-mark vld-mark--errored" viewBox="0 0 16 16" focusable="false"><path pathLength="1" d="M4.5 8h7"/></svg></div>
                <div>
                  <div class="vld-num" id="vldResSkippedNum">0</div>
                  <div class="vld-label" id="vldResSkippedLabel">Пропущено: нет номера профиля</div>
                </div>
              </div>
              <p class="vld-group__note">Их не трогаем: без ответа сервиса проверки статус не меняется.</p>
            </section>
          </div>

        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Закрыть</button>
      </div>

    </div>
  </div>
</div>

<?php /* «Найти по списку»: вставленные строки → отмеченные аккаунты. Только
         ищет и отмечает, ничего не меняет — дальше обычные действия с
         отмеченными. Логика окна — assets/js/modules/find-by-list.js,
         поиск — POST /api/accounts/find-by-list. */ ?>
<div class="modal fade" id="findByListModal" tabindex="-1" aria-labelledby="findByListTitle" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="findByListTitle">
          <i class="fas fa-clipboard-list me-2" aria-hidden="true"></i>Найти по списку
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Закрыть"></button>
      </div>
      <div class="modal-body">
        <label class="form-label fw-semibold" for="findByListText">Вставьте список — по одной строке на аккаунт</label>
        <textarea class="form-control font-monospace find-list__text" id="findByListText" rows="9"
                  wrap="off" spellcheck="false" autocomplete="off"
                  placeholder="логин|пароль|ссылка|куки&#10;mail@example.com:пароль&#10;https://www.facebook.com/profile.php?id=61500000000001&#10;100012345678901"></textarea>
        <p class="find-list__hint">
          Подходят логины, почты, номера профилей и ссылки на профиль с номером,
          а также целые строки «логин|пароль|…» — панель сама возьмёт из них
          нужное. Ищется точное совпадение. Ничего не меняется: найденные
          аккаунты только отмечаются в таблице.
        </p>
        <div class="find-list__result" id="findByListResult" aria-live="polite" hidden></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Закрыть</button>
        <button type="button" class="btn btn-primary" id="findByListSubmit">
          <i class="fas fa-search me-1" aria-hidden="true"></i>Найти
        </button>
        <button type="button" class="btn btn-primary" id="findByListSelect" hidden>
          <i class="fas fa-check-square me-1" aria-hidden="true"></i><span>Отметить найденные</span>
        </button>
      </div>
    </div>
  </div>
</div>

<!-- Модалка переноса аккаунтов -->
<!-- Модальное окно: Массовый перенос аккаунтов (V3.0) -->
<div class="modal fade" id="transferAccountsModal" tabindex="-1" aria-labelledby="transferAccountsTitle" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="transferAccountsTitle">
          <i class="fas fa-exchange-alt me-2" aria-hidden="true"></i>
          Массовый перенос аккаунтов
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Закрыть"></button>
      </div>
      <div class="modal-body">
        
        <!-- Информация о лимитах -->
        <div class="alert alert-info small mb-3">
          <i class="fas fa-info-circle me-2"></i>
          <strong>Рекомендации:</strong><br>
          • Оптимально: <strong>1&nbsp;000–2&nbsp;000 строк</strong> за один запрос (обработка ~5–15 сек)<br>
          • Максимум: 50&nbsp;000 строк или 20&nbsp;МБ текста<br>
          • Для больших объёмов (от 10&nbsp;000) разбейте данные на части по 1&nbsp;000–2&nbsp;000 строк
        </div>
        
        <!-- Поле для ввода текста с ID -->
        <div class="mb-3">
          <label class="form-label fw-semibold">
            <i class="fas fa-paste me-1"></i>
            Вставьте текст с ID аккаунтов
          </label>
          <textarea 
            class="form-control font-monospace" 
            id="transferText" 
            rows="10" 
            placeholder="10abc123def456&#10;61xyz789qwe012&#10;&#10;Или строки содержащие ID:&#10;account_10abc123def456_some_data&#10;user: 61xyz789qwe012, status: active"
            style="resize: vertical; min-height: 150px;"></textarea>
          <small class="text-muted mt-1 d-block">
            <strong>Поддерживаемые форматы:</strong><br>
            • <strong>ID аккаунтов:</strong> Начинаются с <code>10</code> или <code>61</code>, затем 10-23 символа (буквы/цифры)<br>
            • <strong>Примеры:</strong> <code>61582480965170</code>, <code>61560904628043</code>, <code>10abc123def456789</code><br>
            • <strong>Длинные числа</strong> (от 11 цифр) и ссылки на профиль: ищутся по номеру профиля, затем по логину<br>
            • Короткий номер строки из таблицы (например, <code>701</code>) не распознаётся — для него есть «Найти по списку»<br>
            • Система автоматически извлечет все валидные ID из любого текста (даже из строк с разделителями)
          </small>
        </div>
        
        <!-- Выбор статуса — то же поле, что в «Изменить статус» (07.12.2026) -->
        <div class="mb-3">
          <label class="form-label fw-semibold" for="transferStatusInput">
            <i class="fas fa-tag me-1"></i>
            Статус
          </label>
          <input type="text" class="form-control" id="transferStatusInput"
                 placeholder="Начните вводить статус"
                 data-statuses="<?= e($statusPick['statuses']) ?>"
                 data-status-counts="<?= e($statusPick['counts']) ?>"
                 aria-describedby="transferStatusHint">
          <div class="status-picker-hint is-muted" id="transferStatusHint" aria-live="polite"></div>
          <div class="form-text">
            <i class="fas fa-search me-1"></i>
            Поиск выполняется в 3 колонках: <strong>id_soc_account</strong> (точное совпадение), <strong>social_url</strong> и <strong>cookies</strong> (вхождение)
          </div>
        </div>
        
        <!-- Дополнительные опции поиска -->
        <div class="mb-3">
          <label class="form-label fw-semibold">
            <i class="fas fa-cog me-1"></i>
            Опции поиска
          </label>
          <div class="form-check">
            <input class="form-check-input" type="checkbox" id="transferEnableLike">
            <label class="form-check-label" for="transferEnableLike">
              Использовать расширенный поиск (LIKE) по <code>social_url</code> и <code>cookies</code>
              <small class="text-muted d-block">
                <strong>Медленно.</strong> Если точное совпадение по <code>id_soc_account</code> не найдено, 
                искать вхождение ID в полях <code>social_url</code> и <code>cookies</code>. 
                Может значительно замедлить обработку больших объёмов.
              </small>
            </label>
          </div>
        </div>
        
        <!-- Предупреждение -->
        <div class="alert alert-warning small mb-0">
          <i class="fas fa-exclamation-triangle me-2"></i>
          <strong>Внимание:</strong> статус всех найденных аккаунтов поменяется сразу, без
          отдельного подтверждения. Отменить перенос можно в «Журнале» над таблицей.
        </div>
        
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
          <i class="fas fa-times me-1"></i>Отмена
        </button>
        <button type="button" class="btn btn-primary" id="applyTransferBtn">
          <i class="fas fa-check me-2"></i>Применить перенос
        </button>
      </div>
    </div>
  </div>
</div>

<!-- Модалка массового редактирования поля -->
<div class="modal fade" id="bulkFieldModal" tabindex="-1" aria-labelledby="bulkFieldTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="bulkFieldTitle"><i class="fas fa-edit me-2"></i>Массовое изменение поля</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Закрыть"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label" for="bulkFieldSelect">Поле</label>
          <select class="form-select" id="bulkFieldSelect">
            <?php foreach ($ALL_COLUMNS as $k => $title): if (in_array($k, ['id'])) continue; ?>
              <option value="<?= e($k) ?>"><?= e($title) ?> (<?= e($k) ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="mb-3">
          <label class="form-label" for="bulkFieldValue">Значение</label>
          <input type="text" class="form-control" id="bulkFieldValue" placeholder="Введите значение">
        </div>
        <div class="alert alert-warning small" id="bulkGlobalWarning" style="display: none;">
          <div class="fw-semibold mb-1">
            <i class="fas fa-exclamation-triangle me-1"></i>
            Вы собираетесь изменить поле <span class="bulk-global-field">—</span> для всех записей (без фильтров)
          </div>
          <p class="mb-2">
            Будут обновлены <strong><span class="bulk-global-count">0</span></strong> строк. Это действие нельзя отменить.
          </p>
          <div class="form-check">
            <input class="form-check-input" type="checkbox" id="bulkGlobalConfirm">
            <label class="form-check-label" for="bulkGlobalConfirm">
              Я понимаю последствия и подтверждаю массовое изменение
            </label>
          </div>
        </div>
        <div class="form-text">Будет применено ко всем выбранным записям<?= isset($filteredTotal) ? ' или ко всем по фильтру' : '' ?>.</div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
        <button type="button" class="btn btn-primary" id="applyBulkFieldBtn"><i class="fas fa-save me-2"></i>Применить</button>
      </div>
    </div>
  </div>
</div>

<script src="assets/vendor/bootstrap/bootstrap.bundle.min.js?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>"></script>
<script src="assets/vendor/nouislider/nouislider.min.js" defer></script>
<!-- Инлайны с конфигом. Они ОБЯЗАНЫ выполниться до бандлов: constants.js читает
     window.DashboardConfig.activeFiltersCount в момент загрузки, и если бандл
     окажется выше — ACTIVE_FILTERS_COUNT молча станет нулём, без ошибок в консоли. -->
<?php include __DIR__ . '/partials/dashboard/config-script.php'; ?>
<?php include __DIR__ . '/partials/dashboard/init-script.php'; ?>
<!-- Свой JS. Порядок и состав — в includes/AssetBundles.php.
     Два бандла, а не один: defer-скрипты выполняются после всех обычных, и
     объединение с ними поменяло бы порядок выполнения. -->
<?= AssetBundles::tags('dashboard.sync.js') ?>
<script>
document.getElementById('addAccountModal').dataset.uploadScript = <?= json_encode('assets/js/modules/dashboard-upload.js?v=' . (defined('ASSETS_VERSION') ? ASSETS_VERSION : '1'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<?= AssetBundles::tags('dashboard.defer.js', ' defer') ?>
</body>
</html>

