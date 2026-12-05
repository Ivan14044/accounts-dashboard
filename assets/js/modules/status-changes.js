/**
 * «Что изменилось с прошлого захода» — на карточках статусов значок «+12» /
 * «−3», над карточками строка «С прошлого просмотра (вчера в 18:02)
 * изменились 6 статусов» и кнопка «Отметить просмотренным».
 * «Просмотра», а не «захода»: после «Отметить просмотренным» отсчёт идёт от
 * нажатия, и «с прошлого захода (в 15:09)» было бы неправдой.
 *
 * Откуда числа: те же счётчики по статусам, что на карточках — вся таблица,
 * без фильтра (byStatus). Первые — из страницы (window.__DASHBOARD_CONFIG__.
 * statusCounts, а не с экрана: скрытые и свёрнутые карточки на экране не
 * видны, и их статусы считались бы нулём), дальше — из каждого обновления
 * счётчиков (dashboard-refresh.js → update()).
 *
 * Как понимается «заход»: снимок чисел хранится в браузере (localStorage,
 * свой на каждую таблицу) — «база» (с чем сравниваем) и «последний» (что
 * видели в последний раз). Перерыв дольше GAP_MS = новый заход: база
 * становится тем, что человек видел в конце прошлого захода. Внутри захода
 * база стоит на месте — изменения за ночь не пропадают после первого
 * щелчка по фильтру. «Отметить просмотренным» ставит базу на текущие числа.
 *
 * Чего здесь осознанно нет:
 *   - «сколько пришло и сколько ушло» по отдельности: известна только
 *     разница чисел (было 100, стало 112 — это и +30/−18, и +12/0);
 *   - общего снимка на всех: в панель все входят под одним входом в базу
 *     (см. CLAUDE.md, «Список статусов в фильтре»), поэтому снимок — в
 *     браузере человека, а не на сервере;
 *   - изменений данных: модуль только читает числа и пишет в localStorage.
 */
