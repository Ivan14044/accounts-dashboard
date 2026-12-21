/**
 * Скрытых колонок в строках таблицы нет вовсе
 * (assets/js/modules/columns-cards-settings.js, assets/js/table-module.js).
 *
 * Запуск: node --test tests/table-hidden-columns.test.cjs
 *
 * Жалоба владельца (07.12.2026): при переносе 200 аккаунтов в статус «сайт
 * тупит, микрофризы». На проде у таблицы 176 колонок, видно 21. Раньше каждая
 * строка несла все 176 ячеек, а лишние прятались стилем по одной: после
 * каждого обновления таблицы 176 проходов по всей странице и ~35 000
 * записей стиля, а до этого — раскладка таблицы со ВСЕМИ колонками.
 * Замер на стенде (200 строк): в таблице 106 878 элементов против 13 103
 * у тех же строк без скрытых ячеек, кадр после «Применить» 505–534 мс
 * против 117–266 мс.
 *
 * Тест стережёт:
 *   1) строки, нарисованные скриптом, несут только видимые колонки, а ячейка
 *      «Избранное» остаётся на месте и при скрытом номере;
 *   2) строки, пришедшие с сервером целиком, чистятся за ОДИН проход, а не
 *      по проходу на колонку;
 *   3) показанная колонка, которой нет в строках, появляется: строки
 *      перерисовываются из последнего ответа, а если его нет — запрашиваются
 *      один раз; заголовок до этого не торчит над чужими ячейками;
 *   4) галочки окна настроек не прячутся вместе с колонкой (старое
 *      `[data-col="…"]` по всему документу задевало и их).
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const ROOT = path.join(__dirname, '..');
const tick = () => new Promise((r) => setTimeout(r, 0));

// ── 1. Строки, нарисованные скриптом ──────────────────────────────────────

function loadTableModule(hidden) {
  const window = { location: { search: '?per_page=200' } };
  const context = {
    document: { readyState: 'complete', getElementById: () => null, querySelector: () => null },
    window, URLSearchParams, console,
    requestAnimationFrame: () => 0,
    getHiddenColumns: () => new Set(hidden),
  };
  vm.runInNewContext(fs.readFileSync(path.join(ROOT, 'assets/js/table-module.js'), 'utf8'), context);
  const tm = new window.TableModule(null);
  const tbody = { html: '', set innerHTML(v) { this.html = v; }, get innerHTML() { return this.html; } };
  tm.table = { querySelector: (s) => (s === 'tbody' ? tbody : null) };
  return { tm, tbody, context };
}

const DATA = {
  columns: ['id', 'login', 'email', 'status'],
  rows: [{ id: 7, login: 'u7', email: 'a@b.c', status: 'new' }, { id: 8, login: 'u8', email: '', status: 'ban' }],
};

test('строки из ответа сервера несут только видимые колонки', () => {
  const { tm, tbody } = loadTableModule(['login', 'status']);
  tm.updateRows(DATA);
  assert.doesNotMatch(tbody.html, /data-col="login"/, 'скрытой колонки в строках быть не должно');
  assert.doesNotMatch(tbody.html, /data-col="status"/);
  assert.match(tbody.html, /data-col="email"/);
  assert.match(tbody.html, /data-col="id"/);
  assert.equal((tbody.html.match(/data-column="favorite"/g) || []).length, 2);
});

test('скрыт номер — ячейка «Избранное» всё равно на своём месте', () => {
  const { tm, tbody } = loadTableModule(['id']);
  const html = tm.renderRow(DATA.rows[0], DATA.columns);
  assert.doesNotMatch(html, /data-col="id"/);
  const fav = html.indexOf('data-column="favorite"');
  const login = html.indexOf('data-col="login"');
  assert.ok(fav > 0 && fav < login, 'избранное стоит там же, где стояло — перед логином');
  assert.equal(tbody.html, '');
});

test('перерисовка из последнего ответа: есть данные — да, нет или нет колонки — нет', () => {
  const { tm, tbody, context } = loadTableModule(['login']);
  assert.equal(tm.redraw(['login']), false, 'до первого ответа перерисовывать нечем');
  tm.updateRows(DATA);
  assert.doesNotMatch(tbody.html, /data-col="login"/);
  context.getHiddenColumns = () => new Set();
  assert.equal(tm.redraw(['login']), true);
  assert.match(tbody.html, /data-col="login"/, 'показанная колонка появилась без запроса на сервер');
  assert.equal(tm.redraw(['nope']), false, 'колонки нет в ответе — нужен новый запрос');
});

// ── 2–4. Строки, пришедшие с сервером, и галочки настроек ─────────────────

function cell(col, row) {
  const c = {
    col, style: {}, row, parentElement: row, dataset: { col },
    getAttribute(n) {
      if (n === 'data-plain') return this.dataset.plain ?? null;
      return n === 'data-col' ? col : null;
    },
    replaceChildren(wrap) { this.wrap = wrap; },
    remove() { const i = row.cells.indexOf(c); if (i !== -1) row.cells.splice(i, 1); },
  };
  return c;
}
function row(id, cols) {
  const r = { id, dataset: { id: String(id) }, cells: [], hasAttribute: (n) => n === 'data-id' };
  r.cells.push({ getAttribute: () => null, style: {}, remove() {} }); // галочка — без data-col
  for (const c of cols) r.cells.push(cell(c, r));
  return r;
}

function loadSettingsModule({ cols, hidden, rowsCols, redraw }) {
  const toggles = cols.map((c) => ({ checked: !hidden.includes(c), style: {}, getAttribute: (n) => (n === 'data-col' ? c : null) }));
  const ths = cols.map((c) => ({ col: c, style: {}, getAttribute: (n) => (n === 'data-col' ? c : null) }));
  const rows = [row(1, rowsCols), row(2, rowsCols), row(3, rowsCols)];
  const table = {
    tHead: { querySelectorAll: (s) => (s === 'th[data-col]' ? ths : []) },
    tBodies: [{ rows }],
  };
  const calls = { qsa: [], redraw: [], refresh: 0 };
  const document = {
    getElementById: (id) => (id === 'accountsTable' ? table : null),
    createElement: tag => ({ tag, dataset: {}, appendChild(child) { this.child = child; } }),
    querySelectorAll(sel) {
      calls.qsa.push(sel);
      if (sel === '.column-toggle') return toggles;
      if (sel === '.column-toggle:checked') return toggles.filter((t) => t.checked);
      if (/^\[data-col="/.test(sel)) {
        const c = sel.slice(11, -2);
        // старый код искал по всему документу — галочки настроек попадались тоже
        return toggles.filter((t) => t.getAttribute('data-col') === c).concat(ths.filter((t) => t.col === c));
      }
      return [];
    },
  };
  const window = {
    tableModule: { redraw: (need) => { calls.redraw.push(Array.from(need)); /* массив этого мира, иначе deepEqual не сравнит */ return redraw ? redraw(need) : false; } },
    refreshDashboardData: () => { calls.refresh++; return Promise.resolve(); },
  };
  const store = { dashboard_visible_columns: JSON.stringify(cols.filter((c) => !hidden.includes(c))) };
  const context = {
    window, document, console,
    localStorage: { getItem: (k) => (k in store ? store[k] : null), setItem: (k, v) => { store[k] = String(v); } },
    LS_KEY_COLUMNS: 'dashboard_visible_columns', LS_KEY_KNOWN_COLS: 'dashboard_known_columns', LS_KEY_HIDDEN_CARDS: 'dashboard_hidden_cards',
    logger: { error() {}, warn() {}, debug() {} },
    Promise, queueMicrotask, setTimeout,
  };
  vm.runInNewContext(fs.readFileSync(path.join(ROOT, 'assets/js/modules/columns-cards-settings.js'), 'utf8'), context);
  return { window, toggles, ths, rows, calls, store };
}

