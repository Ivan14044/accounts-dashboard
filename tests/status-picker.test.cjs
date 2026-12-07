/**
 * Поле «статус: выбери из списка или впиши свой» (assets/js/modules/status-picker.js).
 *
 * Запуск: node --test tests/status-picker.test.cjs
 *
 * Проверяется чистая логика без браузера: как набранный текст превращается в
 * статус, который уйдёт на сервер, и что увидит человек под полем. Поведение
 * самого выпадающего списка проверяется на стенде в браузере.
 *
 * Главное, что стережёт тест, — данные. Статус, отличающийся от существующего
 * только регистром («PERECHEK_NEW» при живом «perechek_new»), не должен
 * создаваться вторым: коллация MySQL регистронезависимая, в фильтре и счётчиках
 * они склеятся, а в базе будут жить двумя написаниями.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

/**
 * Загрузить модули так же, как на странице: constants.js → status-filter.js →
 * status-picker.js. При загрузке модуль не имеет права трогать DOM.
 */
function load(withFilter) {
  const ctx = vm.createContext({ window: {}, console });
  vm.runInContext(fs.readFileSync('assets/js/modules/constants.js', 'utf8'), ctx);
  if (withFilter !== false) {
    vm.runInContext(fs.readFileSync('assets/js/modules/status-filter.js', 'utf8'), ctx);
  }
  vm.runInContext(fs.readFileSync('assets/js/modules/status-picker.js', 'utf8'), ctx);
  const api = ctx.window.DashboardStatusPicker;
  assert.ok(api, 'модуль должен объявить window.DashboardStatusPicker');
  return api.logic;
}

const EXISTING = ['perechek_new', 'Used_Chek_valid', 'pokupal_farm_7_days', 'king', 'used'];

// ── Что уйдёт на сервер ─────────────────────────────────────────────────

test('пусто и одни пробелы — статуса нет', () => {
  const l = load();
  assert.equal(l.resolve('', EXISTING).kind, 'empty');
  assert.equal(l.resolve('   ', EXISTING).kind, 'empty');
  assert.equal(l.resolve(null, EXISTING).kind, 'empty');
});

test('точное совпадение — существующий статус', () => {
  const r = load().resolve('king', EXISTING);
  assert.equal(r.kind, 'existing');
  assert.equal(r.value, 'king');
});

test('пробелы по краям срезаются, лишние пробелы внутри схлопываются', () => {
  const l = load();
  assert.equal(l.resolve('  king ', EXISTING).value, 'king');
  assert.equal(l.resolve('новый   статус', EXISTING).value, 'новый статус');
});

test('отличие только в регистре — берётся существующее написание, второй статус не создаётся', () => {
  const r = load().resolve('PERECHEK_NEW', EXISTING);
  assert.equal(r.kind, 'case');
  assert.equal(r.value, 'perechek_new');
});

test('если в базе уже живут оба написания, точное побеждает', () => {
  const r = load().resolve('PERECHEK_NEW', EXISTING.concat(['PERECHEK_NEW']));
  assert.equal(r.kind, 'existing');
  assert.equal(r.value, 'PERECHEK_NEW');
});

test('незнакомое имя — новый статус', () => {
  const r = load().resolve('invalid_15_11', EXISTING);
  assert.equal(r.kind, 'new');
  assert.equal(r.value, 'invalid_15_11');
  assert.equal(r.similar, null);
});

test('новый, но похож на существующий (пробел вместо подчёркивания) — подсказка, а не подмена', () => {
  const r = load().resolve('perechek new', EXISTING);
  assert.equal(r.kind, 'new');
  assert.equal(r.value, 'perechek new');
  assert.equal(r.similar, 'perechek_new');
});

test('кириллица, цифры, дефис, подчёркивание и пробел разрешены — как на сервере', () => {
  const r = load().resolve('Невалид-2 после_проверки', EXISTING);
  assert.equal(r.kind, 'new');
});

test('запрещённые знаки отсекаются до отправки, с понятным текстом', () => {
  const l = load();
  ['bad.status', 'a/b', 'x;DROP', 'эмодзи 🙂', 'a"b', "a'b", 'a,b'].forEach((s) => {
    const r = l.resolve(s, EXISTING);
    assert.equal(r.kind, 'invalid', s);
    assert.match(r.error, /букв|цифр/, s);
  });
});

test('длиннее 50 знаков — ошибка (в базе колонка на 50 знаков)', () => {
  const l = load();
  assert.equal(l.resolve('a'.repeat(50), EXISTING).kind, 'new');
  const r = l.resolve('я'.repeat(51), EXISTING);
  assert.equal(r.kind, 'invalid');
  assert.match(r.error, /50/);
});

