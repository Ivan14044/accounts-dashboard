<?php
// Манифест бандлов CSS/JS. Шаблон самодостаточен: не полагаемся на то, что
// контроллер уже подключил класс.
require_once __DIR__ . '/../includes/AssetBundles.php';
require_once __DIR__ . '/../includes/AnimatedIcons.php'; // значки с движением
require_once __DIR__ . '/../includes/Utils.php'; // format_count()

// Таблица страницы — во все ссылки и в формы поиска. Сервер берёт таблицу
// только из ?table= адреса: форма GET заменяет весь адрес, и до 05.12.2026
// «Применить», «Сбросить» и «На главную» отсюда открывали accounts.
// Стережёт tests/test_sidebar_other_pages.php.
$pageTable = isset($currentTable) && is_string($currentTable) && $currentTable !== '' ? $currentTable : 'accounts';
$pageTableQuery = $pageTable !== 'accounts' ? '?table=' . urlencode($pageTable) : '';
?>
<!DOCTYPE html>
<?php /* mac-ui — вид «как Почта на Маке» (assets/css/core-mac.css), с 05.12.2026
         как на главной: колонка со статусами слева, уже 1200px — шторкой. */ ?>
<html lang="ru" data-bs-theme="light" class="mac-ui">
<head>
  <meta charset="utf-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <!-- Тема до отрисовки; data-theme-mode — для переключателя в колонке (как на главной) -->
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
  <title>Избранные аккаунты - Dashboard</title>
  <link rel="icon" type="image/svg+xml" href="assets/favicon.svg">
  <link href="assets/vendor/bootstrap/bootstrap.min.css" rel="stylesheet">
  <link href="assets/vendor/fontawesome/css/all.min.css" rel="stylesheet">
  <!-- Свой CSS: один бандл, если он собран, иначе исходные core-*.css (см. AssetBundles) -->
