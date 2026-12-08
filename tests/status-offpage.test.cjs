/**
 * Окно «Изменить статус» предупреждает об отмеченных строках, которых нет
 * на текущей странице (assets/js/modules/dashboard-selection.js и
 * assets/js/modules/dashboard-modals.js).
 *
 * Запуск: node --test tests/status-offpage.test.cjs
 *
 * Живой прогон на проде 08.12.2026: отметки строк хранятся в браузере и
 * переживают перезагрузку и смену фильтра. У владельца с прошлого раза
 * остались отмеченными 100 аккаунтов; на странице «disabled» ни одного из
 * них не видно и галочек нет, а окно «Статус» писало только «Выбрано строк:
 * 103» — «Применить» сменил бы статус и этим ста. Теперь окно говорит,
 * сколько из выбранных не на этой странице, и даёт одной кнопкой снять с
 * них отметку. Снимать молча нельзя: отметка вне страницы бывает нужной
 * («Найти по списку» отмечает найденные, где бы они ни были, а выбор
 * нескольких страниц подряд живёт между страницами).
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const SELECTION = fs.readFileSync('assets/js/modules/dashboard-selection.js', 'utf8');
const MODALS = fs.readFileSync('assets/js/modules/dashboard-modals.js', 'utf8');

function el(id, doc) {
  const classes = new Set();
  const listeners = {};
  return {
    id, disabled: false, innerHTML: '', textContent: '', hidden: false, value: '', style: {}, attrs: {}, listeners,
    get className() { return Array.from(classes).join(' '); },
    set className(v) { classes.clear(); String(v).split(/\s+/).filter(Boolean).forEach((c) => classes.add(c)); },
    classList: {
      add: (...c) => c.forEach((x) => classes.add(x)),
      remove: (...c) => c.forEach((x) => classes.delete(x)),
      contains: (c) => classes.has(c),
      toggle: (c, on) => { const w = on === undefined ? !classes.has(c) : !!on; if (w) classes.add(c); else classes.delete(c); return w; }
    },
    addEventListener(ev, fn) { (listeners[ev] = listeners[ev] || []).push(fn); },
    removeEventListener() {},
    setAttribute(k, v) { this.attrs[k] = String(v); },
    removeAttribute(k) { delete this.attrs[k]; },
    getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; },
    querySelector: () => null,
    focus() { doc.activeElement = this; },
    select() {},
    closest: () => null,
    fire(ev) { return Promise.all((listeners[ev] || []).map((fn) => fn({ preventDefault() {}, target: this }))); }
  };
}

/**
 * Главная: на странице строки pageIds, в браузере сохранены отметки saved.
 * Модуль отметок и окна — настоящие, всё остальное — заглушки.
 */
function setup(o) {
  const els = {};
  const doc = {
    readyState: 'complete', activeElement: null,
    body: { classList: el('body', null).classList },
    addEventListener() {},
    querySelector: () => null
  };
  const $ = (id) => els[id] || (els[id] = el(id, doc));
  doc.getElementById = $;
  // Галочки строк на странице — как в таблице: value = номер строки
  const boxes = o.pageIds.map((id) => Object.assign(el('cb' + id, doc), { value: String(id), checked: false }));
  doc.querySelectorAll = (sel) => (sel === '.row-checkbox' ? boxes : []);

  const store = { dashboard_selected_ids: JSON.stringify(o.saved) };
  const localStorage = {
    getItem: (k) => (k in store ? store[k] : null),
    setItem: (k, v) => { store[k] = String(v); },
    removeItem: (k) => { delete store[k]; }
  };
  const sent = [];
  const reply = (json, status) => Promise.resolve({ ok: !status || status < 300, status: status || 200, json: () => Promise.resolve(json) });
  const fetch = (url, opts) => {
    const b = opts && opts.body ? JSON.parse(opts.body) : {};
    sent.push(b);
    if (/status_update\.php/.test(url) && b.preview) {
      return reply({ success: true, preview: true, summary: { change: b.ids.length, already: 0, missing: 0, from: [], fingerprint: 'fp' + b.ids.length } });
    }
    return reply({ success: false }, 404);
  };
  const window = {
    __DASHBOARD_CONFIG__: { filteredTotal: 500 },
    DashboardConfig: { csrfToken: 'tok', currentTable: 'accounts' },
    getTableAwareUrl: (u) => u + '?table=accounts',
    matchMedia: () => ({ matches: false }),
    tableVirtualization: o.virtual ? { enabled: true, rowsData: o.pageIds.map((id) => ({ id: String(id) })) } : null
  };
  window.fetch = fetch;
  const ctx = vm.createContext({
    window, document: doc, localStorage, fetch, console, setTimeout, clearTimeout, Promise, JSON, Object, Array, Math, Number, String, Date, Set, Map, URLSearchParams,
    performance: { now: () => Date.now() },
    location: { search: '' },
    bootstrap: { Modal: { getOrCreateInstance: () => ({ show() {}, hide() {} }), getInstance: () => ({ hide() {} }) } }
  });
  vm.runInContext(SELECTION, ctx);
  vm.runInContext(MODALS, ctx);
  const DS = window.DashboardSelection;
  DS.init();
  return { window, DS, els: $, doc, sent, store };
}

const settle = (ms) => new Promise((r) => setTimeout(r, ms || 0));
const ids = (from, to) => Array.from({ length: to - from + 1 }, (_, i) => from + i);
const sortedIds = (set) => Array.from(set).sort((a, b) => a - b);

// ─── Отметки: что выбрано, но не на этой странице ─────────

