/**
 * ============================================================================
 * TABLE MODULE - Единый модуль управления таблицей
 * ============================================================================
 * 
 * Объединяет сортировку, виртуализацию и управление таблицей
 * 
 * ВЕРСИЯ: 3.0
 * ДАТА: 2024
 * ============================================================================
 */

(function() {
  'use strict';

  const config = window.__DASHBOARD_CONFIG__ || {};
  const CLIP_LEN = config.clipLen || 80;
  const TOKEN_CLIP = config.tokenClip || 20;
  const NUMERIC_COLS = new Set(config.numericCols || []);
  const LONG_FIELDS = config.longFields || ['cookies', 'first_cookie', 'user_agent', 'extra_info_1', 'extra_info_2', 'extra_info_3', 'extra_info_4'];

  const getEl = (id) => (typeof domCache !== 'undefined' && domCache.getById ? domCache.getById(id) : document.getElementById(id));
  const getSel = (sel) => (typeof domCache !== 'undefined' && domCache.get ? domCache.get(sel) : document.querySelector(sel));
  const NO_HIDDEN = new Set();

  // Та же классификация, что у resolveStatusTone в шаблоне строк.
  function statusTone(status) {
    if (!status) return 'warning';
    if (/invalid|error|ban|block|fraud|dead|reject|fail/.test(status)) return 'danger';
    if (/new|valid|active|ready|^ok$|success|done/.test(status)) return 'success';
    if (/check|pending|wait|progress|warm|selphi|review/.test(status)) return 'warning';
    return 'muted';
  }

  function shouldVirtualize(rowCount, threshold) {
    const perPage = parseInt(new URLSearchParams(window.location.search).get('per_page') || '25', 10);
    return rowCount > threshold && perPage > 200;
  }

  class TableModule {
    constructor(root, options = {}) {
      this.root = root;
      this.table = getEl('accountsTable');
      this.tbody = this.table ? this.table.querySelector('tbody') : null;
      this.toolbar = getEl('rowsCounterBar');
      this.scrollContainer = getEl('tableWrap');
      this.options = Object.assign({
        virtualization: {
          threshold: 45,
          bufferSize: 15,
          rowHeight: 48,
          debug: false
        }
      }, options);
      this.boundSortHandler = this.handleSortClick.bind(this);
      this.virtualScroller = null;
      if (this.table) {
        this.init();
      }
    }

    init() {
      this.bindSortLinks();
      this.setupVirtualization();
      const params = new URLSearchParams(window.location.search);
      this.updateSortIndicators(params.get('sort') || 'id', params.get('dir') || 'asc');
      window.tableModule = this;
      window.tableLayoutManager = {
        refresh: () => this.refreshLayout()
      };
    }

    bindSortLinks() {
      document.addEventListener('click', this.boundSortHandler, true);
    }

    handleSortClick(event) {
      const sortLink = event.target.closest('[data-sort-link]');
      if (!sortLink) return;
      const column = sortLink.getAttribute('data-sort-column');
      if (!column) return;
      event.preventDefault();
      event.stopPropagation();
      const params = new URLSearchParams(window.location.search);
      const currentSort = params.get('sort') || 'id';
      const currentDir = params.get('dir') || 'asc';
      let newDir = 'asc';
      if (currentSort === column && currentDir === 'asc') {
        newDir = 'desc';
      }
      params.set('sort', column);
      params.set('dir', newDir);
      params.set('page', '1');
      history.pushState(null, '', window.location.pathname + '?' + params.toString());
      this.updateSortIndicators(column, newDir);
      if (typeof selectedAllFiltered !== 'undefined') {
        selectedAllFiltered = false;
      }
      if (typeof selectedIds !== 'undefined' && selectedIds instanceof Set) {
        selectedIds.clear();
      }
      if (typeof updateSelectedCount === 'function') {
        updateSelectedCount();
      }
      if (typeof refreshDashboardData === 'function') {
        refreshDashboardData({ navigation: true });
      }
    }

    updateSortIndicators(activeColumn, dir) {
      if (!this.table) return;
      this.table.querySelectorAll('thead th[data-col] a[data-sort-link]').forEach(link => {
        const col = link.getAttribute('data-sort-column');
        const indicator = link.querySelector('.sort-indicator');
        if (indicator) {
          indicator.textContent = (col === activeColumn) ? (dir === 'asc' ? '▲' : '▼') : '';
        }
        const th = link.closest('th');
        if (th) {
          th.setAttribute('aria-sort', col === activeColumn ? (dir === 'asc' ? 'ascending' : 'descending') : 'none');
        }
      });
    }

    setupVirtualization() {
      this.virtualScroller = new TableVirtualization({
        table: this.table,
        scrollContainer: this.scrollContainer,
        threshold: this.options.virtualization.threshold,
        bufferSize: this.options.virtualization.bufferSize,
        rowHeight: this.options.virtualization.rowHeight,
        debug: this.options.virtualization.debug
      });
      this.virtualScroller.mount();
      window.tableVirtualization = this.virtualScroller;
    }

    updateRows(data) {
      if (typeof performance !== 'undefined' && performance.mark) {
        performance.mark('updateRows-start');
      }
      if (!this.table) {
        if (typeof performance !== 'undefined' && performance.mark) {
          performance.mark('updateRows-end');
          performance.measure('updateRows', 'updateRows-start', 'updateRows-end');
        }
        return;
      }
      const rows = Array.isArray(data?.rows) ? data.rows : [];
      const columns = Array.isArray(data?.columns) && data.columns.length
        ? data.columns
        : this.getColumnKeys();
      const tbody = this.table.querySelector('tbody');
      if (!tbody) {
        if (typeof performance !== 'undefined' && performance.mark) {
          performance.mark('updateRows-end');
          performance.measure('updateRows', 'updateRows-start', 'updateRows-end');
        }
        return;
      }
      if (this.virtualScroller && this.virtualScroller.enabled) this.virtualScroller.disable(true);
      // Скрытых колонок в строках нет вовсе (columns-cards-settings.js,
      // getHiddenColumns): раньше каждая строка несла все колонки таблицы, а
      // лишние прятались стилем после отрисовки. Ответ запоминаем, чтобы
      // показанную колонку дорисовать без запроса на сервер (redraw).
      this.hiddenCols = typeof getHiddenColumns === 'function' ? getHiddenColumns() : new Set();
      this.lastData = data;
      // Полные значения доступны copy/edit через getRowValue, включая пустой ответ.
      this.rowsById = new Map(rows.map(r => [String(r.id), r]));
      // Пришли свежие данные — запомненные раньше полные значения могли устареть.
      if (window.CellValues && typeof window.CellValues.clearCache === 'function') window.CellValues.clearCache();
      this.tbody = tbody;
      const visible = columns.filter(col => col === 'id' || !this.hiddenCols.has(col));
      let changed = true;
      if (!rows.length) {
        this.rendered = null;
        tbody.innerHTML = this.emptyStateHtml(visible.length);
      } else if (this.virtualScroller && shouldVirtualize(rows.length, this.options.virtualization.threshold)) {
        this.rendered = null;
        this.virtualScroller.enableFromData(rows, visible, (row, cols) => this.renderRow(row, cols));
      } else {
        changed = this.renderBody(rows, visible);
      }
      if (changed) this.afterRender();
      else {
        if (typeof initCheckboxStates === 'function') initCheckboxStates();
        if (typeof updateSelectedCount === 'function') updateSelectedCount();
      }
      if (typeof performance !== 'undefined' && performance.mark) {
        performance.mark('updateRows-end');
        performance.measure('updateRows', 'updateRows-start', 'updateRows-end');
      }
      return changed;
    }

    // Для повторного ответа сравниваем только отображаемые поля. Данные
    // для копирования и правки уже обновлены выше, даже у скрытых колонок.
    // Снимок значений нужен отдельно: inline-edit меняет сам объект строки.
    renderBody(rows, columns) {
      const body = this.tbody;
      const layout = JSON.stringify([columns, this.hiddenCols.has('id')]);
      const prev = this.rendered;
      const sameLayout = prev && prev.layout === layout && body.rows &&
        prev.nodes.length === rows.length && body.rows.length === rows.length;
      const fields = Array.from(new Set(['id', 'status', ...columns]));
      const values = rows.map(row => fields.map(field => row[field]));
      const dirty = [];
      if (sameLayout) {
        for (let i = 0; i < rows.length; i++) {
          if (prev.nodes[i] !== body.rows[i] || values[i].some((v, j) => v !== prev.values[i][j])) {
            dirty.push(i);
          }
        }
        if (!dirty.length) return false;
      }
      // При смене страницы быстрее один раз разобрать всю разметку.
      this.rendered = null;
      if (sameLayout && dirty.length < rows.length / 2) {
        for (const i of dirty) body.rows[i].outerHTML = this.renderRow(rows[i], columns);
      } else {
        body.innerHTML = rows.map(row => this.renderRow(row, columns)).join('');
      }
      if (body.rows) this.rendered = { layout, values, nodes: Array.from(body.rows) };
      return true;
    }

    // Временная разметка редактора и раскрытые поля не переживают обновление.
    invalidateRow(element) {
      if (!this.rendered || !element) return;
      const i = this.rendered.nodes.indexOf(element.closest('tr[data-id]'));
      if (i !== -1) this.rendered.nodes[i] = null;
    }

    // Цепь инициализаторов после рендера таблицы. Раньше тут было 5 вызовов
     // подряд, каждый делал свой querySelectorAll и переплетал read/write —
     // 100 строк × layout thrashing = ~30 мс впустую. Сейчас:
     //  - убран мёртвый updateAllSelectedRowsHighlight (функции нет в коде, typeof === undefined);
     //  - вся цепь обёрнута в один RAF, чтобы браузер сделал ОДИН reflow в конце;
     //  - sticky-scrollbar убран из refreshLayout — он зависит только от ширин колонок,
     //    а они на render строк не меняются. Sticky обновляется на resize и при toggle колонок.
    afterRender() {
      const run = () => {
        if (typeof applySavedColumnVisibility === 'function') applySavedColumnVisibility();
        if (typeof initCheckboxStates === 'function') initCheckboxStates();
        if (window.favoritesManager && typeof window.favoritesManager.updateTableFavorites === 'function') {
          window.favoritesManager.updateTableFavorites();
        }
        if (typeof updateSelectedCount === 'function') updateSelectedCount();
        this.refreshLayout();
      };
      if (typeof requestAnimationFrame === 'function') requestAnimationFrame(run);
      else run();
    }

    refreshLayout() {
      // Только то, что реально зависит от обновления tbody:
      //  - virtualScroller пересчитывает spacers/visible window
      //  - cache invalidation (dom-cache, RowIdsCache)
      // Sticky-scrollbar НЕ обновляем здесь — он завязан на ширины колонок,
      // а они при rerender строк не меняются. См. sticky-scrollbar.js — он
      // подписан на window resize и события скрытия/показа колонок.
      if (typeof requestAnimationFrame !== 'function') return;
      requestAnimationFrame(() => {
        if (this.virtualScroller && typeof this.virtualScroller.refresh === 'function') {
          this.virtualScroller.refresh();
        }
        if (typeof domCache !== 'undefined' && typeof domCache.invalidate === 'function') {
          domCache.invalidate();
        }
        if (typeof RowIdsCache !== 'undefined' && typeof RowIdsCache.invalidate === 'function') {
          RowIdsCache.invalidate();
        }
      });
    }

    getColumnKeys() {
      if (!this.table) return [];
      return Array.from(this.table.querySelectorAll('thead th[data-col]')).map(th => th.getAttribute('data-col'));
    }

    /**
     * Значение поля строки из последнего render() (или null, если данных нет —
     * например, на первично отрендеренной сервером странице до первого refresh).
     *
     * null и для поля из row._clipped: refresh.php присылает длинные значения
     * (full_cookies ~33 КБ) только началом — см. includes/RefreshRowsClipper.php.
     * Обрезок нельзя отдавать как полное значение: копирование скопировало бы
     * кусок, а правка сохранила бы кусок в базу. По null CellValues идёт на
     * сервер (field_value.php).
     */
    getRowValue(rowId, field) {
      if (!this.rowsById) return null;
      const row = this.rowsById.get(String(rowId));
      if (!row || !(field in row)) return null;
      if (Array.isArray(row._clipped) && row._clipped.indexOf(field) !== -1) return null;
      const v = row[field];
      return v === null || v === undefined ? '' : String(v);
    }

    emptyStateHtml(colCount) {
      const totalCols = Number(colCount || 0) + 3;
      return `<tr class="ac-row ac-row--empty"><td colspan="${totalCols}" class="text-center text-muted py-5">
        <i class="fas fa-search fa-2x mb-3 text-muted"></i>
        <div>Ничего не найдено</div>
      </td></tr>`;
    }

    /**
     * Перерисовать строки из последнего ответа сервера, без запроса.
     * Нужен, когда показали колонку, ячеек которой в строках нет.
     * @param {string[]} [needCols] колонки, которые должны оказаться в строках
     * @return {boolean} false — перерисовывать нечем: страница как пришла с
     *   сервера (ответов ещё не было), ответ пустой или в нём нет нужной
     *   колонки. Тогда строки надо запросить заново.
     */
    redraw(needCols) {
      const data = this.lastData;
      if (!data || !Array.isArray(data.rows) || !data.rows.length) return false;
      const cols = Array.isArray(data.columns) ? data.columns : [];
      if (Array.isArray(needCols) && needCols.some(c => cols.indexOf(c) === -1)) return false;
      this.rendered = null;
      this.updateRows(data);
      return true;
    }

    renderRow(row, columnKeys) {
      // Обычно набор выставил updateRows; прямой вызов без него спрашивает сам.
      const hidden = this.hiddenCols || (typeof getHiddenColumns === 'function' ? getHiddenColumns() : NO_HIDDEN);
      const status = String(row.status ?? '').trim().toLowerCase();
      const tone = statusTone(status);
      const cellsHtml = columnKeys.map(col => {
        if (col === 'id') {
          const idCell = `<td class="ac-cell ac-cell--id" data-col="id">
            <span class="fw-bold text-primary">#${this.escape(row[col])}</span>
          </td>`;
          const favoriteCell = `<td class="ac-cell ac-cell--favorite favorite-cell text-center" data-column="favorite" data-account-id="${row.id}">
            <button type="button" class="btn btn-sm btn-link favorite-btn p-0" data-account-id="${row.id}" title="Избранное">
              <i class="far fa-star"></i>
            </button>
          </td>`;
          // «Избранное» стоит сразу за номером и остаётся, даже если номер скрыт:
          // её заголовок не прячется никогда.
          return (hidden.has('id') ? '' : idCell) + favoriteCell;
        }
        if (hidden.has(col)) return '';
        return `<td class="ac-cell" data-col="${col}">${this.renderCellContent(col, row, tone)}</td>`;
      }).join('');

      return `<tr class="ac-row" data-id="${row.id}" data-status="${this.escape(status)}" data-tone="${tone}" role="row">
        <td class="ac-cell ac-cell--checkbox checkbox-cell" data-column="checkbox">
          <div class="form-check">
            <input class="form-check-input row-checkbox" type="checkbox" value="${row.id}" title="ID записи: ${row.id}">
          </div>
        </td>
        ${cellsHtml}
        <td class="ac-cell ac-cell--actions text-end" data-column="actions">
          <a class="btn-table-open" href="view.php?id=${row.id}">
            <i class="fas fa-arrow-right"></i> Открыть
          </a>
        </td>
      </tr>`;
    }

    renderCellContent(col, row, tone) {
      const value = row[col];
      const type = NUMERIC_COLS.has(col) ? ' data-field-type="numeric"' : '';
      const wrap = `<div class="editable-field-wrap" data-row-id="${row.id}" data-field="${col}"${type}>`;
      // У большинства полей значение пустое. Пробелы между тегами
      // добавляли по два лишних текстовых узла на каждое такое поле.
      if ((value == null || value === '') && col !== 'password' && col !== 'email_password' && col !== 'status') {
        return wrap + '<span class="text-muted field-value">—</span></div>';
      }
      if (col === 'email') {
        return wrap + `<a href="mailto:${this.escape(value)}" class="text-decoration-none field-value">${this.escape(value)}</a></div>`;
      }
      if (col === 'login') {
        return wrap + `<span class="fw-semibold field-value">${this.escape(value)}</span></div>`;
      }
      if (col === 'password' || col === 'email_password') {
        const displayDots = !value ? '<span class="pw-dots text-muted">(не задан)</span>' : '<span class="pw-dots">••••••••</span>';
        return `<div class="pw-mask" data-row-id="${row.id}" data-field="${col}">
          ${displayDots}
          <span class="pw-text d-none">${this.escape(value)}</span>
        </div>`;
      }
      if (col === 'token') {
        const clipped = this.clip(value, TOKEN_CLIP);
        return `<span class="truncate mono" title="Нажмите для просмотра" data-clipped="1" data-title="Token" data-row-id="${row.id}" data-field="token">
            ${this.escape(clipped)}
          </span>`;
      }
      if (col === 'status') {
        const empty = value == null || value === '';
        const badge = empty ? 'badge-empty-status' : {
          success: 'badge-new', danger: 'badge-error_login', warning: 'badge-add_selphi_true'
        }[tone] || 'badge-default';
        return `<div class="editable-field-wrap" data-row-id="${row.id}" data-field="status">
          <span class="badge ${badge} field-value" data-tone="${tone}">${empty ? 'Пустой статус' : this.escape(value)}</span>
        </div>`;
      }
      if (col === 'bundle') {
        const lead = String(value) === String(row.id) ? ' <span class="badge badge-new">главный</span>' : '';
        return `<div class="editable-field-wrap" data-row-id="${row.id}" data-field="bundle">
          <a href="?q=${encodeURIComponent(value)}" class="text-decoration-none field-value" title="Показать всю связку: главный аккаунт и его доноры">
            <i class="fas fa-link me-2"></i>${this.escape(value)}${lead}
          </a>
        </div>`;
      }
      if (col === 'social_url' && /^https?:\/\//i.test(String(value || ''))) {
        return `<div class="editable-field-wrap" data-row-id="${row.id}" data-field="${col}"${type}>
          <a href="${this.escape(value)}" target="_blank" rel="noopener" class="text-decoration-none field-value">
            <i class="fas fa-external-link-alt me-2"></i>${this.escape(value)}
          </a>
        </div>`;
      }
      // Обрезанное значение: полное НЕ кладём в DOM (вес) — оно в rowsData / по требованию
      if (typeof value === 'string' && value.length > CLIP_LEN) {
        const clipped = this.clip(value, CLIP_LEN);
        return `<div class="editable-field-wrap" data-row-id="${row.id}" data-field="${col}"${type}>
          <span class="truncate mono field-value" data-clipped="1" data-title="${this.escape(col)}">
            ${this.escape(clipped)}
          </span>
        </div>`;
      }
      const monoCls = LONG_FIELDS.includes(col) ? 'truncate mono ' : '';
      return wrap + `<span class="${monoCls}field-value">${this.escape(value)}</span></div>`;
    }

    escape(value) {
      return String(value ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;','\'':'&#39;'}[m]));
    }

    clip(value, length) {
      const str = String(value ?? '');
      return str.length > length ? str.slice(0, length) + '…' : str;
    }
  }

  // Встроенная виртуализация
  class TableVirtualization {
    constructor(options = {}) {
      this.options = Object.assign({
        threshold: 45,
        bufferSize: 15,
        rowHeight: 48,
        debug: false,
        table: null,
        scrollContainer: null
      }, options);
      this.table = this.options.table || getEl('accountsTable');
      this.scrollTarget = this.options.scrollContainer || getEl('tableWrap') || window;
      this.tbody = this.table ? this.table.querySelector('tbody') : null;
      this.allRows = [];
      this.rowsData = [];
      this.columnKeys = [];
      this.renderRowFn = null;
      this.spacerTop = null;
      this.spacerBottom = null;
      this.scrollHandler = null;
      this.resizeHandler = null;
      this.visibleRange = { start: 0, end: 0 };
      this.tableOffsetTop = 0;
      this.enabled = false;
      this.useWindowScroll = this.scrollTarget === window;
      this.isRendering = false;
      if (!this.scrollTarget) {
        this.scrollTarget = window;
        this.useWindowScroll = true;
      }
    }

    mount() {
      this.table = this.options.table || getEl('accountsTable');
      this.scrollTarget = this.options.scrollContainer || getEl('tableWrap') || window;
      this.tbody = this.table ? this.table.querySelector('tbody') : null;
      this.useWindowScroll = this.scrollTarget === window;
      if (!this.table || !this.tbody) {
        return;
      }
      this.checkAndToggle();
    }

    refresh() {
      if (this.enabled) {
        const rowCount = this.rowsData.length || this.allRows.length;
        if (!shouldVirtualize(rowCount, this.options.threshold)) {
          this.disable();
          return;
        }
        this.updateTableOffset();
        this.updateVisibleRows();
        return;
      }
      this.mount();
    }

    checkAndToggle() {
      if (!this.tbody) return;
      const dataRows = Array.from(this.tbody.querySelectorAll('tr[data-id]'));

      // Виртуализация рассчитана на 500+ строк. Для умеренных выборок (50–200)
      // она НЕ ускоряет — наоборот, добавляет cost: создание spacer-элементов,
      // scroll-listener'ы, recalculate на resize. Браузер прекрасно справляется
      // со 100–200 строками без неё. Триггерим только при per_page > 200.
      const shouldEnableVirtualization = shouldVirtualize(dataRows.length, this.options.threshold);
      
      if (shouldEnableVirtualization) {
        if (!this.enabled) {
          this.enable(dataRows);
        } else {
          this.allRows = dataRows;
          this.updateVisibleRows();
          (window.scheduleIdle || function(fn) { setTimeout(fn, 0); })(() => this.updateVirtualizationHint());
        }
      } else if (this.enabled) {
        // Отключаем виртуализацию для малых значений per_page
        this.disable();
      }
    }

    /**
     * Снимает ранее навешенные scroll/resize.
     *
     * Вызывается перед КАЖДОЙ повторной привязкой. Раньше и enable(), и
     * enableFromData() вешали слушателей безусловно, а снимал их только
     * disable(), которого перед повторным включением никто не звал. Замерено в
     * браузере: четыре обновления таблицы при per_page=100 дали 4 scroll-слушателя
     * на #tableWrap и 4 resize на window, ни одного снятого. С автообновлением
     * раз в 30 секунд это +2 слушателя каждые полминуты бессрочно, и каждый на
     * каждом кадре скролла дёргает updateVisibleRows().
     * Инвариант стережёт tests/test_virtualization_listeners.php.
     */
    detachScrollListeners() {
      if (this.scrollHandler) {
        const target = this.useWindowScroll ? window : this.scrollTarget;
        target.removeEventListener('scroll', this.scrollHandler);
        this.scrollHandler = null;
      }
      if (this.resizeHandler) {
        window.removeEventListener('resize', this.resizeHandler);
        this.resizeHandler = null;
      }
    }

    enable(currentRows) {
      // Снимаем прошлые слушатели: повторное включение без этого их копило.
      this.detachScrollListeners();
      this.rowsData = [];
      this.renderRowFn = null;
      this.columnKeys = [];
      this.enabled = true;
      this.visibleRange = { start: 0, end: 0 };
      this.allRows = currentRows || Array.from(this.tbody.querySelectorAll('tr[data-id]'));
      if (!this.allRows.length) {
        this.enabled = false;
        return;
      }
      const sampleRow = this.allRows[0];
      this.options.rowHeight = sampleRow.offsetHeight || this.options.rowHeight;
      this.allRows.forEach(row => row.remove());
      this.createSpacers();
      this.scrollHandler = this.throttle(() => this.updateVisibleRows(), 16);
      const target = this.useWindowScroll ? window : this.scrollTarget;
      target.addEventListener('scroll', this.scrollHandler, { passive: true });
      this.resizeHandler = this.debounce(() => {
        this.updateTableOffset();
        this.recalculate();
      }, 150);
      window.addEventListener('resize', this.resizeHandler, { passive: true });
      this.updateTableOffset();
      this.updateVisibleRows();
      (window.scheduleIdle || function(fn) { setTimeout(fn, 0); })(() => this.updateVirtualizationHint());
    }

    enableFromData(rowsData, columnKeys, renderRowFn) {
      if (!rowsData.length || !renderRowFn || !this.tbody) return;
      // Снимаем прошлые слушатели: этот метод зовётся на КАЖДОЕ AJAX-обновление.
      this.detachScrollListeners();
      this.rowsData = rowsData;
      this.columnKeys = columnKeys;
      this.renderRowFn = renderRowFn;
      this.allRows = [];
      this.enabled = true;
      this.visibleRange = { start: 0, end: 0 };
      this.createSpacers();
      this.scrollHandler = this.throttle(() => this.updateVisibleRows(), 16);
      const target = this.useWindowScroll ? window : this.scrollTarget;
      target.addEventListener('scroll', this.scrollHandler, { passive: true });
      this.resizeHandler = this.debounce(() => {
        this.updateTableOffset();
        this.recalculate();
      }, 150);
      window.addEventListener('resize', this.resizeHandler, { passive: true });
      this.updateTableOffset();
      this.updateVisibleRows();
      (window.scheduleIdle || function(fn) { setTimeout(fn, 0); })(() => this.updateVirtualizationHint());
    }

    disable(preserveDom = false) {
      if (!this.enabled && !preserveDom) return;
      const hadRowsData = this.rowsData.length > 0;
      const rd = this.rowsData.slice();
      const rfn = this.renderRowFn;
      const ck = this.columnKeys.slice();
      this.enabled = false;
      this.visibleRange = { start: 0, end: 0 };
      this.rowsData = [];
      this.renderRowFn = null;
      this.columnKeys = [];
      this.detachScrollListeners();
      if (this.spacerTop) {
        this.spacerTop.remove();
        this.spacerTop = null;
      }
      if (this.spacerBottom) {
        this.spacerBottom.remove();
        this.spacerBottom = null;
      }
      if (!preserveDom && this.tbody) {
        if (hadRowsData && rd.length && rfn) {
          this.tbody.innerHTML = rd.map(row => rfn(row, ck)).join('');
        } else if (this.allRows.length) {
          const fragment = document.createDocumentFragment();
          this.allRows.forEach(row => fragment.appendChild(row));
          this.tbody.innerHTML = '';
          this.tbody.appendChild(fragment);
        }
      }
      this.allRows = [];
      (window.scheduleIdle || function(fn) { setTimeout(fn, 0); })(() => this.updateVirtualizationHint());
    }

    createSpacers() {
      if (!this.tbody) return;
      this.spacerTop = document.createElement('tr');
      this.spacerTop.className = 'spacer spacer-top';
      this.spacerTop.innerHTML = '<td colspan="100" style="height:0;padding:0;border:0;"></td>';
      this.spacerBottom = document.createElement('tr');
      this.spacerBottom.className = 'spacer spacer-bottom';
      this.spacerBottom.innerHTML = '<td colspan="100" style="height:0;padding:0;border:0;"></td>';
      this.tbody.innerHTML = '';
      this.tbody.appendChild(this.spacerTop);
      this.tbody.appendChild(this.spacerBottom);
    }

    updateTableOffset() {
      if (!this.table) return;
      const rect = this.table.getBoundingClientRect();
      const scrollY = window.pageYOffset || document.documentElement.scrollTop || 0;
      this.tableOffsetTop = rect.top + scrollY;
    }

    getRelativeScrollTop() {
      if (!this.useWindowScroll && this.scrollTarget) {
        return this.scrollTarget.scrollTop;
      }
      const scrollY = window.pageYOffset || document.documentElement.scrollTop || 0;
      return Math.max(0, scrollY - this.tableOffsetTop);
    }

    getViewportHeight() {
      return this.useWindowScroll ? window.innerHeight : this.scrollTarget.clientHeight;
    }

    updateVisibleRows() {
      const totalRows = this.rowsData.length > 0 ? this.rowsData.length : this.allRows.length;
      if (!this.enabled || this.isRendering || !totalRows) {
        return;
      }
      const editingRow = this.tbody ? this.tbody.querySelector('tr[data-id][data-editing="true"]') : null;
      if (editingRow) return;
      this.isRendering = true;
      const scrollTop = this.getRelativeScrollTop();
      const viewport = this.getViewportHeight();
      const totalHeight = totalRows * this.options.rowHeight;
      const maxScrollTop = Math.max(0, totalHeight - viewport);
      const safeScroll = Math.max(0, Math.min(scrollTop, maxScrollTop));
      const startIndex = Math.max(0, Math.floor(safeScroll / this.options.rowHeight) - this.options.bufferSize);
      const endIndex = Math.min(totalRows, Math.ceil((safeScroll + viewport) / this.options.rowHeight) + this.options.bufferSize);
      if (startIndex === this.visibleRange.start && endIndex === this.visibleRange.end) {
        this.isRendering = false;
        return;
      }
      this.visibleRange = { start: startIndex, end: endIndex };
      const topHeight = startIndex * this.options.rowHeight;
      const bottomHeight = Math.max(0, (totalRows - endIndex) * this.options.rowHeight);
      const topCell = this.spacerTop?.querySelector('td');
      const bottomCell = this.spacerBottom?.querySelector('td');
      if (topCell) topCell.style.height = `${topHeight}px`;
      if (bottomCell) bottomCell.style.height = `${bottomHeight}px`;
      const renderedRows = Array.from(this.tbody.querySelectorAll('tr:not(.spacer):not([data-editing="true"])'));
      renderedRows.forEach(row => row.remove());
      const fragment = document.createDocumentFragment();
      if (this.rowsData.length > 0 && this.renderRowFn) {
        for (let i = startIndex; i < endIndex; i += 1) {
          const html = this.renderRowFn(this.rowsData[i], this.columnKeys);
          const wrap = document.createElement('table');
          wrap.innerHTML = '<tbody>' + html + '</tbody>';
          const tr = wrap.querySelector('tbody').firstChild;
          if (tr) fragment.appendChild(tr);
        }
      } else {
        for (let i = startIndex; i < endIndex; i += 1) {
          const rowInDom = this.tbody.querySelector('tr[data-id="' + (this.allRows[i].getAttribute('data-id') || '') + '"]');
          if (!rowInDom || !rowInDom.hasAttribute('data-editing')) {
            fragment.appendChild(this.allRows[i]);
          }
        }
      }
      this.tbody.insertBefore(fragment, this.spacerBottom);
      if (typeof applySavedColumnVisibility === 'function') {
        applySavedColumnVisibility();
      }
      if (typeof initCheckboxStates === 'function') {
        initCheckboxStates();
      }
      // updateAllSelectedRowsHighlight удалён — функции нет в коде, проверка
      // typeof давала false, вызов был мёртвым.

      // Обновляем индикатор виртуализации в idle
      (window.scheduleIdle || function(fn) { setTimeout(fn, 0); })(() => this.updateVirtualizationHint());
      
      this.isRendering = false;
    }
    
    updateVirtualizationHint() {
      const hintEl = getEl('virtualizationHint');
      const visibleCountEl = getEl('visibleRowsCount');
      const totalCountEl = getEl('totalRowsOnPage');
      
      if (!hintEl) return;
      
      if (this.enabled && (this.allRows.length > 0 || this.rowsData.length > 0)) {
        const totalRows = this.rowsData.length > 0 ? this.rowsData.length : this.allRows.length;
        const visibleRows = this.visibleRange.end - this.visibleRange.start;
        
        if (visibleCountEl) visibleCountEl.textContent = visibleRows;
        if (totalCountEl) totalCountEl.textContent = totalRows;
        
        hintEl.classList.remove('d-none');
      } else {
        hintEl.classList.add('d-none');
      }
    }

    recalculate() {
      if (!this.enabled) return;
      if (this.rowsData.length > 0) {
        this.updateTableOffset();
        this.updateVisibleRows();
        return;
      }
      if (!this.allRows.length) return;
      const sampleRow = this.allRows[this.visibleRange.start] || this.allRows[0];
      if (sampleRow) {
        this.options.rowHeight = sampleRow.offsetHeight || this.options.rowHeight;
      }
      this.updateTableOffset();
      this.updateVisibleRows();
    }

    throttle(func, wait) {
      let timeout = null;
      let previous = 0;
      return (...args) => {
        const now = Date.now();
        const remaining = wait - (now - previous);
        if (remaining <= 0 || remaining > wait) {
          if (timeout) {
            clearTimeout(timeout);
            timeout = null;
          }
          previous = now;
          func.apply(this, args);
        } else if (!timeout) {
          timeout = setTimeout(() => {
            previous = Date.now();
            timeout = null;
            func.apply(this, args);
          }, remaining);
        }
      };
    }

    debounce(func, wait) {
      let timeout;
      return (...args) => {
        clearTimeout(timeout);
        timeout = setTimeout(() => func.apply(this, args), wait);
      };
    }
  }

  // Наружу — для поведенческих тестов (tests/refresh-two-phase.test.cjs).
  window.TableModule = TableModule;

  function bootstrapTableModule() {
    const root = getSel('[data-module="accounts-table"]');
    if (!root) return;
    new TableModule(root);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bootstrapTableModule);
  } else {
    bootstrapTableModule();
  }
})();
