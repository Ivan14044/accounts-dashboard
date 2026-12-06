<?php
/**
 * Основной контейнер таблицы
 */
?>
<section class="dashboard-table card" id="accountsTableSection" data-module="accounts-table">
  <div class="dashboard-table__inner">
    <!-- Слот плашки о режиме поиска. Пустой div остаётся в DOM всегда:
         обновление без перезагрузки просто меняет его содержимое. -->
    <div id="searchNoticeSlot"><?php include __DIR__ . '/search-notice.php'; ?></div>
    <?php include __DIR__ . '/toolbar.php'; ?>
    <?php include __DIR__ . '/header.php'; ?>
    <div class="dashboard-table__body" role="region" aria-label="Список аккаунтов">
      <div class="dashboard-table__scroll" id="tableWrap">
        <table class="ac-table table-hover" id="accountsTable" role="grid" aria-rowcount="<?= (int)$filteredTotal ?>">
          <?php include __DIR__ . '/columns.php'; ?>
          <?php include __DIR__ . '/rows.php'; ?>
        </table>
      </div>
      <div class="dashboard-table__loader" id="tableLoading" role="status" aria-live="polite">
        <?php /* Кольцо и плашка — assets/css/ring-loader.css */ ?>
        <div class="table-loading-card">
          <span class="ring-loader ring-loader--sm" aria-hidden="true"><i></i><i></i><i></i><i></i></span>
          <span class="loading-text">Загружаем данные…</span>
        </div>
      </div>
    </div>
    <?php include __DIR__ . '/footer.php'; ?>
  </div>
</section>