test('отметки вне страницы: считаются и снимаются одной командой', () => {
  const env = setup({ pageIds: [1, 2, 3, 4, 5], saved: [1, 2, 3].concat(ids(101, 200)) });
  assert.equal(typeof env.DS.getOffPageIds, 'function', 'DashboardSelection.getOffPageIds есть');
  assert.equal(typeof env.DS.dropOffPage, 'function', 'DashboardSelection.dropOffPage есть');
  assert.deepEqual(Array.from(env.DS.getOffPageIds()).sort((a, b) => a - b), ids(101, 200));
  assert.equal(env.DS.dropOffPage(), 100, 'сняли сто');
  assert.deepEqual(sortedIds(env.DS.getSelectedIds()), [1, 2, 3], 'отметки на странице остались');
  assert.equal(env.DS.getOffPageIds().length, 0);
});

test('отметки вне страницы: снятие сохраняется в браузере', async () => {
  const env = setup({ pageIds: [1, 2, 3], saved: [2, 900, 901] });
  env.DS.dropOffPage();
  await settle(20); // сохранение уходит «в простое»
  assert.deepEqual(JSON.parse(env.store.dashboard_selected_ids), [2]);
});

test('отметки вне страницы: строки страницы берутся и из данных таблицы (длинная страница)', () => {
  const env = setup({ pageIds: [7, 8], saved: [7, 8, 9], virtual: true });
  assert.deepEqual(Array.from(env.DS.getOffPageIds()), [9]);
});

test('отметки вне страницы: «все по фильтру» — не про страницу, считать нечего', () => {
  const env = setup({ pageIds: [1, 2], saved: [1, 50] });
  env.DS.setSelectedAllFiltered(true);
  assert.equal(env.DS.getOffPageIds().length, 0);
  assert.equal(env.DS.dropOffPage(), 0);
  assert.deepEqual(sortedIds(env.DS.getSelectedIds()), [1, 50], 'ничего не снято');
});

// ─── Окно «Изменить статус» ────────────────────────────────

async function openStatusWindow(env, status) {
  env.window.DashboardModals.initStatusModal();
  env.els('statusInput').value = status || '';
  await env.els('changeStatusSelected').fire('click');
  await settle(30);
}

test('окно «Статус»: сколько выбранных не на этой странице — видно сразу', async () => {
  const env = setup({ pageIds: [1, 2, 3, 4, 5], saved: [1, 2, 3].concat(ids(101, 200)) });
  await openStatusWindow(env);
  assert.equal(env.els('statusScopeLine').textContent, 'Выбрано строк: 103');
  assert.equal(env.els('statusOffPage').hidden, false, 'предупреждение видно');
  assert.match(env.els('statusOffPageText').textContent, /^100 из них не на этой странице/);
  assert.match(env.els('statusOffPageText').textContent, /Статус сменится и у них/);
  assert.equal(env.els('statusOffPageDrop').hidden, false, 'кнопка «Снять с них отметку» есть');
});

test('окно «Статус»: «Снять с них отметку» — остаются только строки страницы, расчёт заново', async () => {
  const env = setup({ pageIds: [1, 2, 3, 4, 5], saved: [1, 2, 3].concat(ids(101, 200)) });
  await openStatusWindow(env, 'sold');
  const first = env.sent.filter((b) => b.preview);
  assert.equal(first.length, 1);
  assert.equal(first[0].ids.length, 103, 'первый расчёт — на все 103');

  await env.els('statusOffPageDrop').fire('click');
  await settle(30);
  assert.deepEqual(sortedIds(env.DS.getSelectedIds()), [1, 2, 3]);
  assert.equal(env.els('statusScopeLine').textContent, 'Выбрано строк: 3');
  assert.equal(env.els('statusOffPage').hidden, true, 'предупреждение ушло');
  const again = env.sent.filter((b) => b.preview);
  assert.equal(again.length, 2, 'расчёт пересчитан для нового выбора');
  assert.deepEqual(again[1].ids.slice().sort((a, b) => a - b), [1, 2, 3]);
  // Кнопка исчезла — фокус обязан остаться в окне, иначе Esc его не закроет
  assert.ok(env.doc.activeElement === env.els('statusModal') || env.doc.activeElement === env.els('statusInput'),
    'фокус в окне, а не на странице');
});

test('окно «Статус»: ни одной выбранной строки на странице — предупреждение без кнопки', async () => {
  const env = setup({ pageIds: [1, 2, 3], saved: ids(101, 200) });
  await openStatusWindow(env);
  assert.equal(env.els('statusOffPage').hidden, false);
  assert.match(env.els('statusOffPageText').textContent, /^Ни одной из них нет на этой странице/);
  assert.equal(env.els('statusOffPageDrop').hidden, true, 'снимать нечего оставить — кнопки нет');
});

test('окно «Статус»: всё выбранное на странице — предупреждения нет', async () => {
  const env = setup({ pageIds: [1, 2, 3, 4], saved: [1, 2, 3] });
  await openStatusWindow(env);
  assert.equal(env.els('statusScopeLine').textContent, 'Выбрано строк: 3');
  assert.equal(env.els('statusOffPage').hidden, true);
});

test('окно «Статус»: «все по фильтру» — предупреждения нет', async () => {
  const env = setup({ pageIds: [1, 2], saved: [1, 50] });
  env.DS.setSelectedAllFiltered(true);
  await openStatusWindow(env);
  assert.equal(env.els('statusScopeLine').textContent, 'Все строки по текущему фильтру');
  assert.equal(env.els('statusOffPage').hidden, true);
});
