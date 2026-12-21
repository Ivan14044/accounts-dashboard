/**
 * Отметка строк не обходит всю страницу на каждый щелчок
 * (assets/js/modules/dashboard-selection.js).
 *
 * Запуск: node --test tests/selection-hot-path.test.cjs
 *
 * Жалоба владельца (07.12.2026): при отметке аккаунтов «клики долго
 * работают». Профиль шести щелчков по строкам на стенде (200 строк, 176
 * колонок): 128 мс из всей работы скрипта — поиск по всей странице.
 * Каждый щелчок искал шесть кнопок одним списком `#a, #b, …` (такой
 * запрос браузер ищет обходом ВСЕХ ~110 000 элементов) и все галочки строк
 * по всему документу. «Выделить все» вдобавок искал каждую из 200 галочек
 * отдельным запросом по документу.
 *
 * Тест стережёт:
 *   1) щелчок по строке не ищет кнопки списком по всему документу;
 *   2) «Выделить все» находит галочки одним проходом по таблице, а не
 *      запросом на каждую строку;
 *   3) результат прежний: кнопки включаются, галочки и подсветка строк
 *      стоят, счётчик верный.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const SRC = path.join(__dirname, '../assets/js/modules/dashboard-selection.js');
const BUTTONS = ['exportSelectedCsv', 'exportSelectedTxt', 'deleteSelected', 'changeStatusSelected', 'bulkEditFieldBtn', 'validateAccountsBtn'];

function load(n) {
  const rows = [];
  const boxes = [];
  for (let i = 1; i <= n; i++) {
    const cls = new Set();
    const tr = { id: i, classList: { add: (c) => cls.add(c), remove: (c) => cls.delete(c), toggle: (c, on) => (on ? cls.add(c) : cls.delete(c)), contains: (c) => cls.has(c) } };
    const cb = { value: String(i), checked: false, closest: (s) => (s === 'tr[data-id]' ? tr : null) };
    rows.push(tr); boxes.push(cb);
  }
  const calls = { docAll: [], doc: [], scoped: [] };
  const el = () => ({ disabled: true, style: {}, textContent: '', classList: { add() {}, remove() {}, toggle() {} }, querySelector: () => ({ innerHTML: '' }) });
  const byId = {};
  for (const id of BUTTONS.concat(['selectedCount', 'clearAllSelectedBtn', 'selectAllNotice', 'selectedOnPageCount', 'showingOnPageTop', 'selectAll'])) byId[id] = el();
  const tbody = { querySelectorAll: (s) => { calls.scoped.push(s); return s === '.row-checkbox' ? boxes : []; } };
  byId.accountsTable = { tBodies: [tbody], querySelector: (s) => (s === 'tbody' ? tbody : null) };
  const document = {
    body: { classList: { toggle() {} } },
    addEventListener() {},
    getElementById: (id) => byId[id] || null,
    querySelectorAll(sel) {
      calls.docAll.push(sel);
      if (sel === '.row-checkbox') return boxes;
      if (/^#/.test(sel)) return sel.split(',').map((s) => byId[s.trim().slice(1)]).filter(Boolean);
      return [];
    },
    querySelector(sel) {
      calls.doc.push(sel);
      const m = /^\.row-checkbox\[value="(\d+)"\]$/.exec(sel);
      if (m) return boxes[Number(m[1]) - 1] || null;
      if (sel === '#accountsTable tbody') return tbody;
      return null;
    },
  };
  const window = { __DASHBOARD_CONFIG__: { filteredTotal: n }, scheduleIdle: () => {} };
  const context = {
    window, document, console, performance: { now: () => 0 },
    localStorage: { getItem: () => null, setItem() {} },
    setTimeout: () => 0, clearTimeout() {},
  };
  vm.runInNewContext(fs.readFileSync(SRC, 'utf8'), context);
  return { api: window.DashboardSelection, boxes, rows, calls, byId };
}

test('щелчок по строке не ищет кнопки списком по всему документу', () => {
  const s = load(200);
  s.api.toggleRowSelection(5, true);
  const lists = s.calls.docAll.filter((sel) => sel.includes(','));
  assert.deepEqual(lists, [], 'запрос списком по документу: ' + lists.join(' | '));
  for (const id of BUTTONS) assert.equal(s.byId[id].disabled, false, id + ' включена');
  s.api.toggleRowSelection(5, false);
  for (const id of BUTTONS) assert.equal(s.byId[id].disabled, true, id + ' снова выключена');
});

test('«Выделить все» находит галочки одним проходом, а не запросом на строку', () => {
  const s = load(200);
  s.api.handleSelectAllChange(true);
  const perRow = s.calls.doc.filter((sel) => /row-checkbox\[value=/.test(sel));
  assert.equal(perRow.length, 0, 'запросов на каждую строку: ' + perRow.length);
  assert.ok(s.calls.docAll.filter((sel) => sel === '.row-checkbox').length + s.calls.scoped.length <= 3,
    'галочки ищутся считаные разы, а не по разу на строку');
  assert.equal(s.boxes.every((b) => b.checked), true, 'все 200 галочек стоят');
  assert.equal(s.rows.every((r) => r.classList.contains('row-selected')), true, 'все 200 строк подсвечены');
  assert.equal(s.api.getSelectedIds().size, 200);
  s.api.handleSelectAllChange(false);
  assert.equal(s.boxes.some((b) => b.checked), false);
  assert.equal(s.rows.some((r) => r.classList.contains('row-selected')), false);
  assert.equal(s.api.getSelectedIds().size, 0);
});

test('галочки строк ищутся в таблице, а не по всей странице', () => {
  const s = load(50);
  s.api.initCheckboxStates();
  assert.equal(s.calls.docAll.filter((sel) => sel === '.row-checkbox').length, 0,
    'галочки строк лежат в таблице — по всему документу их не ищем');
});

test('отметки синхронно обновляют счётчик и три состояния общей галочки', () => {
  const { api, byId } = load(2);
  const all = byId.selectAll;
  api.toggleRowSelection(1, true);
  assert.equal(byId.selectedOnPageCount.textContent, '1');
  assert.equal(all.indeterminate, true);
  assert.equal(all.checked, false);
  api.toggleRowSelection(2, true);
  assert.equal(all.indeterminate, false);
  assert.equal(all.checked, true);
  api.setSelectedAllFiltered(true);
  api.handleSelectAllChange(true, true);
  api.toggleRowSelection(2, false);
  assert.equal(api.getSelectedAllFiltered(), false);
  assert.equal(all.indeterminate, true);
  api.clearSelection();
  assert.equal(byId.selectedOnPageCount.textContent, '0');
  assert.equal(all.indeterminate, false);
  assert.equal(all.checked, false);
});
