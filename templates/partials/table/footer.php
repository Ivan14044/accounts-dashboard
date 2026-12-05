<?php
/**
 * Футер таблицы с пагинацией и summary
 * $page      — текущая страница (скорректированная сервером, не сырой URL-параметр)
 * $pages     — всего страниц
 * $prev      — номер предыдущей страницы
 * $next      — номер следующей страницы
 * $startPage, $endPage, $pageNumbers — окно кнопок
 * $filteredTotal, $rows, $perPage — данные таблицы
 *
 * Итог пишется format_count() — «4 198», как карточки и колонка; после
 * обновления таблицы его переписывает dashboard-refresh.js тем же видом.
 */
require_once __DIR__ . '/../../../includes/Utils.php'; // e(), format_count()

// Формируем базовый набор query-параметров (без page) для href ссылок
$__qs = $_GET;
unset($__qs['page']);
$__qs = $__qs ?: [];

// Хелпер: строит href для конкретной страницы (function_exists — защита от повторного include)
if (!function_exists('pgHref')) {
    function pgHref(array $qs, int $p): string {
        return '?' . http_build_query(array_merge($qs, ['page' => $p]));
    }
}

// Допустимый набор значений per_page (на случай если контроллер не пробросил)
$__allowedPerPage = isset($allowedPerPage) && is_array($allowedPerPage) && $allowedPerPage
    ? $allowedPerPage
    : [25, 50, 100, 200];

// Базовые GET-параметры без page и per_page (для построения URL смены per_page)
$__ppQs = $_GET;
unset($__ppQs['page'], $__ppQs['per_page']);
$__ppQs = $__ppQs ?: [];

