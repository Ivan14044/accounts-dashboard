/**
 * Модуль обновления данных дашборда
 * refreshDashboardData, collectRefreshParams, syncNumericRange, setTableLoadingState
 * Ожидает глобальные: getElementById, getSel, logger, showToast, updateStatValue, adjustTableDensity, syncHeaderWidths
 */
(function() {
  'use strict';

  const getEl = (id) => (typeof getElementById === 'function' ? getElementById(id) : document.getElementById(id));
  const getS = (sel) => (typeof getSel === 'function' ? getSel(sel) : document.querySelector(sel));
  const log = (...args) => (typeof logger !== 'undefined' && logger.debug ? logger.debug(...args) : (typeof console !== 'undefined' && console.debug && console.debug(...args)));
  const logErr = (...args) => (typeof logger !== 'undefined' && logger.error ? logger.error(...args) : (typeof console !== 'undefined' && console.error && console.error(...args)));

  /**
   * Контроллер ЖИВОГО запроса или null. Обнуляется владельцем по завершении,
   * поэтому «не null» действительно означает «есть что отменять».
   * Раньше он не обнулялся никогда, и каждый новый refresh звал abort() по уже
   * завершённому контроллеру — безобидно, но маскировало реальную картину.
   *
   * Порядок применения ответов гарантирован именно им: новый refresh отменяет
   * предыдущий СИНХРОННО, до своего первого await, поэтому живой запрос всегда
   * один. Отдельный счётчик «поколений» для этого не нужен — см. applyDataToDom.
   */
  let refreshController = null;
  let loadingTimer = null;
  let statsFreshUntil = 0;
  // Только память этой вкладки. Храним исходный JSON, т.к. редактор меняет
  // объекты строк. Каждый переход проверяется сервером.
  const recentPages = new Map();
  const pageLifetime = 60000;
  function rememberPage(url, tag, text) {
    recentPages.delete(url);
    if (!tag || !text || text.length > 512 * 1024) return;
    if (recentPages.size >= 6) recentPages.delete(recentPages.keys().next().value);
    // При сжатии прокси может ослабить ETag, сохранив тот же отпечаток.
    recentPages.set(url, { tag: tag.replace(/^W\//, ''), text, expires: Date.now() + pageLifetime, verified: Date.now() });
  }
  if (typeof window.addEventListener === 'function') {
    window.addEventListener('pagehide', () => recentPages.clear());
    window.addEventListener('blur', () => recentPages.clear());
  }

  // При быстром возврате строим недавно просмотренные строки параллельно
  // запросу. До ответа они недоступны для действий. Пагинация, число
  // найденных и событие завершения всегда ждут подтверждения сервера.
  let preview = null;
  function prepareRecentRows(saved) {
    const tm = window.tableModule;
    const table = getEl('accountsTable');
    if (!tm || !tm.lastData || !table || !('inert' in table) || table.inert ||
        document.hidden || Date.now() - saved.verified > 8000 ||
        window.DashboardSelection?.getSelectedAllFiltered?.() ||
        window.DashboardSelection?.getSelectedIds?.()?.size ||
        table.querySelector('[data-editing="true"], .row-checkbox:checked') ||
        table.contains(document.activeElement)) return;
    const snapshot = JSON.parse(saved.text);
    if (!snapshot.rows.length || snapshot.perPage > 100 || tm.lastData.perPage > 100) return;
    preview = { tm, table, previous: tm.lastData };
    table.inert = true;
    tm.updateRows(snapshot);
  }
  function finishPreview(confirmed) {
    if (!preview) return;
    const { tm, table, previous } = preview;
    preview = null;
    try {
      if (!confirmed) tm.updateRows(previous);
    } finally {
      table.inert = false;
    }
  }
  /**
   * Контроллер ЖИВОГО запроса счётчиков (второй фазы) или null.
   *
   * Зачем две фазы (15.11.2026). Владелец: «после действия долго висит
   * "Загрузка данных"». Замер на рабочей панели: после своей правки сервер
   * пересчитывает счётчики карточек по всей базе — ответ 1,1–1,3 с, а строки
   * таблицы без этого пересчёта приходят за 0,3 с. Таблица ждала карточки.
   * Теперь «Загрузка» снимается по лёгкому запросу (light=1), а карточки и
   * числа в списке статусов догружаются следом (stats_only=1) и таблицу не
   * держат. Каждое новое обновление отменяет недогруженные счётчики прошлого.
   */
  let statsController = null;

  function collectRefreshParams() {
    const params = new URLSearchParams(window.location.search);
    syncNumericRange(params, 'pharma', 'pharma_from', 'pharma_to', 'pharmaSlider');
    syncNumericRange(params, 'friends', 'friends_from', 'friends_to', 'friendsSlider');
    return params;
  }

  function syncNumericRange(params, prefix, fromId, toId, sliderId) {
    const fromInput = getEl(fromId);
    const toInput = getEl(toId);
    // У современных полей есть name, но нет id. Их значения уже в URL
    // формы. Старая синхронизация со слайдером стирала оба параметра.
    if (!fromInput && !toInput) return;
    const slider = getEl(sliderId);
    const min = slider ? parseInt(slider.getAttribute('data-min') || '0', 10) : null;
    const max = slider ? parseInt(slider.getAttribute('data-max') || '0', 10) : null;
    const fromVal = fromInput ? fromInput.value.trim() : '';
    const toVal = toInput ? toInput.value.trim() : '';

    if (fromVal !== '') {
      params.set(`${prefix}_from`, fromVal);
    } else {
      params.delete(`${prefix}_from`);
    }
    if (toVal !== '') {
      params.set(`${prefix}_to`, toVal);
    } else {
      params.delete(`${prefix}_to`);
    }
    if (min !== null && max !== null && fromVal !== '' && toVal !== '') {
      const numericFrom = parseInt(fromVal, 10);
      const numericTo = parseInt(toVal, 10);
      if (!Number.isNaN(numericFrom) && !Number.isNaN(numericTo) && numericFrom <= min && numericTo >= max) {
        params.delete(`${prefix}_from`);
        params.delete(`${prefix}_to`);
      }
    }
  }

  /**
   * Ставит плашку «Загружаем данные…» в середину ВИДИМОЙ части таблицы.
   * Таблица бывает выше экрана (телефон: ~3 400px), и по центру всей таблицы
   * плашка оказывалась за краем. Меряется в момент показа: вуаль уже
   * разложена (opacity 0, но не display: none), поэтому размеры честные.
   * position: sticky не годится — см. шапку assets/css/ring-loader.css.
   * @param {HTMLElement|null} overlay #tableLoading
   */
  function placeLoadingCard(overlay) {
    const card = overlay && overlay.querySelector('.table-loading-card');
    if (!card) return;
    const box = overlay.getBoundingClientRect();
    const viewH = window.innerHeight || document.documentElement.clientHeight;
    const top = Math.max(box.top, 0);
    const bottom = Math.min(box.bottom, viewH);
    if (bottom <= top) return; // таблица целиком вне экрана — оставляем запасной отступ
    const h = card.offsetHeight;
    const mid = (top + bottom) / 2 - box.top;
    const y = Math.min(mid - h / 2, box.height - h - 16);
    card.style.marginTop = Math.max(16, Math.round(y)) + 'px';
  }

  /** Показать/скрыть прелоадер таблицы и карточек. Скрытие при полном refresh делается после обновления DOM (счётчики + таблица). */
  function setTableLoadingState(isLoading) {
    clearTimeout(loadingTimer);
    const region = getEl('accountsTableSection');
    const feedback = getEl('resultsFeedback');
    if (region) region.setAttribute('aria-busy', String(isLoading));
    if (feedback) {
      feedback.textContent = isLoading ? 'Обновляем результаты…' : 'Результаты обновлены';
      feedback.classList.remove('is-error');
    }
    const overlay = getEl('tableLoading');
    if (overlay) overlay.style.removeProperty('display');
    if (isLoading) {
      // Не запускаем размытие и анимацию большой плашки прямо перед
      // поступлением короткого ответа. aria-busy уже установлен.
      loadingTimer = setTimeout(() => {
        if (overlay) {
          placeLoadingCard(overlay);
          overlay.classList.add('show');
        }
      }, 450);
    } else if (overlay) overlay.classList.remove('show');
  }

  async function refreshDashboardData(options) {
    if (typeof performance !== 'undefined' && performance.mark) {
      performance.mark('refresh-start');
    }
    if (refreshController) {
      try { refreshController.abort(); } catch(_) {}
    }
    finishPreview(false);
    cancelStats();
    const isLight = !!(options && (options.light === true || options.light === 'true'));
    const params = new URLSearchParams(window.location.search);
    if (isLight) {
      params.set('light', '1');
    }
    // Строки таблицы — всегда лёгким запросом: счётчики идут вторым (loadStats).
    const tableParams = new URLSearchParams(params);
    tableParams.set('light', '1');
    const url = 'refresh.php?' + tableParams.toString();
    const myController = new AbortController();
    refreshController = myController;
    const signal = myController.signal;

    let failed = false;
    // Данные ИМЕННО этого запроса легли на экран. Отменённый (его сменил более
    // свежий) и упавший запрос остаются false — подписчикам важно отличать.
    let applied = false;
    setTableLoadingState(true);

    try {
      const headers = { 'X-Requested-With': 'XMLHttpRequest' };
      // Ручное обновление или запись перечитывает таблицу. Старые страницы
      // остаются годными только для условного запроса, без предпросмотра.
      if (!(options && options.navigation)) {
        recentPages.forEach(page => { page.verified = 0; });
      }
      const saved = recentPages.get(url);
      if (saved && saved.expires > Date.now()) headers['If-None-Match'] = saved.tag;
      const responsePending = fetch(url, {
        credentials: 'same-origin',
        signal,
        cache: 'no-store',
        headers
      });
      if (saved && options && options.navigation && headers['If-None-Match']) {
        try { prepareRecentRows(saved); } catch (_) { finishPreview(false); }
      }
      const res = await responsePending;
      const same = res.status === 304 && !!headers['If-None-Match'];
      if (!res.ok && !same) throw new Error('HTTP ' + res.status);
      const tag = same ? saved.tag : res.headers && res.headers.get('ETag');
      const text = same ? saved.text : (tag ? await res.text() : null);
      const data = text ? JSON.parse(text) : await res.json();
      if (signal.aborted || refreshController !== myController) return;
      if (!data.success) throw new Error(data.error || 'Не удалось обновить данные');
      if (same) saved.verified = Date.now();
      else rememberPage(url, tag, text);
      if (typeof performance !== 'undefined' && performance.mark) {
        performance.mark('refresh-data-received');
      }

      const rowsLen = Array.isArray(data.rows) ? data.rows.length : 0;
      const filteredTotalNum = typeof data.filteredTotal === 'number' ? data.filteredTotal : null;

      // ── Фаза 1: Обновляем счётчики СИНХРОННО (мгновенно, до тяжёлых операций) ──
      const byId = (id) => document.getElementById(id);

      const showingCountTopEl = byId('showingCountTop');
      if (showingCountTopEl) showingCountTopEl.textContent = String(rowsLen);
      const showingCountEl = byId('showingCount');
      if (showingCountEl) showingCountEl.textContent = String(rowsLen);
      const showingOnPageTopEl = byId('showingOnPageTop');
      if (showingOnPageTopEl) showingOnPageTopEl.textContent = String(rowsLen);
      if (filteredTotalNum !== null) {
        // «4 198», а не «4198» / «4,198» — как сервер (format_count) и карточки
        const foundTotalTopEl = byId('foundTotalTop');
        if (foundTotalTopEl) foundTotalTopEl.textContent = filteredTotalNum.toLocaleString('ru-RU');
        const foundTotalEl = document.querySelector('#foundTotal');
        if (foundTotalEl) foundTotalEl.textContent = filteredTotalNum.toLocaleString('ru-RU');
      }

      // Плашка о режиме поиска («показаны похожие» / «только точные»).
      // Здесь же, где счётчики, и синхронно: иначе число найденного обновится,
      // а объяснение к нему останется от прошлого запроса.
      if (typeof data.searchNoticeHtml === 'string') {
        const noticeSlot = byId('searchNoticeSlot');
        if (noticeSlot) noticeSlot.innerHTML = data.searchNoticeHtml;
      }

      // Обновляем пагинацию синхронно
      if (typeof data.page === 'number') {
        const pageNumEl = getEl('pageNum');
        if (pageNumEl) pageNumEl.textContent = String(data.page);
        const pageJumpInputEl = getEl('pageJumpInput');
        if (pageJumpInputEl) {
          pageJumpInputEl.value = String(data.page);
          if (typeof data.pages === 'number') {
            pageJumpInputEl.max = String(data.pages);
          }
        }
      }
      if (typeof data.pages === 'number') {
        const pagesCountEl = getEl('pagesCount');
        if (pagesCountEl) pagesCountEl.textContent = String(data.pages);
      }

      if (typeof data.filteredTotal === 'number') {
        const tableEl = getEl('accountsTable');
        if (tableEl) tableEl.setAttribute('aria-rowcount', String(data.filteredTotal));
        if (window.DashboardSelection) {
          window.DashboardSelection.setFilteredTotalLive(data.filteredTotal);
        }
      }

      // ── Фаза 1.5: Пагинация — обновляем СИНХРОННО. outerHTML-замена лёгкая,
      //    а всё, что откладывалось до кадра, рисковало не примениться вовсе. ──
      if (data.paginationHtml !== undefined) {
        const nav = document.getElementById('paginationNav');
        if (nav) {
          if (data.paginationHtml) {
            nav.outerHTML = data.paginationHtml;
          } else {
            nav.style.display = 'none';
            nav.innerHTML = '';
          }
        } else if (data.paginationHtml) {
          const footerNav = document.querySelector('.dashboard-table__footer-nav');
          if (footerNav) {
            footerNav.insertAdjacentHTML('beforeend', data.paginationHtml);
          }
        }
      }
      // Как в footer.php: у одной страницы не оставляем пустое место
      // под кнопки и не повторяем число найденных строк.
      if (typeof data.pages === 'number') {
        const multi = data.pages > 1;
        const footerNav = document.querySelector('.dashboard-table__footer-nav');
        const footerDivider = document.querySelector('.dashboard-table__footer-divider');
        const pageInfo = document.querySelector('.dashboard-table__footer-pageinfo');
        [footerNav, footerDivider, pageInfo].forEach(el => {
          if (el) el.style.display = multi ? '' : 'none';
        });
        const showing = document.querySelector('.dashboard-table__footer-showing');
        if (showing) showing.style.display = multi || rowsLen !== filteredTotalNum ? '' : 'none';
      }

      // ── Фаза 2: применение данных к DOM ──────────────────────────────────
      // СИНХРОННО, а не в requestAnimationFrame. Раньше весь этот блок лежал в
      // rAF «ради одного reflow», и это молча теряло обновление целиком: кадр
      // браузер выдаёт не всегда (скрытая вкладка, перекрытое окно, дросселя-
      // ция рендера), а без кадра rAF не вызывается вовсе. Наблюдалось как
      // «крестик на chip сменил URL и снял галочку, а таблица и чипы старые»:
      // ответ сервера уже пришёл, применять его было некому.
      // Потери reflow тут нет — блок делает только записи в DOM, а чтения
      // (ширины, плотность, виртуализация) остались во вложенном rAF ниже:
      // их пропуск без кадра безвреден, потому что смотреть всё равно некому.
      // Побочный эффект переноса: исключение отсюда теперь ловит catch ниже —
      // пользователь видит тост и кнопку «Повторить», а не молчаливую ошибку в
      // консоли с навсегда висящим прелоадером, как было при вызове из rAF.
      function applyDataToDom() {
        // Карточки «Всего» и статусов здесь НЕ трогаем: в лёгком ответе
        // «всего» — это найденное по фильтру, а счётчиков статусов нет вовсе.
        // Их кладёт applyStatsToDom по ответу второй фазы.

        // Чипы — ДО таблицы. Они строятся из адреса, а не из ответа, но для
        // плавного сдвига меряют себя (getBoundingClientRect). После
        // updateRows() каждый такой замер заставлял браузер разложить всю новую
        // таблицу посреди кадра: 112 мс из ~260 мс перерисовки на замедленном
        // вчетверо процессоре (замер 05.12.2026). Стережёт
        // tests/test_filter_chip_refresh.php.
        if (typeof window.renderActiveFiltersFromUrl === 'function') {
          window.renderActiveFiltersFromUrl();
        }

        // Таблица (основная тяжёлая операция)
        let rowsChanged = true;
        if (window.tableModule && typeof window.tableModule.updateRows === 'function') {
          rowsChanged = window.tableModule.updateRows(data) !== false;
        }
        if (typeof performance !== 'undefined' && performance.mark) {
          performance.mark('refresh-end');
          performance.measure('refresh-total', 'refresh-start', 'refresh-end');
        }
        if (!(window.tableModule && typeof window.tableModule.updateRows === 'function')) {
          const fallbackBody = getS('#accountsTable tbody');
          if (fallbackBody && Array.isArray(data.rows)) {
            const columnsCount = document.querySelectorAll('#accountsTable thead th').length || 1;
            fallbackBody.innerHTML = !data.rows.length
              ? `<tr><td colspan="${columnsCount}" class="text-center text-muted py-5">Ничего не найдено</td></tr>`
              : data.rows.map(row => `<tr><td colspan="${columnsCount}" class="text-muted">#${row.id}</td></tr>`).join('');
          }
        }

        if (typeof domCache !== 'undefined' && typeof domCache.invalidate === 'function') {
          domCache.invalidate();
        }
        if (window.DashboardSelection && typeof window.DashboardSelection.invalidateCache === 'function') {
          window.DashboardSelection.invalidateCache();
        }

        if (window.DashboardSelection && typeof window.DashboardSelection.updateSelectedOnPageCounter === 'function') {
          window.DashboardSelection.updateSelectedOnPageCounter();
        }

        // Данные видны сразу. Анимация opacity у всего tbody создавала
        // отдельный слой на десятки тысяч ячеек при каждом перелистывании.
        if (!rowsChanged) return;

        // Layout-обновления в следующем кадре (после reflow от таблицы)
        requestAnimationFrame(() => {
          const table = getEl('accountsTable');
          if (!table) return;
          // TableModule сам планирует refreshLayout после записи строк.
          if (window.tableModule && window.tableModule.refreshLayout) {
            if (typeof window.updateStickyScrollbar === 'function') window.updateStickyScrollbar();
            return;
          }
          if (window.tableLayoutManager && typeof window.tableLayoutManager.refresh === 'function') {
            window.tableLayoutManager.refresh();
          } else if (typeof adjustTableDensity === 'function' && typeof syncHeaderWidths === 'function') {
            adjustTableDensity();
            syncHeaderWidths();
          }
          if (window.tableVirtualization && typeof window.tableVirtualization.refresh === 'function') {
            window.tableVirtualization.refresh();
          }
          if (typeof window.updateStickyScrollbar === 'function') {
            window.updateStickyScrollbar();
          }
        });
      }
      applyDataToDom();
      applied = true;
      // Сводка общая для всех фильтров этой таблицы. Навигация её не
      // меняет, а после записи или ручного обновления читаем сразу.
      if (!isLight && (!(options && options.navigation) || Date.now() >= statsFreshUntil)) {
        loadStats(params);
      }

    } catch (error) {
      if (error.name === 'AbortError' || (error.message && error.message.includes && error.message.includes('aborted'))) {
        return;
      }
      if (refreshController !== myController) return;
      failed = true;
      logErr('Ошибка обновления данных:', error);
      const errorMessage = error.message || 'Не удалось обновить данные';
      if (typeof showToast === 'function') {
        showToast(`Ошибка обновления: ${errorMessage}`, 'error');
      }
      const retryButton = document.createElement('button');
      retryButton.textContent = 'Повторить попытку';
      retryButton.className = 'btn btn-sm btn-primary mt-2';
      retryButton.onclick = () => {
        retryButton.remove();
        refreshDashboardData();
      };
      const tbody = getS('#accountsTable tbody');
      if (tbody && tbody.children.length === 0) {
        const tr = document.createElement('tr');
        const td = document.createElement('td');
        td.colSpan = 100;
        td.className = 'text-center py-5';
        td.innerHTML = `<i class="fas fa-exclamation-triangle fa-2x mb-3 text-danger"></i><div class="mb-3">${errorMessage}</div>`;
        td.appendChild(retryButton);
        tr.appendChild(td);
        tbody.innerHTML = '';
        tbody.appendChild(tr);
      }
    } finally {
      // Освобождаем контроллер, только если он всё ещё наш: более поздний
      // refresh мог уже положить свой, и обнулять чужой живой запрос нельзя.
      if (refreshController === myController) {
        finishPreview(applied);
        setTableLoadingState(false);
        const feedback = getEl('resultsFeedback');
        if (failed && feedback) {
          feedback.textContent = 'Не удалось обновить. Нажмите «Обновить», чтобы повторить.';
          feedback.classList.add('is-error');
        }
        refreshController = null;
      }
      // Полоса уже запланирована в кадре после отрисовки. Чтение ширины
      // здесь вынудило бы пересчитать всю таблицу до инициализации строк.
      // Параметры — те, с которыми ушёл запрос, а не текущий адрес: пока ответ
      // шёл, адрес мог уже смениться на следующий фильтр.
      notifyAfterRefresh({
        applied: applied,
        search: '?' + params.toString(),
        ...(options && options.navigation ? { navigation: true } : {})
      });
    }
  }

  // ── Вторая фаза: счётчики карточек и списка статусов ─────────────────────

  /** Отменить недогруженные счётчики прошлого обновления. */
  function cancelStats() {
    if (!statsController) return;
    try { statsController.abort(); } catch (_) {}
    statsController = null;
    const row = getEl('statsRow');
    if (row) row.setAttribute('aria-busy', 'false');
  }

  /**
   * Числа на карточках и в списках статусов по ответу stats_only=1.
   * @param {{totals?: {all?: number}, byStatus?: Object<string, number>}} data
   */
  function applyStatsToDom(data) {
    const totalEl = getS('[data-card="total"] .stat-value');
    if (totalEl && data.totals && typeof data.totals.all === 'number') {
      if (typeof updateStatValue === 'function') {
        updateStatValue(totalEl, data.totals.all);
      } else {
        totalEl.textContent = String(data.totals.all);
      }
    }

    if (!data.byStatus || typeof data.byStatus !== 'object') return;
    const emptyValue = getEl('emptyStatusCount');
    if (emptyValue) {
      const n = Number(data.byStatus[''] || 0);
      const emptyCard = emptyValue.closest('.stat-card');
      if (emptyCard) {
        emptyCard.classList.toggle('force-hidden', !n);
        emptyCard.classList.toggle('d-none', !n);
        const hidden = !n || emptyCard.classList.contains('hidden');
        if (emptyCard.hidden !== hidden) emptyCard.hidden = hidden;
      }
      const text = n ? n.toLocaleString('ru-RU') : '–';
      if (emptyValue.textContent !== text) emptyValue.textContent = text;
    }
    const statusCards = document.querySelectorAll('.stat-card[data-card^="status:"]');
    log('Обновление карточек статистики:', { cards_found: statusCards.length, byStatus_keys: Object.keys(data.byStatus) });
    statusCards.forEach(cardElement => {
      const statusKey = cardElement.getAttribute('data-status');
      if (!statusKey) return;
      const cnt = Object.prototype.hasOwnProperty.call(data.byStatus, statusKey) ? data.byStatus[statusKey] : 0;
      const valEl = cardElement.querySelector('.stat-value');
      if (valEl) {
        if (typeof updateStatValue === 'function') {
          updateStatValue(valEl, cnt);
        } else {
          valEl.textContent = String(cnt);
        }
      }
    });
    // Числа в списке статусов. Свой цикл здесь искал byStatus['__empty__'],
    // а сервер кладёт пустой статус под ключ '' — «Пустой статус» после
    // каждого обновления показывал 0 (на рабочей панели 436 → 0, 22.09.2026).
    if (window.DashboardStatusFilter) {
      window.DashboardStatusFilter.updateCounts(data.byStatus);
    }
    // Те же числа — в поле статуса окон смены статуса, переноса и проверки
    // (modules/status-picker.js): после смены статуса подсказки сразу
    // показывают новые числа, а не те, что были при загрузке страницы.
    if (window.DashboardStatusPicker && typeof window.DashboardStatusPicker.updateCounts === 'function') {
      window.DashboardStatusPicker.updateCounts(data.byStatus);
    }
    // И значки «+12 / −3 с прошлого захода» (modules/status-changes.js).
    if (window.DashboardStatusChanges) {
      window.DashboardStatusChanges.update(data.byStatus, data.totals && typeof data.totals.all === 'number' ? data.totals.all : undefined);
    }
    // Полоски величины и «Аккаунты» в боковой колонке (modules/sidebar.js);
    // числа в её строках уже обновил updateCounts выше.
    if (window.DashboardSidebar && typeof window.DashboardSidebar.update === 'function') {
      window.DashboardSidebar.update(data.byStatus, data.totals && typeof data.totals.all === 'number' ? data.totals.all : undefined);
    }
  }

  /**
   * Запросить счётчики с тем же фильтром, что у только что показанной таблицы.
   * Не ждётся вызывающим: refreshDashboardData() уже вернулся, «Загрузка»
   * снята. Сбой здесь — не повод пугать тостом: таблица верная, просто
   * карточки останутся с прошлыми числами до следующего обновления.
   * @param {URLSearchParams} baseParams параметры запроса таблицы
   */
  function loadStats(baseParams) {
    cancelStats();
    statsFreshUntil = 0;
    const ctrl = new AbortController();
    statsController = ctrl;
    const statsParams = new URLSearchParams(baseParams);
    statsParams.delete('light');
    statsParams.set('stats_only', '1');
    statsParams.set('counts_only', '1');
    const row = getEl('statsRow');
    if (row) row.setAttribute('aria-busy', 'true');

    fetch('refresh.php?' + statsParams.toString(), {
      credentials: 'same-origin',
      signal: ctrl.signal,
      cache: 'no-store',
      headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
      .then(res => {
        if (!res.ok) throw new Error('HTTP ' + res.status);
        return res.json();
      })
      .then(data => {
        if (statsController !== ctrl) return;
        if (!data || !data.success) throw new Error((data && data.error) || 'Не удалось обновить счётчики');
        applyStatsToDom(data);
        statsFreshUntil = Date.now() + 10000;
      })
      .catch(err => {
        if (statsController !== ctrl || (err && err.name === 'AbortError')) return;
        logErr('Счётчики карточек не обновились:', err);
      })
      .finally(() => {
        if (statsController !== ctrl) return;
        statsController = null;
        if (row) row.setAttribute('aria-busy', 'false');
      });
  }

  // ── Подписка на «данные обновились» ──────────────────────────────────────
  // Раньше модули (favorites, undo) оборачивали window.refreshDashboardData
  // своей функцией. Такая цепочка обёрток зависела от порядка подключения
  // скриптов, а обёртка в favorites.js глотала AbortError всей цепочки —
  // ошибку соседнего обработчика было не видно. Теперь — список подписчиков.
  const afterRefreshHandlers = [];

  /**
   * Подписаться на завершение обновления таблицы.
   * Обработчик вызывается ПОСЛЕ обновления — и при успехе, и при ошибке
   * (данные могли частично обновиться, подписчикам нужно пересчитать своё).
   * Исключение внутри одного обработчика не мешает остальным.
   *
   * Обработчик получает {applied, search}: applied — данные этого запроса
   * легли на экран (false при ошибке и при отмене более свежим запросом),
   * search — строка параметров, с которой запрос ушёл. Старым подписчикам,
   * которым это не нужно, аргумент не мешает.
   *
   * @param {function({applied: boolean, search: string, navigation?: boolean}): *} handler
   * @returns {Function} функция отписки
   */
  function onAfterRefresh(handler) {
    if (typeof handler !== 'function') return function () {};
    afterRefreshHandlers.push(handler);
    return function unsubscribe() {
      const i = afterRefreshHandlers.indexOf(handler);
      if (i !== -1) afterRefreshHandlers.splice(i, 1);
    };
  }

  /** Дёргает подписчиков, изолируя падения каждого. */
  function notifyAfterRefresh(info) {
    for (const handler of afterRefreshHandlers.slice()) {
      try {
        const result = handler(info);
        if (result && typeof result.catch === 'function') {
          result.catch(err => logErr('Ошибка обработчика afterRefresh:', err));
        }
      } catch (err) {
        logErr('Ошибка обработчика afterRefresh:', err);
      }
    }
  }

  window.refreshDashboardData = refreshDashboardData;
  window.DashboardRefresh = Object.assign(window.DashboardRefresh || {}, {
    onAfterRefresh: onAfterRefresh
  });
  window.collectRefreshParams = collectRefreshParams;
  window.syncNumericRange = syncNumericRange;
  window.setTableLoadingState = setTableLoadingState;
  Object.defineProperty(window, 'refreshController', {
    get: () => refreshController,
    configurable: true
  });
})();