const COLS = ['id', 'login', 'email', 'cookies', 'status'];

test('первый показ создаёт редакторы только для оставшихся ячеек и не меняет значения', () => {
  const cols = ['score', 'note', 'hidden'];
  const m = loadSettingsModule({ cols, hidden: ['hidden'], rowsCols: cols });
  m.store.dashboard_known_columns = JSON.stringify(cols);
  const [, number, note, hidden] = m.rows[0].cells;
  Object.assign(number.dataset, { plain: '', fieldType: 'numeric' });
  number.textContent = '0';
  note.dataset.plain = '';
  note.textContent = '<b>текст</b> & "кавычки"';
  hidden.dataset.plain = 'empty';
  const empty = m.rows[1].cells[1];
  Object.assign(empty.dataset, { plain: 'empty', fieldType: 'numeric' });
  empty.textContent = '—';
  m.window.loadSettings();
  assert.equal(hidden.wrap, undefined);
  assert.equal(m.rows[0].cells.includes(hidden), false);
  assert.equal(number.wrap.tag, 'div');
  assert.equal(number.wrap.className, 'editable-field-wrap');
  assert.deepEqual(number.wrap.dataset, { rowId: '1', field: 'score', fieldType: 'numeric' });
  assert.equal(number.wrap.child.textContent, '0');
  assert.equal(number.wrap.child.className, 'field-value');
  assert.equal(number.wrap.child.tag, 'span');
  assert.deepEqual(number.dataset, { col: 'score' });
  assert.deepEqual(note.wrap.dataset, { rowId: '1', field: 'note' });
  assert.equal(note.wrap.child.textContent, note.textContent);
  assert.equal(empty.wrap.child.className, 'text-muted field-value');
  assert.equal(empty.wrap.child.textContent, '—');
  assert.deepEqual(empty.wrap.dataset, { rowId: '2', field: 'score', fieldType: 'numeric' });

  // Следующее окно виртуализации добавило ещё одну серверную строку.
  const oldEditor = number.wrap;
  const extra = row(8, cols);
  const dash = extra.cells[2];
  dash.dataset.plain = '';
  dash.textContent = '—';
  m.rows.push(extra);
  m.window.applySavedColumnVisibility();
  assert.equal(number.wrap, oldEditor);
  assert.equal(dash.wrap.child.className, 'field-value');
  assert.equal(dash.wrap.child.textContent, '—');
  assert.equal(dash.wrap.dataset.rowId, '8');
  assert.equal(m.calls.refresh, 0);
});

