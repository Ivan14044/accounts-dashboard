/**
 * sidebar.js — боковая колонка главной «как Почта на Маке»
 * (разметка — templates/partials/dashboard/sidebar.php, вид — core-mac.css).
 *
 * Что делает:
 *   - щелчок по статусу = «только этот статус» через тот же список статусов
 *     фильтра (DashboardStatusFilter.selectOnlyStatus): одно состояние
 *     фильтра на странице, а не два, которые могут разойтись;
 *   - «Аккаунты» снимает фильтр по статусу (остальные фильтры не трогает);
 *   - подсветка выбранного статуса — по адресу страницы после каждого
 *     обновления таблицы, а не по щелчку: фильтр могли сменить и в списке;
 *   - закреплённые — те же, что в списке фильтра; булавка в колонке
 *     закрепляет там же (событие dashboard:status-quick-changed);
 *   - поиск по статусам — те же правила, что в списке (раскладка, регистр);
 *   - значки «+12 / −3 с прошлого просмотра» — из modules/status-changes.js
 *     (событие dashboard:status-changes);
 *   - тема: светлая / тёмная / как в системе через window.DashboardTheme.
 *
 * Чего здесь осознанно НЕТ:
 *   - своих чисел: числа в колонке обновляет DashboardStatusFilter.updateCounts
 *     (у них класс status-count); здесь — только полоски величины и «Всего»;
 *   - новых строк для статусов, появившихся после загрузки: в списке фильтра
 *     их тоже нет до перезагрузки, а щелчок по такой строке ничего бы не нашёл.
 *
 * Клавиатура: в списках статусов одна остановка Tab, дальше стрелки
 * (иначе до таблицы пришлось бы пройти сотню статусов). Булавка — только
 * мышью: с клавиатуры закрепляют в списке статусов фильтра.
 */