(function () {
  'use strict';

  var GAP_MS = 30 * 60 * 1000; // перерыв дольше получаса — новый заход
  var KEY_PREFIX = 'dashboard_status_changes:';
  var SUMMARY_TOP = 3;          // сколько самых крупных изменений назвать в строке

  var table = 'accounts';
  var state = null;
  var summaryEl = null;
  var summaryTextEl = null;
  var resetBtn = null;

  // ── Чистая логика (её стережёт tests/status-changes.test.cjs) ────────────

  function storageKey(tableName) {
    return KEY_PREFIX + (tableName || 'accounts');
  }

  function isSnap(s) {
    return !!s && typeof s === 'object' && typeof s.at === 'number' &&
      !!s.counts && typeof s.counts === 'object';
  }

  /**
   * Следующее состояние после нового снимка.
   * @param {?{baseline: Object, last: Object}} prev то, что лежало в хранилище
   * @param {{at: number, counts: Object<string, number>, total: number}} snap
   * @param {number} gapMs перерыв, после которого начинается новый заход
   */
  function nextState(prev, snap, gapMs) {
    if (!prev || typeof prev !== 'object' || !isSnap(prev.baseline) || !isSnap(prev.last)) {
      return { baseline: snap, last: snap };
    }
    if (snap.at - prev.last.at > gapMs) {
      return { baseline: prev.last, last: snap };
    }
    return { baseline: prev.baseline, last: snap };
  }

  function num(v) {
    var n = Number(v);
    return isFinite(n) ? n : 0;
  }

  /**
   * Изменившиеся статусы, крупные сверху (при равенстве — по имени).
   * @return {Array<{name: string, before: number, after: number, delta: number}>}
   */
  function diff(before, after) {
    before = before && typeof before === 'object' ? before : {};
    after = after && typeof after === 'object' ? after : {};
    var names = {};
    Object.keys(before).forEach(function (k) { names[k] = true; });
    Object.keys(after).forEach(function (k) { names[k] = true; });
    var out = [];
    Object.keys(names).forEach(function (name) {
      var b = num(before[name]);
      var a = num(after[name]);
      if (a !== b) out.push({ name: name, before: b, after: a, delta: a - b });
    });
    out.sort(function (x, y) {
      var d = Math.abs(y.delta) - Math.abs(x.delta);
      return d !== 0 ? d : (x.name < y.name ? -1 : x.name > y.name ? 1 : 0);
    });
    return out;
  }

  function formatNumber(n) {
    return Number(n || 0).toLocaleString('ru-RU');
  }

  /** «+12», «−3» (настоящий минус, а не дефис) */
  function formatDelta(n) {
    return (n > 0 ? '+' : '−') + formatNumber(Math.abs(n));
  }

  function pad(n) { return (n < 10 ? '0' : '') + n; }

  /** Время снимка по часам браузера: «сегодня в 09:05», «вчера в 18:02», «01.12 в 07:00» */
  function formatSince(atMs, nowMs) {
    var at = new Date(atMs);
    var now = new Date(nowMs);
    var clock = pad(at.getHours()) + ':' + pad(at.getMinutes());
    var day = function (d) { return new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime(); };
    var days = Math.round((day(now) - day(at)) / 86400000);
    if (days === 0) return 'сегодня в ' + clock;
    if (days === 1) return 'вчера в ' + clock;
    var date = pad(at.getDate()) + '.' + pad(at.getMonth() + 1);
    if (at.getFullYear() !== now.getFullYear()) date += '.' + at.getFullYear();
    return date + ' в ' + clock;
  }

  function plural(n, one, few, many) {
    var m10 = n % 10;
    var m100 = n % 100;
    if (m10 === 1 && m100 !== 11) return one;
    if (m10 >= 2 && m10 <= 4 && (m100 < 12 || m100 > 14)) return few;
    return many;
  }

  // ── Хранилище ──────────────────────────────────────────────────────────

  function load() {
    try {
      var raw = window.localStorage.getItem(storageKey(table));
      return raw ? JSON.parse(raw) : null;
    } catch (_) {
      return null; // нет доступа к хранилищу или мусор в нём — как первый заход
    }
  }

  function save() {
    try {
      window.localStorage.setItem(storageKey(table), JSON.stringify(state));
    } catch (_) { /* приватный режим / переполнение — просто не запомним */ }
  }

  // ── Отрисовка ──────────────────────────────────────────────────────────

  function statusLabel(name) {
    return name === '' ? 'Пустой статус' : '«' + name + '»';
  }

  /**
   * Строка «число + значок». Значок в отдельной строке под числом сдвигал
   * число вверх, и в ряду карточек числа стояли на разной высоте (замер на
   * стенде 05.12.2026: 190 против 218px). Поэтому число заворачивается в
   * .stat-value-row, и значок встаёт рядом с ним. Внутрь самого .stat-value
   * значок класть нельзя: число перерисовывают через textContent
   * (dashboard-refresh.js, dashboard-stats.js), и значок стёрся бы. Обёртка
   * создаётся один раз и остаётся — все, кто ищет число, ищут его потомком
   * карточки, а не прямым ребёнком.
   */
  function valueRow(card) {
    var value = card.querySelector('.stat-value');
    if (!value || !value.parentNode) return null;
    var parent = value.parentNode;
    if (parent.classList && parent.classList.contains('stat-value-row')) return parent;
    var row = document.createElement('div');
    row.className = 'stat-value-row';
    parent.insertBefore(row, value);
    row.appendChild(value);
    return row;
  }

  function setBadge(card, delta, before, after) {
    if (!card) return;
    var old = card.querySelector('.stat-delta');
    if (old) old.parentNode.removeChild(old);
    if (!delta) return;
    var badge = document.createElement('span');
    badge.className = 'stat-delta ' + (delta > 0 ? 'is-up' : 'is-down');
    badge.textContent = formatDelta(delta);
    var hint = 'С прошлого просмотра: было ' + formatNumber(before) + ', стало ' + formatNumber(after);
    badge.title = hint;
    badge.setAttribute('aria-label', formatDelta(delta) + '. ' + hint);
    var row = valueRow(card);
    (row || card).appendChild(badge);
  }

  function render() {
    if (!state) return;
    var base = state.baseline;
    var last = state.last;
    var changes = diff(base.counts, last.counts);
    var byName = {};
    changes.forEach(function (c) { byName[c.name] = c; });

    document.querySelectorAll('.stat-card[data-card^="status:"]').forEach(function (card) {
      var c = byName[card.getAttribute('data-status') || ''];
      setBadge(card, c ? c.delta : 0, c ? c.before : 0, c ? c.after : 0);
    });
    var totalDelta = num(last.total) - num(base.total);
    setBadge(document.querySelector('.stat-card[data-card="total"]'), totalDelta, num(base.total), num(last.total));
    // Те же значки — в боковой колонке (modules/sidebar.js рисует их сам)
    try {
      document.dispatchEvent(new CustomEvent('dashboard:status-changes', { detail: { changes: changes } }));
    } catch (_) { /* без CustomEvent колонка возьмёт значки через changes() при запуске */ }

    if (!summaryEl) return;
    if (!changes.length) {
      summaryEl.hidden = true;
      return;
    }
    var top = changes.slice(0, SUMMARY_TOP).map(function (c) {
      return statusLabel(c.name) + ' ' + formatDelta(c.delta);
    }).join(', ');
    var n = changes.length;
    summaryTextEl.textContent = 'С прошлого просмотра (' + formatSince(base.at, Date.now()) + ') ' +
      plural(n, 'изменился', 'изменились', 'изменились') + ' ' + formatNumber(n) + ' ' +
      plural(n, 'статус', 'статуса', 'статусов') + ': ' + top + (n > SUMMARY_TOP ? ' и другие.' : '.');
    summaryEl.hidden = false;
  }

  // ── Публичное ──────────────────────────────────────────────────────────

  function cleanCounts(obj) {
    var out = {};
    if (!obj || typeof obj !== 'object') return out;
    Object.keys(obj).forEach(function (k) { out[k] = num(obj[k]); });
    return out;
  }

  /**
   * Новые числа (вся таблица, без фильтра). Зовётся при загрузке страницы
   * и после каждого обновления счётчиков.
   * @param {Object<string, number>} byStatus
   * @param {number} [total] «Всего аккаунтов»; если не пришло — сумма по статусам
   */
  function update(byStatus, total) {
    if (!byStatus || typeof byStatus !== 'object' || !Object.keys(byStatus).length) return;
    var counts = cleanCounts(byStatus);
    if (typeof total !== 'number') {
      total = Object.keys(counts).reduce(function (s, k) { return s + counts[k]; }, 0);
    }
    state = nextState(state || load(), { at: Date.now(), counts: counts, total: total }, GAP_MS);
    save();
    render();
  }

  /**
   * Текущие изменения с прошлого просмотра — для боковой колонки, которая
   * запускается позже первого render() и его событие не застаёт.
   * @return {Array<{name: string, before: number, after: number, delta: number}>}
   */
  function currentChanges() {
    return state ? diff(state.baseline.counts, state.last.counts) : [];
  }

  /** Отметить просмотренным: база = то, что сейчас на экране. */
  function markSeen() {
    if (!state) return;
    state = { baseline: state.last, last: state.last };
    save();
    render();
  }

  /**
   * Кнопка прячется вместе со строкой, и фокус клавиатуры улетал в начало
   * страницы (проверено на стенде 05.12.2026: activeElement → BODY).
   * Передаём его карточкам — к ним человек и шёл.
   */
  function onSeenClick() {
    var hadFocus = document.activeElement === resetBtn;
    markSeen();
    if (!hadFocus) return;
    var grid = document.getElementById('statsRow');
    if (!grid) return;
    if (!grid.hasAttribute('tabindex')) grid.setAttribute('tabindex', '-1');
    try { grid.focus({ preventScroll: true }); } catch (_) { grid.focus(); }
  }

  function init() {
    var cfg = window.__DASHBOARD_CONFIG__ || {};
    table = cfg.currentTable || 'accounts';
    summaryEl = document.getElementById('statusChanges');
    summaryTextEl = document.getElementById('statusChangesText');
    resetBtn = document.getElementById('statusChangesSeen');
    if (resetBtn && resetBtn.dataset.bound !== '1') {
      resetBtn.dataset.bound = '1';
      resetBtn.addEventListener('click', onSeenClick);
    }
    if (cfg.statusCounts) {
      update(cfg.statusCounts, typeof cfg.totalAll === 'number' ? cfg.totalAll : undefined);
    }
  }

  window.DashboardStatusChanges = {
    init: init,
    update: update,
    markSeen: markSeen,
    changes: currentChanges,
    logic: {
      nextState: nextState,
      diff: diff,
      formatDelta: formatDelta,
      formatSince: formatSince,
      storageKey: storageKey
    }
  };
})();
