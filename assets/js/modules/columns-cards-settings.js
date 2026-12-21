/**
 * Настройки видимости колонок и карточек статистики.
 *
 * Вынесено из dashboard-init.js 2026-08-09 — четвёртый шаг разбора. Здесь:
 * загрузка и сохранение настроек (localStorage + серверные user_settings),
 * скрытие/показ колонки таблицы и карточки статистики, применение сохранённой
 * видимости к свежеотрисованным строкам.
 *
 * ВАЖНО про удалённую копию. В репозитории лежал assets/js/features/settings-columns-cards.js
 * с теми же пятью функциями — неподключённая сирота от неоконченного разбора.
 * Подключать её было нельзя: это была БОЛЕЕ СТАРАЯ версия (toggleCardVisibility
 * 37 строк против 62 живых), то есть без логики, дописанной после того выноса.
 * Молчаливый откат поведения = потерянные настройки пользователя. Поэтому в
 * модуль переехала живая реализация, а сирота удалена.
 *
 * Ключи localStorage — из modules/constants.js, своих копий здесь нет.
 * Остальные зависимости берутся из глобальной области в момент вызова:
 * getSel, logger, showToast, saveHiddenCards (из dashboard-init.js).
 */
(function () {
  'use strict';

  // Старое «status:_» скрывало сразу все русские статусы. При чтении
  // восстанавливаем ту же группу. Следующее ручное сохранение запишет
  // точные ключи, и каждый флажок после этого уже независим.
  function resolveHiddenCardKeys(ids) {
    if (!Array.isArray(ids)) return [];
    if (!ids.some(id => /^status:\w*_\w*$/.test(id))) return ids;
    const oldKeys = new Set(ids);
    const keys = new Set(ids);
    document.querySelectorAll('.stat-card[data-card-legacy]').forEach(card => {
      const legacy = card.getAttribute('data-card-legacy');
      if (!oldKeys.has(legacy)) return;
      keys.delete(legacy);
      keys.add(card.getAttribute('data-card'));
    });
    return Array.from(keys);
  }

  // ===== Функции настроек =====
  function loadSettings() {
    try {
      // Загружаем настройки колонок
      const savedColumns = localStorage.getItem(LS_KEY_COLUMNS);
      const visibleColumns = savedColumns ? JSON.parse(savedColumns) : null;
      // Определяем новые колонки (в схеме появились новые поля)
      let knownCols = [];
      try { const k = localStorage.getItem(LS_KEY_KNOWN_COLS); if (k) knownCols = JSON.parse(k) || []; } catch(_) {}
      const ALL_COL_KEYS = Array.from(document.querySelectorAll('.column-toggle')).map(cb => cb.getAttribute('data-col'));
      const newCols = ALL_COL_KEYS.filter(c => !knownCols.includes(c));

      document.querySelectorAll('.column-toggle').forEach(cb => {
        const colName = cb.getAttribute('data-col');
        let isChecked = cb.checked; // дефолт по HTML
        if (visibleColumns) {
          isChecked = visibleColumns.includes(colName) || newCols.includes(colName);
        }
        cb.checked = isChecked;
        if (isChecked) askedColumns.delete(colName);
      });
      // Сохраняем актуально известный список колонок
      localStorage.setItem(LS_KEY_KNOWN_COLS, JSON.stringify(ALL_COL_KEYS));
    
      // Упрощенная логика: используем только список скрытых карточек
      // Загружаем скрытые карточки из localStorage
      const hiddenCards = [];
      try {
        const savedHidden = localStorage.getItem(LS_KEY_HIDDEN_CARDS);
        if (savedHidden) {
          hiddenCards.push(...resolveHiddenCardKeys(JSON.parse(savedHidden)));
        }
      } catch (e) {
        logger.error('Error loading hidden cards in loadSettings:', e);
      }
    
      // Синхронизируем чекбоксы с сохранённым состоянием скрытых карточек.
      // НЕ вызываем toggleCardVisibility — скрытием управляют cards-hide-sync.js
      // и loadHiddenCards(). loadSettings только обновляет чекбоксы.
      document.querySelectorAll('.card-toggle').forEach(cb => {
        const cardName = cb.getAttribute('data-card');
        if (!cardName || cardName.trim() === '') {
          return;
        }
        cb.checked = !hiddenCards.includes(cardName);
      });

      // Компактный режим отключен
    } catch (e) {
      logger.error('Error loading settings:', e);
    }

    // Сначала убираем скрытые колонки. При недоступном localStorage
    // оставляем исходные галочки, но редакторы всё равно должны работать.
    applySavedColumnVisibility();
  }

  // Только первая загрузка. Строки после AJAX уже содержат редакторы.
  function preparePlainCell(cell, empty) {
    const wrap = document.createElement('div');
    wrap.className = 'editable-field-wrap';
    wrap.dataset.rowId = cell.parentElement.dataset.id;
    wrap.dataset.field = cell.dataset.col;
    if (cell.dataset.fieldType === 'numeric') {
      wrap.dataset.fieldType = 'numeric';
      delete cell.dataset.fieldType;
    }
    const value = document.createElement('span');
    value.className = empty ? 'text-muted field-value' : 'field-value';
    value.textContent = cell.textContent;
    wrap.appendChild(value);
    cell.replaceChildren(wrap);
    delete cell.dataset.plain;
  }

  function saveSettings() {
    try {
      // Сохраняем настройки колонок
      const visibleColumns = [];
      document.querySelectorAll('.column-toggle:checked').forEach(cb => {
        visibleColumns.push(cb.getAttribute('data-col'));
      });
      localStorage.setItem(LS_KEY_COLUMNS, JSON.stringify(visibleColumns));
      // Обновляем известные колонки (для детекта будущих изменений схемы)
      const ALL_COL_KEYS = Array.from(document.querySelectorAll('.column-toggle')).map(cb => cb.getAttribute('data-col'));
      localStorage.setItem(LS_KEY_KNOWN_COLS, JSON.stringify(ALL_COL_KEYS));
    
      // Упрощенная логика: настройки карточек сохраняются через saveHiddenCards()
      // Здесь только синхронизируем скрытые карточки с чекбоксами
      // Список скрытых карточек уже сохранен в saveHiddenCards()
    
      const status = document.getElementById('settingsSaveStatus');
      if (status) status.textContent = 'Колонки сохранены на этом устройстве.';
    } catch (e) {
      logger.error('Error saving settings:', e);
      const status = document.getElementById('settingsSaveStatus');
      if (status) status.textContent = 'Не удалось сохранить колонки. Повторите изменение.';
      else showToast('Ошибка сохранения настроек', 'error');
    }
  }

  // ===== Скрытые колонки: в строках таблицы их нет вовсе =====
  //
  // Было (до 07.12.2026): каждая строка несла все колонки таблицы (на проде
  // 176, видно 21), а лишние прятались стилем — по проходу по ВСЕМУ
  // документу на каждую колонку, ~35 000 записей стиля после каждого
  // обновления таблицы. Плюс до этого браузер успевал разложить таблицу со
  // всеми колонками. Замер на стенде (200 строк): 106 878 элементов в
  // таблице против 13 103 без скрытых ячеек, кадр после «Применить»
  // 505–534 мс против 117–266 мс, и все остальные действия на странице
  // дешевле во столько же раз — им меньше обходить.
  //
  // Стало: строки, которые рисует скрипт (table-module.js), сразу несут
  // только видимые колонки — спрашивают getHiddenColumns(). Строки, пришедшие
  // с сервером целиком, чистятся одним проходом. Заголовки (th) остаются в
  // разметке все — их 176, это дёшево, — и прячутся стилем.
  //
  // Показали колонку, которой в строках нет, — строки перерисовываются из
  // последнего ответа сервера (tableModule.redraw), а если его нет (страница
  // как пришла) — запрашиваются заново, один раз. До этого заголовок колонки
  // спрятан: иначе он съехал бы над чужими ячейками.
  //
  // Состояние колонки — галочка в окне настроек (её выставляет loadSettings),
  // как и у выгрузки (dashboard-export.js): сохранённый список общий на все
  // таблицы и может отставать от того, что видно. Стережёт
  // tests/table-hidden-columns.test.cjs.

  /** Имена колонок, у которых снята галочка в окне настроек. */
  function getHiddenColumns() {
    const hidden = new Set();
    const toggles = document.querySelectorAll('.column-toggle');
    for (let i = 0; i < toggles.length; i++) {
      if (!toggles[i].checked) hidden.add(toggles[i].getAttribute('data-col'));
    }
    return hidden;
  }

  // Колонки, за которыми уже ходили на сервер и не получили. Повторно за ними
  // не идём, пока их галочку не тронут снова, — иначе ответ без колонки
  // запускал бы следующий запрос бесконечно.
  const askedColumns = new Set();
  let syncQueued = false;

  /**
   * Убирает ячейки скрытых колонок из строк — один проход по таблице.
   * @return {Set<string>|null} колонки, которые есть в строках; null — строк
   *   с данными нет (пустая выдача), значит, недостающих колонок быть не может.
   */
  function pruneBodyCells(body, hidden) {
    let present = null;
    const rows = body ? body.rows : [];
    for (let r = 0; r < rows.length; r++) {
      const row = rows[r];
      if (!row.hasAttribute('data-id')) continue; // «Ничего не найдено», распорки виртуализации
      const seen = present ? null : new Set();
      const cells = row.cells;
      for (let c = cells.length - 1; c >= 0; c--) {
        const cell = cells[c];
        const col = cell.getAttribute('data-col');
        if (!col) continue; // галочка, избранное, «Открыть»
        if (hidden.has(col)) {
          cell.remove();
          continue;
        }
        // Виртуализация подставляет остальные исходные строки при прокрутке.
        const plain = cell.getAttribute('data-plain');
        if (plain !== null) preparePlainCell(cell, plain === 'empty');
        if (seen) seen.add(col);
      }
      if (seen) present = seen;
    }
    return present;
  }

  /**
   * Приводит таблицу к галочкам окна настроек: чистит строки, ставит
   * видимость заголовков, при нехватке колонки перерисовывает строки.
   * Синхронная: её зовут table-module.js после отрисовки строк.
   */
  function syncTableColumns() {
    const table = document.getElementById('accountsTable');
    if (!table) return;
    const hidden = getHiddenColumns();
    const present = pruneBodyCells(table.tBodies && table.tBodies[0], hidden);
    const missing = [];
    const ths = table.tHead ? table.tHead.querySelectorAll('th[data-col]') : [];
    for (let i = 0; i < ths.length; i++) {
      const col = ths[i].getAttribute('data-col');
      let show = !hidden.has(col);
      if (show && present && !present.has(col)) {
        show = false;
        missing.push(col);
      }
      const want = show ? '' : 'none';
      if (ths[i].style.display !== want) ths[i].style.display = want;
    }
    if (missing.length) redrawForColumns(missing);
  }

  function redrawForColumns(missing) {
    const tm = window.tableModule;
    if (tm && typeof tm.redraw === 'function' && tm.redraw(missing)) return;
    const notAsked = missing.filter(col => !askedColumns.has(col));
    if (!notAsked.length || typeof window.refreshDashboardData !== 'function') return;
    notAsked.forEach(col => askedColumns.add(col));
    window.refreshDashboardData();
  }

  /**
   * Показать/спрятать колонку. Состояние берётся из галочек окна настроек,
   * аргументы — ради старых вызовов (dashboard-init.js).
   * Работа откладывается до конца текущего события: «Выбрать все» шлёт по
   * событию на колонку, а пройтись по таблице и перерисовать строки надо
   * один раз.
   */
  function toggleColumnVisibility(colName, visible) {
    if (visible) askedColumns.delete(colName);
    if (syncQueued) return;
    syncQueued = true;
    Promise.resolve().then(() => {
      syncQueued = false;
      syncTableColumns();
    });
  }

  // Применяет видимость колонок к текущей таблице (включая новые строки).
  // Старое имя оставлено: его зовут table-module.js и виртуализация.
  function applySavedColumnVisibility() {
    try {
      syncTableColumns();
    } catch (e) {
      if (typeof logger !== 'undefined') logger.error('applySavedColumnVisibility:', e);
    }
  }

  // Устанавливаем видимость без замеров и анимации. Используется и
  // при массовом выборе, когда весь список меняется за один кадр.
  function setCardVisible(card, visible) {
    card.classList.toggle('hidden', !visible);
    card.classList.remove('d-none', 'force-hidden');
    card.hidden = !visible;
    if (visible) {
      ['display', 'opacity', 'visibility', 'pointer-events'].forEach(prop => card.style.removeProperty(prop));
    } else {
      card.style.setProperty('display', 'none', 'important');
      card.style.setProperty('opacity', '0', 'important');
      card.style.setProperty('visibility', 'hidden', 'important');
      card.style.setProperty('pointer-events', 'none', 'important');
    }
  }

  function toggleCardVisibility(cardName, visible) {
    if (!cardName || cardName.trim() === '') {
      logger.warn('toggleCardVisibility: cardName is empty');
      return;
    }
  
    // Экранируем специальные символы в селекторе для безопасности
    const escapedCardName = cardName.replace(/[!"#$%&'()*+,.\/:;<=>?@[\\\]^`{|}~]/g, '\\$&');
  
    // Используем селектор для поиска карточки с правильным атрибутом
    const cardElement = getSel(`.stat-card[data-card="${escapedCardName}"]`);
  
    if (!cardElement) {
      logger.warn(`Card not found: ${cardName}`, {
        searched: escapedCardName,
        available: Array.from(document.querySelectorAll('.stat-card')).map(c => c.getAttribute('data-card'))
      });
      return;
    }
  
    const grid = cardElement.parentElement;
    const motion = document.readyState === 'complete' && !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const positions = motion ? new Map(Array.from(grid.querySelectorAll('.stat-card')).filter(el => el.offsetHeight).map(el => [el, el.getBoundingClientRect()])) : new Map();
    setCardVisible(cardElement, visible);

    positions.forEach((before, el) => {
      if (!el.offsetHeight || !el.animate) return;
      const after = el.getBoundingClientRect();
      const dx = before.left - after.left, dy = before.top - after.top;
      if (Math.abs(dx) + Math.abs(dy) < 1) return;
      el.getAnimations().forEach(a => a.cancel());
      el.animate([{ transform: `translate(${dx}px, ${dy}px)` }, { transform: 'translate(0, 0)' }], { duration: 360, easing: 'cubic-bezier(0.16, 1, 0.3, 1)' });
    });
  }

  // Наружу — всё, что зовут снаружи: dashboard-init.js, table-module.js
  // (applySavedColumnVisibility после перерисовки) и dashboard-stats.js.
  window.loadSettings               = loadSettings;
  window.resolveHiddenCardKeys      = resolveHiddenCardKeys;
  window.saveSettings               = saveSettings;
  window.toggleColumnVisibility     = toggleColumnVisibility;
  window.applySavedColumnVisibility = applySavedColumnVisibility;
  window.getHiddenColumns           = getHiddenColumns;
  window.setCardVisible             = setCardVisible;
  window.toggleCardVisibility       = toggleCardVisibility;
})();