test('существующий статус с «запрещённым» знаком всё равно выбирается — он уже в базе', () => {
  const r = load().resolve('old.status', EXISTING.concat(['old.status']));
  assert.equal(r.kind, 'existing');
});

// ── Список подсказок ────────────────────────────────────────────────────

test('пустой запрос — весь список как есть', () => {
  const l = load();
  assert.deepEqual(Array.from(l.suggest(EXISTING, '')), EXISTING);
});

test('совпадения: сначала точное, потом начинающиеся с запроса, потом остальные', () => {
  const l = load();
  const list = ['used_rk', 'king_used', 'used', 'reused'];
  assert.deepEqual(Array.from(l.suggest(list, 'used')), ['used', 'used_rk', 'king_used', 'reused']);
});

test('поиск понимает русскую раскладку и транслит — как фильтр статусов', () => {
  const l = load();
  assert.deepEqual(Array.from(l.suggest(EXISTING, 'зщлгзфд')), ['pokupal_farm_7_days']);
  assert.deepEqual(Array.from(l.suggest(EXISTING, 'перечек')), ['perechek_new']);
});

test('без модуля фильтра статусов поиск всё равно работает (обычное вхождение)', () => {
  const l = load(false);
  assert.deepEqual(Array.from(l.suggest(EXISTING, 'CHEK')), ['perechek_new', 'Used_Chek_valid']);
});

test('недавние идут первыми, только те, что есть в списке, без повторов', () => {
  const l = load();
  const out = l.suggest(EXISTING, '', ['king', 'gone_status', 'king', 'used']);
  assert.deepEqual(Array.from(out), ['king', 'used', 'perechek_new', 'Used_Chek_valid', 'pokupal_farm_7_days']);
});

test('недавние: запомнить применённый, новый наверх, не больше лимита', () => {
  const l = load();
  let r = [];
  for (let i = 0; i < 12; i++) r = l.remember(r, 's' + i);
  r = l.remember(r, 's5');
  assert.equal(r[0], 's5');
  assert.equal(r.length, 8);
  assert.equal(r.filter((x) => x === 's5').length, 1);
});

// ── Число аккаунтов рядом со статусом ──────────────────────────────────

test('число рядом со статусом — как в фильтре статусов: «14 319» (неразрывный пробел), нет данных — 0', () => {
  const l = load();
  const counts = { perechek_new: 14319, king: 6, '': 436 };
  assert.equal(l.countLabel(counts, 'perechek_new'), '14\u00a0319');
  assert.equal(l.countLabel(counts, 'king'), '6');
  assert.equal(l.countLabel(counts, 'нет_такого'), '0');
  assert.equal(l.countLabel(null, 'king'), '0');
  assert.equal(l.countLabel({ king: 'мусор' }, 'king'), '0');
});

test('свежие числа после обновления таблицы добавляют статусы, которых не было в списке', () => {
  const l = load();
  const out = l.mergeStatuses(['king', 'used'], { king: 3, used: 0, invalid_15_11: 252, '': 10 });
  assert.deepEqual(Array.from(out), ['invalid_15_11', 'king', 'used']);
});

test('статус с нулём не выкидывается из списка: в него всё ещё можно переносить', () => {
  const l = load();
  assert.deepEqual(Array.from(l.mergeStatuses(['king', 'used'], { king: 5 })), ['king', 'used']);
});

// ── Запись недавних ─────────────────────────────────────────────────────

test('без scope ключ недавних прежний, со scope — свой', () => {
  const { storageKey } = load(false);
  // Прежний ключ не менять: в нём недавние статусы невалидных, накопленные до 06.12.2026
  assert.equal(storageKey('accounts'), 'dashboard_status_applied_v1:accounts');
  assert.equal(storageKey('accounts', ''), 'dashboard_status_applied_v1:accounts');
  assert.equal(storageKey('accounts_2'), 'dashboard_status_applied_v1:accounts_2');
  assert.equal(storageKey('', ''), 'dashboard_status_applied_v1:accounts', 'без таблицы — основная');
  // Валидные помнят своё отдельно: иначе в поле валидных подставлялся бы статус невалидных
  assert.equal(storageKey('accounts', 'valid'), 'dashboard_status_applied_v1:accounts:valid');
  assert.notEqual(storageKey('accounts', 'valid'), storageKey('accounts'));
});

