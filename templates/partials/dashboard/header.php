<?php require_once __DIR__ . '/../../../includes/AnimatedIcons.php'; /* значки с движением — партиал самодостаточен */ ?>
<header class="modern-header workspace-header">
  <?php /* Колонка «как Почта на Маке» шторкой — кнопка видна только уже 1200px
           (core-mac.css); шире колонка стоит слева всегда. header-action-btn —
           ради размера под палец из core-touch.css. Поведение — modules/sidebar.js. */ ?>
  <button type="button" class="header-action-btn sb-open" id="sbOpenBtn" aria-controls="macSidebar" aria-expanded="false" aria-label="Статусы и разделы" title="Статусы и разделы">
    <svg class="sb-open-i" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><rect x="3.5" y="5" width="17" height="14" rx="3"/><path d="M9.5 5v14"/><path d="M5.8 8.5h1.6M5.8 11h1.6"/></svg>
  </button>
  <a class="workspace-brand" href="index.php" aria-label="Dashboard — главная">
    <?php require_once __DIR__ . '/../../../includes/SidebarModel.php'; ?>
    <span class="workspace-brand-mark"><?= SidebarModel::brandMarkSvg('hdLogo') ?></span>
    <span>Dashboard</span>
  </a>
  <?php include __DIR__ . '/workspace-nav.php'; ?>
  <!-- Левая часть: профиль -->
  <div class="modern-header-left">
    <!-- Профиль пользователя -->
    <button type="button" class="user-profile" id="userProfileDropdown" data-bs-toggle="dropdown" aria-expanded="false">
      <div class="user-avatar">
        <?php
        $username = getCurrentUser();
        $initial = mb_strtoupper(mb_substr($username, 0, 1, 'UTF-8'), 'UTF-8');
        echo e($initial);
        ?>
      </div>
      <?php /* title — потому что длинная строка подключения обрезается многоточием */ ?>
      <span class="user-name" title="<?= e($username) ?>"><?= e($username) ?></span>
      <i class="fas fa-chevron-down user-dropdown-icon" aria-hidden="true"></i>
    </button>

    <!-- Dropdown меню профиля -->
    <ul class="dropdown-menu" aria-labelledby="userProfileDropdown">
      <li><a class="dropdown-item" href="index.php"><i class="fas fa-home me-2" aria-hidden="true"></i>Главная</a></li>
      <li><a class="dropdown-item" href="bundles.php"><i class="fas fa-link me-2" aria-hidden="true"></i>Связки</a></li>
      <li><a class="dropdown-item" href="admin_logs.php"><i class="fas fa-shield-alt me-2" aria-hidden="true"></i>Журнал действий</a></li>
      <li><a class="dropdown-item" href="export_logs.php"><i class="fas fa-download me-2" aria-hidden="true"></i>Журнал выгрузок</a></li>
      <li><a class="dropdown-item" href="log.php"><i class="fas fa-file-alt me-2" aria-hidden="true"></i>Системные логи</a></li>
      <li><hr class="dropdown-divider"></li>
      <li>
        <form method="POST" action="logout.php" style="margin:0">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(getCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
          <button type="submit" class="dropdown-item"><i class="fas fa-sign-out-alt me-2" aria-hidden="true"></i>Выйти</button>
        </form>
      </li>
    </ul>

    <!-- Выбор таблицы -->
    <?php if (!empty($availableTables) && count($availableTables) > 1): ?>
    <div class="table-selector dropdown">
      <button class="btn btn-sm btn-ghost dropdown-toggle" id="tableSelector" data-bs-toggle="dropdown" aria-expanded="false" title="Выбор таблицы">
        <i class="fas fa-database me-1" aria-hidden="true"></i>
        <span class="text-truncate"><?= e($currentTable ?? 'accounts') ?></span>
      </button>
      <ul class="dropdown-menu" aria-labelledby="tableSelector" style="max-height:300px;overflow-y:auto">
        <?php foreach ($availableTables as $t): ?>
        <li>
          <a class="dropdown-item<?= ($t === ($currentTable ?? 'accounts')) ? ' active' : '' ?>"
             href="?table=<?= urlencode($t) ?>">
            <i class="fas fa-table me-2 text-muted" aria-hidden="true"></i><?= e($t) ?>
          </a>
        </li>
        <?php endforeach; ?>
      </ul>
    </div>
    <?php endif; ?>

    <!-- Иконки действий -->
    <div class="header-actions">
      <button class="header-action-btn" id="themeToggle" type="button" title="Тёмная тема" aria-pressed="false" aria-label="Включить тёмную тему">
        <?= AnimatedIcons::html('theme') ?>
      </button>
      <button class="header-action-btn" id="autoRefreshToggle" title="Автообновление" aria-label="Включить автообновление" aria-pressed="false">
        <?= AnimatedIcons::html('refresh') ?>
      </button>
      <button class="header-action-btn" data-bs-toggle="modal" data-bs-target="#settingsModal" title="Настройки" aria-label="Настройки">
        <?= AnimatedIcons::html('settings') ?>
      </button>
      <a href="trash.php<?= !empty($currentTable) && $currentTable !== 'accounts' ? '?table=' . urlencode($currentTable) : '' ?>" class="header-action-btn" title="Корзина">
        <?= AnimatedIcons::html('trash') ?>
      </a>
    </div>
  </div>

  <!-- Правая часть: индикатор БД -->
  <div class="modern-header-right">
    <div class="db-status-indicator">
      <span class="db-status-dot"></span>
      <span class="db-status-text">Подключено</span>
    </div>
  </div>
</header>