test('повреждённые настройки колонок не мешают редактировать серверные ячейки', () => {
  const cols = ['note'];
  const m = loadSettingsModule({ cols, hidden: [], rowsCols: cols });
  m.store.dashboard_visible_columns = '{';
  const note = m.rows[0].cells[1];
  note.dataset.plain = '';
  note.textContent = 'текст';
  m.window.loadSettings();
  assert.equal(note.wrap.child.textContent, 'текст');
  assert.deepEqual(note.wrap.dataset, { rowId: '1', field: 'note' });
});

test('строки, пришедшие с сервером целиком, чистятся от скрытых колонок за один проход', () => {
  const m = loadSettingsModule({ cols: COLS, hidden: ['cookies', 'status'], rowsCols: COLS });
  m.window.applySavedColumnVisibility();
  for (const r of m.rows) {
    assert.deepEqual(r.cells.map((c) => c.getAttribute('data-col')).filter(Boolean), ['id', 'login', 'email'],
      'ячеек скрытых колонок в строке не остаётся');
  }
  assert.deepEqual(m.ths.map((t) => t.style.display || ''), ['', '', '', 'none', 'none']);
  const scans = m.calls.qsa.filter((s) => s !== '.column-toggle');
  assert.deepEqual(scans, [], 'по документу не ходим по разу на колонку: ' + scans.slice(0, 3).join(' | '));
  assert.equal(m.calls.redraw.length + m.calls.refresh, 0, 'всё нужное уже нарисовано — перерисовывать нечего');
});