// ── Папки статусов (с 06.12.2026) ───────────────────────────────────────
// Длинный список (на проде ~100 статусов) разбит теми же папками, что в
// колонке слева: при пустом поле — заголовок на папку, при поиске — подпись
// папки рядом со статусом. Папки берутся из status-folders.js; без него
// список прежний.

function loadWithFolders() {
  const ctx = vm.createContext({ window: {}, console });
  vm.runInContext(fs.readFileSync('assets/js/modules/constants.js', 'utf8'), ctx);
  vm.runInContext(fs.readFileSync('assets/js/modules/status-filter.js', 'utf8'), ctx);
  vm.runInContext(fs.readFileSync('assets/js/modules/status-folders.js', 'utf8'), ctx);
  vm.runInContext(fs.readFileSync('assets/js/modules/status-picker.js', 'utf8'), ctx);
  return ctx.window.DashboardStatusPicker.logic;
}
const plainJson = (v) => JSON.parse(JSON.stringify(v));
const FOLDERS = [
  { id: 'farm', name: 'Фермы', statuses: ['farm_2', 'farm_1'] },
  { id: 'king', name: 'Кинги', statuses: ['king'] },
  { id: 'empty', name: 'Пустая', statuses: [] },
];
const NAMES = ['ban', 'farm_1', 'farm_2', 'king', 'used'];

test('папки: пустое поле — заголовок на папку по порядку владельца, остальное «Без папки»', () => {
  const l = loadWithFolders();
  assert.deepEqual(plainJson(l.sections(NAMES, [], '', FOLDERS)), [
    { title: 'Фермы', values: ['farm_1', 'farm_2'] },
    { title: 'Кинги', values: ['king'] },
    { title: 'Без папки', values: ['ban', 'used'] },
  ]);
});

test('папки: недавние остаются наверху, а не прячутся по папкам', () => {
  const l = loadWithFolders();
  const names = l.suggest(NAMES, '', ['king', 'used']);
  assert.deepEqual(plainJson(l.sections(names, ['king', 'used'], '', FOLDERS)), [
    { title: 'Недавние', values: ['king', 'used'] },
    { title: 'Фермы', values: ['farm_1', 'farm_2'] },
    { title: 'Без папки', values: ['ban'] },
  ]);
});

test('папок нет — список прежний: без заголовков или «Недавние» + «Все статусы»', () => {
  const l = loadWithFolders();
  assert.deepEqual(plainJson(l.sections(NAMES, [], '', [])), [{ title: null, values: NAMES }]);
  const names = l.suggest(NAMES, '', ['used']);
  assert.deepEqual(plainJson(l.sections(names, ['used'], '', [])), [
    { title: 'Недавние', values: ['used'] },
    { title: 'Все статусы', values: ['ban', 'farm_1', 'farm_2', 'king'] },
  ]);
  // папки есть, но ни одного статуса списка в них нет — тоже без папок
  assert.deepEqual(plainJson(l.sections(['ban', 'used'], [], '', FOLDERS)), [{ title: null, values: ['ban', 'used'] }]);
});

test('папки: при поиске порядок совпадений не ломается, заголовков нет', () => {
  const l = loadWithFolders();
  const names = l.suggest(NAMES, 'farm', []);
  assert.deepEqual(plainJson(l.sections(names, [], 'farm', FOLDERS)), [{ title: null, values: plainJson(names) }]);
});

test('папки: подпись папки у статуса при поиске', () => {
  const l = loadWithFolders();
  assert.equal(l.folderName('farm_2', FOLDERS), 'Фермы');
  assert.equal(l.folderName('ban', FOLDERS), '');
  assert.equal(l.folderName('farm_2', []), '');
});

test('папки: без модуля папок раскладка прежняя и ничего не падает', () => {
  const l = load();
  assert.deepEqual(plainJson(l.sections(NAMES, [], '', FOLDERS)), [{ title: null, values: NAMES }]);
  assert.equal(l.folderName('farm_2', FOLDERS), '');
  assert.deepEqual(plainJson(l.selectPlan(NAMES, FOLDERS)), [{ label: null, values: NAMES }]);
});

test('папки: обычный выпадающий список — группы <optgroup> в порядке папок, остальное «Без папки»', () => {
  const l = loadWithFolders();
  assert.deepEqual(plainJson(l.selectPlan(NAMES, FOLDERS)), [
    { label: 'Фермы', values: ['farm_1', 'farm_2'] },
    { label: 'Кинги', values: ['king'] },
    { label: 'Без папки', values: ['ban', 'used'] },
  ]);
  assert.deepEqual(plainJson(l.selectPlan(NAMES, [])), [{ label: null, values: NAMES }]);
  assert.deepEqual(plainJson(l.selectPlan([], FOLDERS)), []);
});