// Защита от undefined-переменных. error_reporting=E_ALL + custom set_error_handler
// конвертирует любой E_NOTICE в ErrorException, прерывая рендер. Если контроллер
// не передал startPage/endPage/pageNumbers — берём sane defaults.
$startPage   = isset($startPage)   ? (int)$startPage   : 1;
$endPage     = isset($endPage)     ? (int)$endPage     : (isset($pages) ? (int)$pages : 1);
$pageNumbers = isset($pageNumbers) && is_array($pageNumbers) ? $pageNumbers : [];
$prev        = isset($prev) ? (int)$prev : 1;
$next        = isset($next) ? (int)$next : 1;
$pages       = isset($pages) ? (int)$pages : 1;
$page        = isset($page)  ? (int)$page  : 1;
?>
<footer class="dashboard-table__footer">

  <div class="dashboard-table__footer-info text-muted small">
    Найдено: <span id="foundTotal"><?= format_count($filteredTotal) ?></span>
    <?php
      // Спаны pageNum/pagesCount всегда в DOM, чтобы AJAX-refresh мог их обновить
      // при переходе из state pages=1 → pages>1 (иначе getElementById вернёт null
      // и счётчик «Стр. X из Y» зависнет в скрытом виде после смены фильтра).
      $__multiPage = (int)$pages > 1;
    ?>
    <span class="dashboard-table__footer-pageinfo"<?= $__multiPage ? '' : ' style="display:none"' ?>>
      • Стр. <span id="pageNum"><?= (int)$page ?></span>
      из <span id="pagesCount"><?= (int)$pages ?></span>
    </span>
    <?php
      // Показываем "Показывается: N" только если оно != Найдено
      // (на 1 странице с pages=1 они равны → дублирование).
      $showingCount = count($rows);
      $showShowing  = (int)$pages > 1 || $showingCount !== (int)$filteredTotal;
    ?>
    <?php if ($showShowing): ?>
      • Показывается: <span id="showingCount"><?= $showingCount ?></span>
    <?php else: ?>
      <span id="showingCount" class="d-none"><?= $showingCount ?></span>
    <?php endif; ?>
    <span id="virtualizationHint" class="ms-2 d-none">
      <i class="fas fa-info-circle text-info" title="Виртуализация активна"></i>
      <span id="virtualizationStats">Видно <span id="visibleRowsCount">0</span> из <span id="totalRowsOnPage">0</span> строк</span>
    </span>
  </div>

  <!-- Все controls в одной правой группе: per-page → page jump → pagination buttons.
       Объединение нужно, чтобы footer был flex space-between на двух блоках
       (info ↔ controls) — без бесхозного per-page в центре. -->
  <div class="dashboard-table__footer-controls">

    <!-- Per-page селектор (URL-based: смена сбрасывает page → 1) -->
    <div class="dashboard-table__per-page" data-base-qs="<?= e(http_build_query($__ppQs)) ?>">
      <label class="form-label mb-0 small text-muted" for="perPageSelectBottom" title="Строк на странице">
        <i class="fas fa-list-ol me-1" aria-hidden="true"></i>Строк:
      </label>
      <select class="form-select form-select-sm" id="perPageSelectBottom" name="per_page" aria-label="Записей на странице">
        <?php foreach ($__allowedPerPage as $pp): ?>
          <option value="<?= (int)$pp ?>" <?= (int)$perPage === (int)$pp ? 'selected' : '' ?>><?= (int)$pp ?></option>
        <?php endforeach; ?>
      </select>
    </div>

    <?php
      // ВАЖНО: footer-nav рендерим ВСЕГДА, даже при pages=1, иначе AJAX-refresh
      // не сможет вставить пагинацию при переходе из pages=1 → pages>1
      // (dashboard-refresh.js ищет #paginationNav и .dashboard-table__footer-nav,
      // и если оба отсутствуют — молча ничего не делает). Скрываем визуально через
      // style="display:none" — это согласовано с refresh.php, который возвращает
      // скрытый <nav> при pages<=1.
      $__navHidden = $__multiPage ? '' : ' style="display:none"';
    ?>
    <span class="dashboard-table__footer-divider" aria-hidden="true"<?= $__navHidden ?>></span>

    <div class="dashboard-table__footer-nav"<?= $__navHidden ?>>

    <!-- Поле быстрого перехода — только когда есть куда переходить -->
    <div class="dashboard-table__footer-select d-flex align-items-center gap-2">
      <label class="form-label mb-0 small" for="pageJumpInput" title="Перейти на страницу">Стр.:</label>
      <input
        type="number" inputmode="numeric"
        class="form-control form-control-sm dashboard-table__footer-page-input"
        id="pageJumpInput"
        min="1"
        max="<?= (int)$pages ?>"
        value="<?= (int)$page ?>"
        placeholder="№"
        aria-label="Номер страницы"
      >
      <button
        type="button"
        class="btn btn-sm btn-outline-secondary"
        id="pageJumpBtn"
        aria-label="Перейти на введённую страницу"
      >Перейти</button>
    </div>

    <!-- Кнопки пагинации -->
    <nav aria-label="Навигация по страницам" class="dashboard-table__pagination" id="paginationNav"<?= $__navHidden ?>>
      <?php if ($__multiPage): ?>
      <ul class="pagination m-0">

        <!-- Первая страница -->
        <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
          <a class="page-link"
             href="<?= pgHref($__qs, 1) ?>"
             data-page="1"
             aria-label="Первая">
            <i class="fas fa-angle-double-left"></i>
          </a>
        </li>

        <!-- Предыдущая страница -->
        <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
          <a class="page-link"
             href="<?= pgHref($__qs, (int)$prev) ?>"
             data-page="<?= (int)$prev ?>"
             aria-label="Предыдущая">
            <i class="fas fa-angle-left"></i>
          </a>
        </li>

        <!-- Если окно не начинается с 1 — показываем «1 …» -->
        <?php if ($startPage > 1): ?>
          <li class="page-item">
            <a class="page-link" href="<?= pgHref($__qs, 1) ?>" data-page="1">1</a>
          </li>
          <?php if ($startPage > 2): ?>
            <li class="page-item disabled"><span class="page-link">…</span></li>
          <?php endif; ?>
        <?php endif; ?>

        <!-- Окно номеров страниц -->
        <?php foreach ($pageNumbers as $pnum): ?>
          <?php if ((int)$pnum === (int)$page): ?>
            <li class="page-item active" aria-current="page">
              <span class="page-link"><?= (int)$pnum ?></span>
            </li>
          <?php else: ?>
            <li class="page-item">
              <a class="page-link"
                 href="<?= pgHref($__qs, (int)$pnum) ?>"
                 data-page="<?= (int)$pnum ?>"><?= (int)$pnum ?></a>
            </li>
          <?php endif; ?>
        <?php endforeach; ?>

        <!-- Если окно не заканчивается последней — показываем «… N» -->
        <?php if ($endPage < $pages): ?>
          <?php if ($endPage < $pages - 1): ?>
            <li class="page-item disabled"><span class="page-link">…</span></li>
          <?php endif; ?>
          <li class="page-item">
            <a class="page-link"
               href="<?= pgHref($__qs, (int)$pages) ?>"
               data-page="<?= (int)$pages ?>"><?= (int)$pages ?></a>
          </li>
        <?php endif; ?>

        <!-- Следующая страница -->
        <li class="page-item <?= $page >= $pages ? 'disabled' : '' ?>">
          <a class="page-link"
             href="<?= pgHref($__qs, (int)$next) ?>"
             data-page="<?= (int)$next ?>"
             aria-label="Следующая">
            <i class="fas fa-angle-right"></i>
          </a>
        </li>

        <!-- Последняя страница -->
        <li class="page-item <?= $page >= $pages ? 'disabled' : '' ?>">
          <a class="page-link"
             href="<?= pgHref($__qs, (int)$pages) ?>"
             data-page="<?= (int)$pages ?>"
             aria-label="Последняя">
            <i class="fas fa-angle-double-right"></i>
          </a>
        </li>

      </ul>
      <?php endif; ?>
    </nav>

    </div>

  </div>
</footer>