<?= AssetBundles::tags('core.css') ?>

  <style>
    /* ── Page surface + nav (tokenized, theme-aware) ── */
    body { background: var(--gray-50); }
    [data-bs-theme="dark"] body { background: #0A0A0F; }
    .page-nav {
      background: var(--bg-primary);
      border-bottom: 1px solid var(--color-border);
      box-shadow: var(--shadow-xs);
    }
    .page-theme-toggle {
      width: 38px; height: 38px;
      display: inline-flex; align-items: center; justify-content: center;
      border: 1px solid var(--color-border); border-radius: var(--radius-md);
      background: var(--bg-primary); color: var(--color-text-secondary);
      cursor: pointer;
      transition: color .15s ease, border-color .15s ease, background-color .15s ease;
    }
    .page-theme-toggle:hover { color: var(--color-text); border-color: var(--color-border-hover); }
    .page-theme-toggle:active { transform: scale(0.96); }
    .page-theme-toggle:focus-visible { outline: 2px solid var(--primary-500); outline-offset: 2px; }

    /* ── Favorites header — чистый, с warning-акцентом (без glassmorphism/градиента) ── */
    .favorites-header {
      display: flex; align-items: center; justify-content: space-between;
      flex-wrap: wrap; gap: var(--space-4);
      background: var(--bg-primary);
      border: 1px solid var(--color-border);
      border-left: 3px solid var(--warning-500);
      border-radius: var(--radius-xl);
      padding: var(--space-5) var(--space-6);
      margin-bottom: var(--space-6);
      box-shadow: var(--shadow-sm);
    }
    .favorites-header h1 {
      margin: 0; font-size: var(--font-size-2xl); font-weight: 700; letter-spacing: -0.02em;
      color: var(--color-text); display: flex; align-items: center; gap: var(--space-3);
    }
    .favorites-header h1 i { color: var(--warning-500); }
    .favorites-count {
      font-size: var(--font-size-sm); font-weight: 500; color: var(--color-text-secondary);
      background: var(--bg-secondary); border: 1px solid var(--color-border);
      padding: var(--space-2) var(--space-4); border-radius: var(--radius-full);
    }
    .favorites-count strong { color: var(--warning-600); font-weight: 700; }
    [data-bs-theme="dark"] .favorites-count strong { color: #fbbf24; }
    @media (max-width: 479.98px) {
      .favorites-search { flex-wrap: wrap; }
      .favorites-search > .position-relative { flex-basis: 100%; }
      .favorites-search > button { flex: 1; }
    }
  </style>
</head>
<body class="favorites-page">
<div class="mac-wall" aria-hidden="true"></div>

  <?php include __DIR__ . '/partials/dashboard/sidebar.php'; ?>

  <!-- Навигация -->
  <nav class="navbar navbar-expand page-nav mb-4">
    <div class="container-fluid px-4">
      <?php /* Колонка шторкой — кнопка видна только уже 1200px (core-mac.css) */ ?>
      <button type="button" class="header-action-btn sb-open" id="sbOpenBtn" aria-controls="macSidebar" aria-expanded="false" aria-label="Статусы и разделы" title="Статусы и разделы">
        <svg class="sb-open-i" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><rect x="3.5" y="5" width="17" height="14" rx="3"/><path d="M9.5 5v14"/><path d="M5.8 8.5h1.6M5.8 11h1.6"/></svg>
      </button>
      <a class="navbar-brand fw-bold" href="index.php<?= e($pageTableQuery) ?>">
        <i class="fas fa-chart-line text-primary me-2"></i>
        Dashboard
      </a>
      <div class="page-nav-actions d-flex align-items-center gap-3">
        <span class="text-muted small fw-medium page-nav-user">
          <i class="fas fa-user-circle me-1 text-primary"></i>
          <?php 
          $username = 'Пользователь';
          if (function_exists('getCurrentUser')) {
              try {
                  $username = getCurrentUser();
              } catch (Exception $e) {
                  $username = $_SESSION['username'] ?? 'Пользователь';
              }
          } else {
              $username = $_SESSION['username'] ?? 'Пользователь';
          }
          echo htmlspecialchars($username, ENT_QUOTES, 'UTF-8');
          ?>
        </span>
        <div class="vr mx-1"></div>
        <button type="button" id="themeToggle" class="page-theme-toggle" title="Тёмная тема" aria-pressed="false" aria-label="Переключить тему">
          <?= AnimatedIcons::html('theme') ?>
        </button>
        <a href="index.php<?= e($pageTableQuery) ?>" class="btn btn-sm btn-outline-primary rounded-pill page-nav-back">
          <?= AnimatedIcons::html('arrow-left', 'me-1') ?> Назад
        </a>
        <form method="POST" action="logout.php" style="margin:0;display:inline">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(getCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
          <button type="submit" class="btn btn-sm btn-outline-danger rounded-circle" title="Выйти из системы" style="width: 32px; height: 32px; padding: 0; display: inline-flex; align-items: center; justify-content: center;">
            <?= AnimatedIcons::html('logout') ?>
          </button>
        </form>
      </div>
    </div>
  </nav>
  <div class="workspace-subnav container-fluid"><?php include __DIR__ . '/partials/dashboard/workspace-nav.php'; ?></div>

  <!-- Основной контент -->
  <main class="container-fluid px-4 pb-5" data-list-page="favorites" data-page="<?= (int)$page ?>" data-list-error="<?= isset($errorMessage) ? 'true' : 'false' ?>">
    
    <!-- Заголовок -->
    <div class="favorites-header">
      <h1>
        <i class="fas fa-star"></i>
        Избранные аккаунты
      </h1>
      <div class="favorites-count">
        Всего: <strong><?= format_count($filteredTotal) ?></strong>
      </div>
    </div>
    
    <?php if (isset($errorMessage)): ?>
    <div class="alert alert-danger shadow-sm rounded-xl">
      <i class="fas fa-exclamation-triangle me-2"></i>
      <?= htmlspecialchars($errorMessage) ?>
    </div>
    <?php endif; ?>
    
    <?php if (!empty($rows) || $q !== ''): ?>
    <!-- Поиск -->
    <div class="card card-modern mb-4">
      <div class="card-body p-3">
        <form method="get" class="favorites-search d-flex gap-2">
          <?php if ($pageTableQuery !== ''): ?><input type="hidden" name="table" value="<?= e($pageTable) ?>"><?php endif; ?>
          <div class="flex-grow-1 position-relative">
            <i class="fas fa-search position-absolute text-muted" style="top: 50%; left: 16px; transform: translateY(-50%);"></i>
            <input 
              type="search" 
              enterkeyhint="search" autocapitalize="off" autocorrect="off" spellcheck="false"
              name="q" 
              class="form-control" 
              aria-label="Поиск в избранном"
              placeholder="Логин, email или имя"
              value="<?= htmlspecialchars($q) ?>"
              style="padding-left: 40px; border-radius: var(--radius-lg);"
            >
          </div>
          <button type="submit" class="btn btn-primary" style="border-radius: var(--radius-lg); padding: 0 24px;">
            Найти
          </button>
          <?php if ($q !== ''): ?>
          <a href="favorites.php<?= e($pageTableQuery) ?>" class="btn btn-outline-secondary" title="Сбросить поиск" style="border-radius: var(--radius-lg);">
            <?= AnimatedIcons::html('x') ?>
          </a>
          <?php endif; ?>
        </form>
      </div>
    </div>
    
    <?php endif; ?>

    <?php if (empty($rows) && $q === ''): ?>
    <div class="empty-state">
      <i class="fas fa-star text-warning fs-1 mb-3" aria-hidden="true"></i>
      <h3 class="empty-state-title">Нет избранных аккаунтов</h3>
      <p class="empty-state-desc">Нажмите на звёздочку рядом с аккаунтом в главной таблице, чтобы добавить его в избранное.</p>
      <a href="index.php<?= e($pageTableQuery) ?>" class="btn btn-primary rounded-pill">
        <?= AnimatedIcons::html('arrow-left', 'me-2') ?> Вернуться к дашборду
      </a>
    </div>
    <?php elseif (empty($rows)): ?>
    <div class="empty-state">
      <h3 class="empty-state-title">В избранном ничего не найдено</h3>
      <p class="empty-state-desc">Измените запрос или сбросьте поиск.</p>
    </div>
    <?php else: ?>
    <!-- Таблица -->
    <div class="dashboard-table">
      <div class="dashboard-table__inner">
        <div class="dashboard-table__scroll" style="max-height: 60vh;">
          <table class="ac-table" id="accountsTable">
            <thead>
              <tr>
                <th style="min-width: 80px;">ID</th>
                <th class="text-center ac-cell--checkbox" style="width:60px;" title="Избранное"><i class="fas fa-star text-warning"></i></th>
                <th style="min-width: 150px;">Логин</th>
                <th style="min-width: 200px;">Email</th>
                <th style="min-width: 120px;">Имя</th>
                <th style="min-width: 120px;">Фамилия</th>
                <th style="min-width: 140px;">Статус</th>
                <th class="ac-cell--actions text-center">Действия</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($rows as $r): ?>
              <tr data-id="<?= (int)$r['id'] ?>">
                <td class="fw-bold text-primary">#<?= (int)$r['id'] ?></td>
                <td class="favorite-cell text-center ac-cell--checkbox" data-account-id="<?= (int)$r['id'] ?>">
                  <button
                    type="button"
                    class="btn btn-link favorite-btn p-0 active"
                    data-account-id="<?= (int)$r['id'] ?>"
                    title="Удалить из избранного"
                    style="font-size: 1.25rem;">
                    <i class="fas fa-star text-warning filter-drop-shadow"></i>
                  </button>
                </td>
                <td class="fw-medium"><?= htmlspecialchars($r['login'] ?? '') ?></td>
                <td><span class="text-muted"><i class="fas fa-envelope me-2 opacity-50"></i><?= htmlspecialchars($r['email'] ?? '') ?></span></td>
                <td><?= htmlspecialchars($r['first_name'] ?? '') ?></td>
                <td><?= htmlspecialchars($r['last_name'] ?? '') ?></td>
                <td>
                  <?php $st = $r['status'] ?? ''; ?>
                  <span class="badge <?= $st !== '' ? 'bg-secondary' : 'badge-empty-status' ?> px-3 py-2 rounded-pill shadow-sm">
                    <?= $st !== '' ? htmlspecialchars($st) : 'Пустой статус' ?>
                  </span>
                </td>
                <td class="ac-cell--actions text-center">
                  <a href="view.php?id=<?= (int)$r['id'] ?>" class="btn-table-open">
                    <?= AnimatedIcons::html('arrow-right') ?> Открыть
                  </a>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
      
      <?php if ($pages > 1): ?>
      <div class="dashboard-table__footer">
        <div class="dashboard-table__counter">
          Найдено: <span class="dashboard-table__counter-value"><?= format_count($filteredTotal) ?></span>
          <span class="ms-2">Стр. <strong><?= $page ?></strong> из <?= $pages ?></span>
        </div>
        <nav>
          <ul class="pagination pagination-modern m-0">
            <li class="page-item <?= $page==1?'disabled':'' ?>">
              <a class="page-link" href="?page=1<?= $q !== '' ? '&q=' . urlencode($q) : '' ?>">
                <i class="fas fa-angle-double-left"></i>
              </a>
            </li>
            <li class="page-item <?= $page==1?'disabled':'' ?>">
              <a class="page-link" href="?page=<?= $prev ?><?= $q !== '' ? '&q=' . urlencode($q) : '' ?>">
                <i class="fas fa-angle-left"></i>
              </a>
            </li>
            <?php foreach ($pageNumbers as $pnum): ?>
            <li class="page-item <?= $pnum==$page?'active':'' ?>">
              <a class="page-link" href="?page=<?= $pnum ?><?= $q !== '' ? '&q=' . urlencode($q) : '' ?>">
                <?= $pnum ?>
              </a>
            </li>
            <?php endforeach; ?>
            <li class="page-item <?= $page==$pages?'disabled':'' ?>">
              <a class="page-link" href="?page=<?= $next ?><?= $q !== '' ? '&q=' . urlencode($q) : '' ?>">
                <i class="fas fa-angle-right"></i>
              </a>
            </li>
            <li class="page-item <?= $page==$pages?'disabled':'' ?>">
              <a class="page-link" href="?page=<?= $pages ?><?= $q !== '' ? '&q=' . urlencode($q) : '' ?>">
                <i class="fas fa-angle-double-right"></i>
              </a>
            </li>
          </ul>
        </nav>
      </div>
      <?php endif; ?>
    </div>
    
    <?php endif; ?>
  </main>
  
  <script src="assets/vendor/bootstrap/bootstrap.bundle.min.js?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>"></script>
  <script src="assets/js/toast.js?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>"></script>
  <script>
    window.DashboardConfig = window.DashboardConfig || {};
    window.DashboardConfig.csrfToken = <?= json_encode((string)getCsrfToken(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_APOS) ?>;
    // Таблица — для закреплённых статусов в колонке (свой список у каждой таблицы)
    window.DashboardConfig.currentTable = <?= json_encode((string)(isset($currentTable) ? $currentTable : 'accounts'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_APOS) ?>;
  </script>
  <?php /* Колонка: константы (ключ хранения) → список статусов (закреплённые,
           поиск) → сама колонка. Запуск — ниже, после загрузки страницы. */ ?>
  <script src="assets/js/modules/constants.js?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>"></script>
  <script src="assets/js/modules/dialogs.js?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>"></script>
  <script src="assets/js/modules/status-filter.js?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>"></script>
  <script src="assets/js/modules/status-folders.js?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>"></script>
  <script src="assets/js/modules/sidebar-motion.js?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>"></script>
  <script src="assets/js/modules/sidebar.js?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>"></script>
  <script src="assets/js/modules/sidebar-folders.js?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>"></script>
  <script src="assets/js/list-refresh.js?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>"></script>
  <script src="assets/js/favorites.js?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>"></script>
  <script>
    // На главной колонку запускает dashboard-main.js; favorites.js — общий с
    // главной и карточкой аккаунта, поэтому запуск здесь, в шаблоне.
    document.addEventListener('DOMContentLoaded', function () {
      if (window.DashboardSidebar) window.DashboardSidebar.init();
    });
  </script>
  <script src="assets/js/mobile-touch.js?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" defer></script>
  <script src="assets/js/theme-toggle.js?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" defer></script>
</body>
</html>