// ── Одно поле статуса во всех окнах (с 07.12.2026) ──────────────────────
// Окна «Изменить статус» и «Массовый перенос» перешли с пары «список + новый
// статус» на это же поле. Данные для поля лежат в атрибутах data-* у самого
// поля (их пишет сервер); открытое поле показывает ВЕСЬ список, а не одно
// совпадение с тем, что уже стоит в поле.

test('данные поля из атрибутов: список и числа, мусор не роняет поле', () => {
  const { readData } = load(false);
  const fake = (attrs) => ({ getAttribute: (k) => (k in attrs ? attrs[k] : null) });
  assert.deepEqual(plainJson(readData(fake({
    'data-statuses': '["ban","king","",7]',
    'data-status-counts': '{"ban":3,"king":0}'
  }))), { statuses: ['ban', 'king'], counts: { ban: 3, king: 0 } }, 'пустое и не-строки выкидываются');
  assert.deepEqual(plainJson(readData(fake({ 'data-statuses': '{не json', 'data-status-counts': '[1,2]' }))),
    { statuses: [], counts: null }, 'битый список — пусто, массив вместо чисел — без чисел');
  assert.deepEqual(plainJson(readData(fake({ 'data-statuses': '{"a":1}', 'data-status-counts': 'null' }))),
    { statuses: [], counts: null });
  assert.deepEqual(plainJson(readData(fake({}))), { statuses: [], counts: null }, 'атрибутов нет');
  assert.deepEqual(plainJson(readData(null)), { statuses: [], counts: null }, 'поля нет');
});

test('открытое поле показывает весь список, отбор — только по набранному', () => {
  const { viewQuery } = load(false);
  assert.equal(viewQuery(false, 'avtoreg_app'), '', 'поле открыли со статусом внутри — весь список');
  assert.equal(viewQuery(true, '  avto  reg '), 'avto reg', 'начали печатать — отбор по набранному');
  assert.equal(viewQuery(true, ''), '');
  assert.equal(viewQuery(false, null), '');
});

// ── Живое поле: когда раскрывается список (07.12.2026) ──────────────────
//
// Жалоба владельца: нажал «Изменить статус» — окно открылось, и список
// статусов сразу раскрылся сам, закрыв половину окна. Окно ставит курсор в
// поле (чтобы можно было сразу печатать), а поле раскрывало список на
// любое попадание курсора. Теперь список раскрывается, когда человек сам
// этого хочет: щелчок по полю, набор текста, стрелка вниз.

/** Минимальная поддельная страница: ровно то, что трогает attach(). */
function fakePage() {
  const listeners = {};
  function node(tag) {
    const own = {};
    const classes = new Set();
    const n = {
      tagName: String(tag).toUpperCase(), children: [], parentNode: null, hidden: false, value: '',
      style: {}, attrs: {}, _text: '',
      get textContent() { return this._text + this.children.map((c) => c.textContent).join(''); },
      set textContent(v) { this._text = String(v); this.children = []; },
      get className() { return Array.from(classes).join(' '); },
      set className(v) { classes.clear(); String(v).split(/\s+/).filter(Boolean).forEach((c) => classes.add(c)); },
      classList: {
        add: (...c) => c.forEach((x) => classes.add(x)),
        remove: (...c) => c.forEach((x) => classes.delete(x)),
        contains: (c) => classes.has(c),
        toggle: (c, on) => { const w = on === undefined ? !classes.has(c) : !!on; if (w) classes.add(c); else classes.delete(c); return w; }
      },
      setAttribute(k, v) { this.attrs[k] = String(v); },
      removeAttribute(k) { delete this.attrs[k]; },
      getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; },
      appendChild(c) { if (c.parentNode) c.parentNode.children = c.parentNode.children.filter((x) => x !== c); c.parentNode = this; this.children.push(c); return c; },
      insertBefore(c, ref) { c.parentNode = this; const i = this.children.indexOf(ref); this.children.splice(i < 0 ? this.children.length : i, 0, c); return c; },
      querySelectorAll(sel) {
        const out = [];
        const walk = (x) => x.children.forEach((c) => { if (sel === '[role="option"]' && c.attrs.role === 'option') out.push(c); walk(c); });
        walk(this);
        return out;
      },
      addEventListener(ev, fn) { (own[ev] = own[ev] || []).push(fn); },
      removeEventListener() {},
      fire(ev, extra) { (own[ev] || []).forEach((fn) => fn(Object.assign({ preventDefault() {}, stopPropagation() {}, target: n }, extra || {}))); },
      getBoundingClientRect: () => ({ top: 100, bottom: 130, left: 10, right: 330, width: 320, height: 30 }),
      scrollIntoView() {},
      focus() { n.fire('focus'); }
    };
    return n;
  }
  const body = node('body');
  const document = {
    body,
    documentElement: { clientHeight: 900, clientWidth: 1440 },
    createElement: node,
    createTextNode: (t) => { const x = node('#text'); x._text = String(t); return x; },
    addEventListener(ev, fn) { (listeners[ev] = listeners[ev] || []).push(fn); },
    removeEventListener() {},
    querySelectorAll: () => []
  };
  const window = {
    innerHeight: 900, innerWidth: 1440,
    addEventListener() {}, removeEventListener() {},
    localStorage: { getItem: () => null, setItem() {} }
  };
  return { document, window, node, body };
}