test('показанная колонка без ячеек: перерисовка из данных, заголовок не торчит раньше ячеек', async () => {
  let drawn = false;
  const m = loadSettingsModule({ cols: COLS, hidden: ['cookies'], rowsCols: ['id', 'login', 'email', 'status'], redraw: () => { drawn = true; return true; } });
  m.window.applySavedColumnVisibility();
  // пользователь включил три галочки подряд («Выбрать все» шлёт пачку событий)
  m.toggles[3].checked = true;
  m.window.toggleColumnVisibility('cookies', true);
  m.window.toggleColumnVisibility('cookies', true);
  m.window.toggleColumnVisibility('status', true);
  assert.equal(m.calls.redraw.length, 0, 'пачка событий — одна перерисовка, после пачки');
  await tick();
  assert.deepEqual(m.calls.redraw, [['cookies']], 'перерисовка одна и ровно на недостающую колонку');
  assert.ok(drawn);
  assert.equal(m.calls.refresh, 0, 'данные были — на сервер не ходим');
  assert.equal(m.ths[3].style.display, 'none', 'пока ячеек нет, заголовок спрятан: иначе он съехал бы над чужими ячейками');
});

test('данных нет — строки запрашиваются один раз, без бесконечного повтора', async () => {
  const m = loadSettingsModule({ cols: COLS, hidden: ['cookies'], rowsCols: ['id', 'login', 'email', 'status'] });
  m.window.applySavedColumnVisibility();
  m.toggles[3].checked = true;
  m.window.toggleColumnVisibility('cookies', true);
  await tick();
  assert.equal(m.calls.refresh, 1);
  // ответ пришёл, а колонки в нём так и нет (например, её убрали из базы)
  m.window.applySavedColumnVisibility();
  m.window.applySavedColumnVisibility();
  await tick();
  assert.equal(m.calls.refresh, 1, 'за той же колонкой повторно не ходим');
  assert.equal(m.ths[3].style.display, 'none');
});

test('галочки окна настроек не прячутся вместе с колонкой', async () => {
  const m = loadSettingsModule({ cols: COLS, hidden: [], rowsCols: COLS });
  m.toggles[1].checked = false;
  m.window.toggleColumnVisibility('login', false);
  await tick();
  assert.equal(m.toggles[1].style.display || '', '', 'галочка «login» должна остаться видимой');
  assert.equal(m.ths[1].style.display, 'none');
  for (const r of m.rows) assert.equal(r.cells.some((c) => c.getAttribute('data-col') === 'login'), false);
});

test('повторный ответ сохраняет строки и обновляет значения скрытых полей', () => {
  const { tm, tbody } = loadTableModule(['email']);
  let writes = 0;
  Object.defineProperty(tbody, 'innerHTML', { set(html) {
    writes++;
    this.rows = Array.from(html.matchAll(/<tr /g), () => ({}));
  } });
  const data = { ...DATA, rows: [...DATA.rows, { id: 9, status: 'ready' }] };
  tm.updateRows(data);
  const changed = structuredClone(data);
  changed.rows[0].email = 'other@example.org';
  assert.equal(tm.updateRows(changed), false);
  assert.equal(tm.getRowValue(7, 'email'), 'other@example.org');
  assert.equal(writes, 1);
  changed.rows[1].status = 'invalid';
  assert.equal(tm.updateRows(changed), true);
  assert.match(tbody.rows[1].outerHTML, /data-tone="danger"/);
  assert.equal(tbody.rows[0].outerHTML, undefined);
  tm.invalidateRow({ closest: () => tbody.rows[0] });
  assert.equal(tm.updateRows(changed), true);
  assert.match(tbody.rows[0].outerHTML, /data-id="7"/);
  assert.equal(writes, 1);
  tm.updateRows({ ...data, rows: [] });
  tm.updateRows(data);
  assert.equal(writes, 3);
});

test('после смены страницы сохраняются статус, кнопка открытия и ссылка на связку', () => {
  const { tm } = loadTableModule([]);
  const html = tm.renderRow({ id: 7, bundle: 7, status: null }, ['id', 'status', 'bundle']);
  assert.match(html, /data-tone="warning"/);
  assert.match(html, /Пустой статус/);
  assert.match(html, /class="btn-table-open"/);
  assert.match(html, /href="\?q=7"/);
  assert.match(html, /главный/);
});
