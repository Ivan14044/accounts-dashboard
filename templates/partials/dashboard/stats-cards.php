<?php require_once __DIR__ . '/../../../includes/Utils.php'; /* format_count() — партиал самодостаточен */ ?>
<!-- Статистические карточки -->
<div class="stats-grid" id="statsRow">
  <!-- Прелоадер для статистических карточек (скрыт по умолчанию, показывается только при обновлении) -->
  <div class="stats-loading-overlay" id="statsLoading" style="display: none;">
    <div class="text-center">
      <span class="ring-loader" aria-hidden="true"><i></i><i></i><i></i><i></i></span>
    </div>
  </div>
  <!-- Общая статистика -->
  <div class="stat-card fade-in" data-card="total">
    <button type="button" class="stat-card-hide-btn" data-card="total" title="Скрыть карточку" aria-label="Скрыть карточку">
      <i class="fas fa-eye-slash" aria-hidden="true"></i>
    </button>
    <?php /* .stat-main — левая колонка выделенной карточки: подпись, число и
             прирост за сутки. Спарклайн лежит рядом отдельным блоком, поэтому
             карточка выкладывается в строку и остаётся такой же низкой, как
             остальные. У обычных карточек этой обёртки нет — она им не нужна. */ ?>
    <div class="stat-main">
      <div class="stat-header">
        <h3 class="stat-title">Всего аккаунтов</h3>
      </div>
      <div class="stat-value"><?= format_count((int)$totals['all']) ?></div>
      <?php if ($recentAll !== null): ?>
      <div class="stat-change positive">
        <i class="fas fa-arrow-up" aria-hidden="true"></i>
        <span>+<?= format_count((int)$recentAll) ?> за 24ч</span>
      </div>
      <?php endif; ?>
    </div>
    <?php
    /* === 7-day sparkline ===
       $dailyTotals — массив из 7 кумулятивных значений (StatisticsService::getDailyTotals).
       Рендерим только если есть данные и есть видимая динамика.  */
    if (!empty($dailyTotals) && count($dailyTotals) >= 2):
      $sMin = min($dailyTotals);
      $sMax = max($dailyTotals);
      $sRange = max(1, $sMax - $sMin);
      $w = 100; // viewBox width
      $h = 32;  // viewBox height
      $stepX = $w / (count($dailyTotals) - 1);
      $points = [];
      foreach ($dailyTotals as $i => $val) {
          $x = $i * $stepX;
          $y = $h - (($val - $sMin) / $sRange) * ($h - 4) - 2; // 2px breathing space
          $points[] = round($x, 2) . ',' . round($y, 2);
      }
      $linePath = 'M ' . implode(' L ', $points);
      $areaPath = $linePath . ' L ' . round($w, 2) . ',' . $h . ' L 0,' . $h . ' Z';
      $lastPoint = end($points);
      [$lastX, $lastY] = array_map('floatval', explode(',', $lastPoint));
    ?>
    <svg class="sparkline" viewBox="0 0 <?= $w ?> <?= $h ?>" preserveAspectRatio="none" aria-hidden="true">
      <defs>
        <linearGradient id="sparkline-gradient" x1="0" x2="0" y1="0" y2="1">
          <stop offset="0%" stop-color="currentColor" stop-opacity="0.25"/>
          <stop offset="100%" stop-color="currentColor" stop-opacity="0"/>
        </linearGradient>
      </defs>
      <path class="sparkline__area" d="<?= e($areaPath) ?>"/>
      <path class="sparkline__path" d="<?= e($linePath) ?>"/>
      <circle class="sparkline__dot" cx="<?= e((string)$lastX) ?>" cy="<?= e((string)$lastY) ?>" r="2.2"/>
    </svg>
    <?php endif; ?>
  </div>

  <!-- Пустые статусы -->
  <div class="stat-card fade-in <?= $emptyStatusCount > 0 ? '' : 'd-none force-hidden' ?>" data-card="empty_status" <?= $emptyStatusCount > 0 ? '' : 'hidden' ?>>
    <button type="button" class="stat-card-hide-btn" data-card="empty_status" title="Скрыть карточку" aria-label="Скрыть карточку">
      <i class="fas fa-eye-slash" aria-hidden="true"></i>
    </button>
    <div class="stat-header">
      <h3 class="stat-title">Пустые статусы</h3>
    </div>
    <div class="stat-value" id="emptyStatusCount"><?= $emptyStatusCount > 0 ? format_count($emptyStatusCount) : '-' ?></div>
    <?php
      // Раньше кнопка «Управление» вела на empty_status_page.php, которой в
      // проекте нет (404). Теперь показывает эти аккаунты в таблице — тот же
      // фильтр «Пустой статус», что в списке «Статус» и в колонке. Таблица
      // сохраняется: партиал не полагается на scope, без $currentTable — accounts.
      $scTable = isset($currentTable) && is_string($currentTable) && $currentTable !== '' ? $currentTable : 'accounts';
      $scEmptyHref = 'index.php?empty_status=1' . ($scTable !== 'accounts' ? '&table=' . urlencode($scTable) : '');
    ?>
    <div class="stat-action">
      <?php /* Тихая кнопка, а не btn-warning: жёлтой на главной больше нет, а
               акцент оставлен одной главной кнопке экрана («Добавить аккаунт»). */ ?>
      <a href="<?= e($scEmptyHref) ?>" class="btn btn-sm btn-outline-secondary">
        <i class="fas fa-filter me-1" aria-hidden="true"></i>
        Показать
      </a>
    </div>
  </div>

  <!-- Email + 2FA -->
  <?php /* hidden — не ошибка. custom-cards.js при запуске (initializeCustomCards →
           renderCustomCardsOnDashboard) БЕЗУСЛОВНО удаляет все карточки
           data-card="custom:*" и заново рисует только сохранённые пользователем.
           Эта серверная карточка поэтому жила лишь до ответа /api/settings:
           мелькала и исчезала, а фильтры и таблица под ней подпрыгивали
           (замер 2026-09-26: сдвиг вёрстки 0,07 на телефоне при каждой загрузке).
           Итоговый вид страницы тот же, пропало только мелькание. Если скрипт
           не загрузится, карточки просто не будет — как и сейчас после загрузки. */ ?>
  <div class="stat-card fade-in" data-card="custom:email_twofa" hidden>
    <button type="button" class="stat-card-hide-btn" data-card="custom:email_twofa" title="Скрыть карточку" aria-label="Скрыть карточку">
      <i class="fas fa-eye-slash" aria-hidden="true"></i>
    </button>
    <div class="stat-header">
      <h3 class="stat-title">Email + 2FA</h3>
    </div>
    <div class="stat-value"><?= format_count($countEmailTwoFa) ?></div>
  </div>

  <!-- Статистика по статусам -->
  <?php
  foreach ($byStatus as $stName => $cnt):
    // Пустой статус пропускаем: для него выше есть отдельная карточка
    // «Пустые статусы» (data-card="empty_status") с тем же числом. Без этого
    // на дашборде рисовалась вторая карточка с пустым заголовком — рамка,
    // число и никакой подписи (видно на мобильном скриншоте в аудите).
    if ($stName === '' || $stName === null) {
        continue;
    }
    $cardKey = status_card_key((string)$stName);
    $legacyCardKey = 'status:' . preg_replace('~[^a-z0-9_]+~i', '_', $stName);
  ?>
  <div class="stat-card fade-in" data-card="<?= e($cardKey) ?>" data-status="<?= e($stName) ?>"
       <?php if ($legacyCardKey !== $cardKey): ?>data-card-legacy="<?= e($legacyCardKey) ?>"<?php endif; ?>>
    <button type="button" class="stat-card-hide-btn" data-card="<?= e($cardKey) ?>" title="Скрыть карточку" aria-label="Скрыть карточку">
      <i class="fas fa-eye-slash" aria-hidden="true"></i>
    </button>
    <div class="stat-header">
      <?php
      /* Имена статусов приходят из базы как есть и бывают длинными
         (yaroslav_rychnoy_farm_2). Браузер такое слово рвёт в произвольном
         месте — «TRASH_DOCUMEN / T_2». <wbr> подсказывает точки переноса
         после подчёркиваний: сам символ нулевой ширины, текст не меняется. */
      $statusLabelHtml = str_replace('_', '_<wbr>', e($stName));
      ?>
      <h3 class="stat-title"><?= $statusLabelHtml ?></h3>
    </div>
    <div class="stat-value"><?= format_count($cnt) ?></div>
    <?php if (!empty($recentByStatus) && isset($recentByStatus[$stName])): ?>
    <div class="stat-change positive">
      <i class="fas fa-arrow-up" aria-hidden="true"></i>
      <span>+<?= format_count((int)$recentByStatus[$stName]) ?> за 24ч</span>
    </div>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
</div>