function attachLive(o) {
  o = o || {};
  const page = fakePage();
  const ctx = vm.createContext({ window: page.window, document: page.document, console });
  vm.runInContext(fs.readFileSync('assets/js/modules/constants.js', 'utf8'), ctx);
  vm.runInContext(fs.readFileSync('assets/js/modules/status-filter.js', 'utf8'), ctx);
  vm.runInContext(fs.readFileSync('assets/js/modules/status-picker.js', 'utf8'), ctx);
  const holder = page.node('div');
  page.body.appendChild(holder);
  const input = page.node('input');
  holder.appendChild(input);
  const hint = page.node('div');
  input.value = 'value' in o ? o.value : 'king';
  const api = ctx.window.DashboardStatusPicker.attach(input, { statuses: EXISTING, hint, counts: o.counts });
  const list = page.body.children.find((c) => c.attrs.role === 'listbox');
  assert.ok(api && list, 'поле поставлено, список лежит в <body>');
  return { input, list, api, hint };
}

test('курсор в поле (окно само поставило) — список НЕ раскрывается', () => {
  const { input, list } = attachLive();
  input.fire('focus');
  assert.equal(list.hidden, true, 'список раскрылся сам — закрыл бы окно «Изменить статус»');
  assert.equal(input.getAttribute('aria-expanded'), 'false');
});

test('щелчок по полю, набор и стрелка вниз — раскрывают список', () => {
  let f = attachLive();
  f.input.fire('focus');
  f.input.fire('click');
  assert.equal(f.list.hidden, false, 'щелчок по полю — список открыт');
  assert.equal(f.input.getAttribute('aria-expanded'), 'true');

  f = attachLive();
  f.input.fire('focus');
  f.input.value = 'ki';
  f.input.fire('input');
  assert.equal(f.list.hidden, false, 'начали печатать — список открыт');

  f = attachLive();
  f.input.fire('focus');
  f.input.fire('keydown', { key: 'ArrowDown' });
  assert.equal(f.list.hidden, false, 'стрелка вниз — список открыт');
});

// ── Подсказка под полем (08.12.2026) ────────────────────────────────────
//
// Владелец попросил убрать строку «Статус уже есть — в нём сейчас 11 266
// аккаунтов»: выбрал существующий статус — под полем пусто. Число и так
// стоит рядом со статусом в списке. Остальные подсказки остаются: они
// предупреждают о том, чего человек не ждёт (новый статус появится, регистр
// будет другим, имя не подходит).

test('выбран существующий статус — под полем ничего не пишется', () => {
  const f = attachLive({ counts: { king: 11266, used: 3 } });
  assert.equal(f.hint.textContent, '', 'при открытии со статусом в поле');
  f.api.set('used');
  assert.equal(f.hint.textContent, '', 'выбрали другой существующий');
  f.api.setCounts({ king: 11300, used: 0 });
  assert.equal(f.hint.textContent, '', 'свежие числа после обновления таблицы не возвращают строку');
  const bare = attachLive({ counts: null });
  assert.equal(bare.hint.textContent, '', 'и без чисел — без «уже есть в базе»');
});

test('остальные подсказки под полем на месте: пусто, регистр, новый, ошибка', () => {
  const f = attachLive({ value: '', counts: { king: 1 } });
  assert.match(f.hint.textContent, /Выберите из списка или впишите новый статус/);
  f.api.set('PERECHEK_NEW');
  assert.match(f.hint.textContent, /будет записан как «perechek_new»/);
  f.api.set('invalid_08_12');
  assert.match(f.hint.textContent, /Новый статус — появится при переносе/);
  f.api.set('плохо<имя>');
  assert.equal(f.input.classList.contains('is-invalid'), true);
  assert.notEqual(f.hint.textContent, '');
});