(function () {
  'use strict';

  var root = null;
  var lists = [];
  var lastChanges = [];

  function warn(msg) {
    if (typeof logger !== 'undefined' && logger && typeof logger.warn === 'function') logger.warn(msg);
  }

  // ── Чистая логика (стережёт tests/sidebar.test.cjs) ────────────────────

  /**
   * Доли для полосок величины: от самого большого статуса, не меньше 0.02
   * у ненулевых — как SidebarModel::statusRows() на сервере.
   * @param {Object<string, number>} byStatus
   * @return {Object<string, number>} статус → 0..1 (пустой статус не входит)
   */
  function shares(byStatus) {
    var out = {};
    var max = 0;
    Object.keys(byStatus || {}).forEach(function (k) {
      var v = Number(byStatus[k]);
      if (k !== '' && isFinite(v) && v > max) max = v;
    });
    Object.keys(byStatus || {}).forEach(function (k) {
      if (k === '') return;
      var v = Number(byStatus[k]);
      if (!isFinite(v) || v <= 0 || max <= 0) { out[k] = 0; return; }
      out[k] = Math.max(0.02, Math.round((v / max) * 1000) / 1000);
    });
    return out;
  }

  /**
   * Что подсветить по адресу страницы.
   * @param {string[]} statuses status[] из адреса
   * @param {boolean} empty есть ли empty_status
   * @return {{all: boolean, selected: Object<string, boolean>}}
   *         selected[''] — «Без статуса»
   */
  function activeFrom(statuses, empty) {
    var selected = {};
    (statuses || []).forEach(function (s) { selected[String(s)] = true; });
    if (empty) selected[''] = true;
    return { all: !Object.keys(selected).length, selected: selected };
  }

  /**
   * Число по-русски: 147137 → «147 137» (неразрывный пробел) — как
   * format_count() на сервере и toLocaleString('ru-RU') на карточках.
   * Отрицательное и мусор — «0».
   */
  function formatCount(n) {
    var v = Math.floor(Number(n));
    if (!isFinite(v) || v < 0) v = 0;
    return String(v).replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0');
  }

  /** Значок изменения: «+12», «−3» (настоящий минус), разряды — как formatCount. */
  function formatDelta(n) {
    return (n > 0 ? '+' : '−') + formatCount(Math.abs(n));
  }

  // ── DOM ────────────────────────────────────────────────────────────────

  function statusButtons() {
    return root ? Array.prototype.slice.call(root.querySelectorAll('.sb-status')) : [];
  }

  function rowOf(status) {
    var rows = root.querySelectorAll('#sbStatuses .sb-row');
    for (var i = 0; i < rows.length; i++) {
      if (rows[i].getAttribute('data-status') === status) return rows[i];
    }
    return null;
  }

  function filter() {
    return window.DashboardStatusFilter || null;
  }

  function urlState() {
    var params = new URLSearchParams(window.location.search);
    var f = filter();
    var statuses = f && typeof f.statusesInUrl === 'function'
      ? f.statusesInUrl()
      : (typeof window.getStatusValuesFromUrl === 'function' ? window.getStatusValuesFromUrl(params) : params.getAll('status[]'));
    return activeFrom(statuses, !!params.get('empty_status'));
  }

  function syncActive() {
    if (!root) return;
    var st = urlState();
    var all = document.getElementById('sbAll');
    if (all) {
      if (st.all) all.setAttribute('aria-current', 'page');
      else all.removeAttribute('aria-current');
    }
    statusButtons().forEach(function (btn) {
      var on = !!st.selected[btn.getAttribute('data-status') || ''];
      if (on) btn.setAttribute('aria-current', 'true');
      else btn.removeAttribute('aria-current');
    });
    lists.forEach(resetRoving);
  }

  function onStatusClick(btn) {
    var status = btn.getAttribute('data-status') || '';
    var f = filter();
    // Сразу подсвечиваем — таблица ещё грузится, а щелчок должен быть виден
    statusButtons().forEach(function (b) {
      if ((b.getAttribute('data-status') || '') === status) b.setAttribute('aria-current', 'true');
      else b.removeAttribute('aria-current');
    });
    var all = document.getElementById('sbAll');
    if (all) all.removeAttribute('aria-current');
    if (f && typeof f.selectOnlyStatus === 'function' && f.selectOnlyStatus(status)) return;
    // Списка статусов нет (не та страница или он не поднялся) — обычный переход
    var params = new URLSearchParams(window.location.search);
    params.delete('status[]');
    params.delete('status');
    params.delete('empty_status');
    params.delete('page');
    if (status === '') params.set('empty_status', '1');
    else params.append('status[]', status);
    window.location.search = params.toString();
  }

  function onAllClick(e) {
    var f = filter();
    if (e.metaKey || e.ctrlKey || e.shiftKey || e.button === 1) return; // новая вкладка — как ссылка
    if (!f || typeof f.clearStatuses !== 'function' || !document.getElementById('statusDropdown')) return;
    e.preventDefault();
    statusButtons().forEach(function (b) { b.removeAttribute('aria-current'); });
    e.currentTarget.setAttribute('aria-current', 'page');
    f.clearStatuses();
  }

  // ── Закреплённые ──────────────────────────────────────────────────────

  function renderPinned() {
    var box = document.getElementById('sbPinned');
    var section = document.getElementById('sbPinnedSection');
    if (!box || !section) return;
    var f = filter();
    var pinned = f && typeof f.pinnedStatuses === 'function' ? f.pinnedStatuses() : [];
    var pinnedSet = {};
    while (box.firstChild) box.removeChild(box.firstChild);
    pinned.forEach(function (status) {
      pinnedSet[status] = true;
      var src = rowOf(status);
      if (!src) return; // опустевший закреплённый — в колонке его нет
      var copy = src.cloneNode(true);
      copy.hidden = false;
      copy.classList.add('sb-row--pinned');
      box.appendChild(copy);
    });
    section.hidden = !box.children.length;
    Array.prototype.forEach.call(root.querySelectorAll('.sb-pin'), function (pin) {
      var on = !!pinnedSet[pin.getAttribute('data-status')];
      var name = pin.getAttribute('data-status');
      pin.setAttribute('aria-pressed', on ? 'true' : 'false');
      pin.setAttribute('title', on ? 'Открепить' : 'Закрепить');
      pin.setAttribute('aria-label', (on ? 'Открепить «' : 'Закрепить «') + name + '»');
    });
    renderDeltas(lastChanges);
    syncActive();
  }

  // ── Поиск ─────────────────────────────────────────────────────────────

  function onSearch(e) {
    var f = filter();
    var logic = f && f.logic;
    var q = e.target.value;
    var variants = logic && typeof logic.queryVariants === 'function' ? logic.queryVariants(q) : null;
    var plain = String(q || '').trim().toLowerCase();
    var shown = 0;
    Array.prototype.forEach.call(root.querySelectorAll('#sbStatuses .sb-row'), function (row) {
      var name = row.getAttribute('data-status') || 'Без статуса';
      var ok = !plain || (variants && typeof logic.matchesQuery === 'function'
        ? logic.matchesQuery(name, variants)
        : name.toLowerCase().indexOf(plain) !== -1);
      row.hidden = !ok;
      if (ok) shown++;
    });
    var nothing = document.getElementById('sbNothing');
    if (nothing) nothing.hidden = shown > 0;
    lists.forEach(resetRoving);
  }

  // ── Значки «с прошлого просмотра» ─────────────────────────────────────

  function renderDeltas(changes) {
    lastChanges = Array.isArray(changes) ? changes : [];
    var byName = {};
    lastChanges.forEach(function (c) { if (c && c.delta) byName[c.name] = c; });
    statusButtons().forEach(function (btn) {
      var old = btn.querySelector('.sb-delta');
      if (old) old.parentNode.removeChild(old);
      var c = byName[btn.getAttribute('data-status') || ''];
      if (!c) return;
      var badge = document.createElement('span');
      badge.className = 'sb-delta ' + (c.delta > 0 ? 'is-up' : 'is-down');
      badge.textContent = formatDelta(c.delta);
      badge.title = 'С прошлого просмотра: было ' + formatCount(c.before) + ', стало ' + formatCount(c.after);
      var count = btn.querySelector('.sb-count');
      btn.insertBefore(badge, count);
    });
  }

  // ── Тема ──────────────────────────────────────────────────────────────

  function syncTheme() {
    var mode = document.documentElement.getAttribute('data-theme-mode') || 'auto';
    Array.prototype.forEach.call(root.querySelectorAll('.sb-seg [data-theme-mode]'), function (b) {
      b.setAttribute('aria-pressed', b.getAttribute('data-theme-mode') === mode ? 'true' : 'false');
    });
  }

  // ── Клавиатура: одна остановка Tab на список, дальше стрелки ─────────

  function visibleItems(list) {
    return Array.prototype.filter.call(list.querySelectorAll('.sb-status'), function (b) {
      var li = b.closest('.sb-row');
      return !(li && li.hidden);
    });
  }

  function resetRoving(list) {
    var items = visibleItems(list);
    var current = null;
    items.forEach(function (b) { if (!current && b.getAttribute('aria-current') === 'true') current = b; });
    current = current || items[0];
    Array.prototype.forEach.call(list.querySelectorAll('.sb-status'), function (b) {
      b.tabIndex = b === current ? 0 : -1;
    });
  }

  function onListKey(e) {
    var list = e.currentTarget;
    var items = visibleItems(list);
    var i = items.indexOf(document.activeElement);
    if (i === -1) return;
    var next = null;
    if (e.key === 'ArrowDown') next = items[Math.min(items.length - 1, i + 1)];
    else if (e.key === 'ArrowUp') next = items[Math.max(0, i - 1)];
    else if (e.key === 'Home') next = items[0];
    else if (e.key === 'End') next = items[items.length - 1];
    if (!next) return;
    e.preventDefault();
    items.forEach(function (b) { b.tabIndex = b === next ? 0 : -1; });
    next.focus();
  }

  // ── Публичное ─────────────────────────────────────────────────────────

  /**
   * Новые числа после обновления счётчиков (dashboard-refresh.js). Сами числа
   * в строках уже обновил DashboardStatusFilter.updateCounts — здесь полоски
   * величины и «Аккаунты».
   * @param {Object<string, number>} byStatus вся таблица, без фильтра
   * @param {number} [total]
   */
  function update(byStatus, total) {
    if (!root || !byStatus || typeof byStatus !== 'object') return;
    var s = shares(byStatus);
    Array.prototype.forEach.call(root.querySelectorAll('.sb-status'), function (btn) {
      var name = btn.getAttribute('data-status') || '';
      var bar = btn.querySelector('.sb-mag i');
      if (bar && Object.prototype.hasOwnProperty.call(s, name)) bar.style.transform = 'scaleX(' + s[name] + ')';
    });
    var totalEl = document.getElementById('sbTotal');
    if (totalEl && typeof total === 'number' && isFinite(total)) {
      totalEl.textContent = formatCount(total);
    }
  }

  function init() {
    root = document.getElementById('macSidebar');
    if (!root || root.getAttribute('data-bound') === '1') return;
    root.setAttribute('data-bound', '1');

    lists = [document.getElementById('sbStatuses'), document.getElementById('sbPinned')].filter(Boolean);
    lists.forEach(function (list) { list.addEventListener('keydown', onListKey); });

    root.addEventListener('click', function (e) {
      var pin = e.target.closest('.sb-pin');
      if (pin) {
        var f = filter();
        if (f && typeof f.togglePinStatus === 'function') f.togglePinStatus(pin.getAttribute('data-status'));
        else warn('Колонка: список статусов не поднялся, закрепить нельзя');
        return;
      }
      var st = e.target.closest('.sb-status');
      if (st) { onStatusClick(st); return; }
      var mode = e.target.closest('.sb-seg [data-theme-mode]');
      if (mode && window.DashboardTheme) window.DashboardTheme.setMode(mode.getAttribute('data-theme-mode'));
    });
    var all = document.getElementById('sbAll');
    if (all) all.addEventListener('click', onAllClick);
    var search = document.getElementById('sbSearch');
    if (search) search.addEventListener('input', onSearch);

    document.addEventListener('dashboard:status-quick-changed', renderPinned);
    document.addEventListener('dashboard:status-changes', function (e) {
      renderDeltas(e && e.detail ? e.detail.changes : []);
    });
    document.addEventListener('dashboard:theme-change', syncTheme);
    window.addEventListener('popstate', syncActive);
    if (window.DashboardRefresh && typeof window.DashboardRefresh.onAfterRefresh === 'function') {
      window.DashboardRefresh.onAfterRefresh(function (info) {
        if (!info || info.applied !== false) syncActive();
      });
    }

    var sc = window.DashboardStatusChanges;
    if (sc && typeof sc.changes === 'function') lastChanges = sc.changes();
    renderPinned(); // заодно значки и подсветка
    syncTheme();
  }

  window.DashboardSidebar = {
    init: init,
    update: update,
    logic: { shares: shares, activeFrom: activeFrom, formatCount: formatCount, formatDelta: formatDelta }
  };
})();
