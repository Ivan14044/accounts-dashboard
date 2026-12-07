<?php
/**
 * Страница просмотра истории изменений аккаунта (Audit Log)
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/AnimatedIcons.php'; // значки кнопок с движением
require_once __DIR__ . '/includes/Utils.php';
require_once __DIR__ . '/includes/AccountsService.php';
require_once __DIR__ . '/includes/AuditLogger.php';
require_once __DIR__ . '/includes/SidebarModel.php'; // значок «Кольцо» в шапке

// Проверяем авторизацию
requireAuth();
checkSessionTimeout();

$accountId = (int)get_param('id', '0');
if ($accountId <= 0) {
    http_response_code(400);
    exit('Invalid account ID');
}

$service = new AccountsService($tableName);
$account = $service->getAccountById($accountId);

if (!$account) {
    http_response_code(404);
    exit('Account not found');
}

$auditLogger = AuditLogger::getInstance();
$history = $auditLogger->getAccountHistory($accountId, 200);

?><!DOCTYPE html>
<html lang="ru" class="mac-ui mac-solo">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <script>
      (function(){try{var t=localStorage.getItem('dashboard-theme');
        if(!t){t=(window.matchMedia&&matchMedia('(prefers-color-scheme: dark)').matches)?'dark':'light';}
        document.documentElement.setAttribute('data-bs-theme',t);}catch(e){}})();
    </script>
    <title>История изменений #<?= $accountId ?> - Dashboard</title>
    <?php /* Значок вкладки: без него браузер сам просит /favicon.ico, а его на сайте нет
             (на проде 06.12.2026 страница давала из-за этого неудачный запрос). */ ?>
    <link rel="icon" type="image/svg+xml" href="assets/favicon.svg">
    <link rel="alternate icon" href="assets/favicon.svg">
    <link href="assets/vendor/bootstrap/bootstrap.min.css" rel="stylesheet">
    <link href="assets/vendor/fontawesome/css/all.min.css" rel="stylesheet">
    <link href="assets/css/core-base.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
    <link href="assets/css/core-theme.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
    <link href="assets/css/core-mobile.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
    <link href="assets/css/core-design-v2.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
    <link href="assets/css/core-dark.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
    <!-- Каркас страниц без колонки: шапка-стекло, лист, «было → стало» -->
    <link href="assets/css/solo-pages.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
    <style>
        /* Цвета — только токены материала главной (--mac-*): готовых цветов
           и отдельного блока тёмной темы здесь нет. До 06.12.2026 запись
           была с синей полосой слева, «было» — жёлтым, «стало» — зелёным. */
        .history-item {
            padding: 14px 0;
            border-top: 1px solid var(--mac-sep);
        }
        .history-item:first-child { border-top: 0; padding-top: 2px; }
        .history-item:last-child { padding-bottom: 2px; }
        .history-who { color: var(--mac-ink-2); font-size: .8125rem; }
        .history-when { color: var(--mac-ink-2); font-size: .8125rem; font-variant-numeric: tabular-nums; }
        /* Длинные значения (токены, cookies) переносятся, а не ломают вёрстку */
        .old-value code,
        .new-value code {
            display: block;
            color: inherit;
            font-size: inherit;
            white-space: pre-wrap;
            word-break: break-all;
            overflow-wrap: anywhere;
        }
    </style>
    <!-- Мобильный слой: после стилей страницы (см. шапку файла) -->
    <!-- Значки кнопок с движением (includes/AnimatedIcons.php): до мобильного слоя, как в бандле core.css -->
    <link href="assets/css/animated-icons.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
    <link href="assets/css/core-touch.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
    <!-- Материал главной (обои, токены --mac-*): последним, как в бандле core.css -->
    <link href="assets/css/core-mac.css?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" rel="stylesheet">
</head>
<body>
<div class="mac-wall" aria-hidden="true"></div>
    <header class="solo-nav">
        <a class="solo-nav__brand" href="index.php" title="К таблице аккаунтов">
            <span class="solo-nav__mark"><?= SidebarModel::brandMarkSvg('hsLogo') ?></span>
            <span>Dashboard</span>
        </a>
        <div class="solo-nav__actions">
            <button type="button" id="themeToggle" class="btn btn-sm" title="Тёмная тема" aria-pressed="false" aria-label="Переключить тему">
                <?= AnimatedIcons::html('theme') ?>
            </button>
            <a href="view.php?id=<?= $accountId ?>" class="btn btn-sm">
                <?= AnimatedIcons::html('arrow-left') ?>
                Назад к аккаунту
            </a>
        </div>
    </header>

    <main class="solo-main solo-main--narrow">
        <section class="solo-sheet">
            <div class="solo-sheet__head">
                <h1 class="solo-sheet__title">
                    <i class="fas fa-history me-2" aria-hidden="true"></i>История изменений аккаунта #<?= $accountId ?>
                </h1>
            </div>
            <div class="solo-sheet__body">
                <?php if (empty($history)): ?>
                    <div class="solo-empty">
                        <i class="fas fa-history fa-3x mb-3" aria-hidden="true"></i>
                        <p>История изменений пуста</p>
                    </div>
                <?php else: ?>
                    <div class="history-list">
                        <?php foreach ($history as $item): ?>
                            <div class="history-item">
                                <div class="d-flex justify-content-between align-items-start flex-wrap gap-1 mb-2">
                                    <div>
                                        <span class="solo-pill field-name"><?= htmlspecialchars($item['field_name']) ?></span>
                                        <span class="history-who ms-2">
                                            <?= htmlspecialchars($item['changed_by']) ?>
                                        </span>
                                    </div>
                                    <span class="history-when text-nowrap">
                                        <?= date('d.m.Y H:i:s', strtotime($item['changed_at'])) ?>
                                    </span>
                                </div>

                                <?php if (!empty($item['old_value'])): ?>
                                    <div class="old-value solo-old mb-2">
                                        <span class="solo-old__label">Было</span>
                                        <code><?= htmlspecialchars($item['old_value']) ?></code>
                                    </div>
                                <?php endif; ?>

                                <?php if (!empty($item['new_value'])): ?>
                                    <div class="new-value solo-new">
                                        <span class="solo-new__label">Стало</span>
                                        <code><?= htmlspecialchars($item['new_value']) ?></code>
                                    </div>
                                <?php endif; ?>

                                <?php if (!empty($item['ip_address'])): ?>
                                    <span class="history-who d-block mt-2">
                                        <i class="fas fa-network-wired me-1" aria-hidden="true"></i>
                                        IP: <?= htmlspecialchars($item['ip_address']) ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <script src="assets/vendor/bootstrap/bootstrap.bundle.min.js?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>"></script>
    <script src="assets/js/theme-toggle.js?v=<?= defined('ASSETS_VERSION') ? ASSETS_VERSION : time() ?>" defer></script>
</body>
</html>
