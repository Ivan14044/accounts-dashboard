/**
 * Боковая колонка главной (assets/js/modules/sidebar.js) — чистая логика:
 * полоски величины, что подсветить по адресу, как пишется «+12 / −3».
 *
 * Запуск: node --test tests/sidebar.test.cjs
 *
 * Зачем: полоски после обновления пересчитывает JS, а при загрузке рисует
 * сервер (SidebarModel::statusRows). Правила разойдутся — после первого же
 * обновления таблицы полоски перепрыгнут. Ожидаемые числа здесь те же, что в
 * tests/test_sidebar_model.php.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function logic() {
  const ctx = vm.createContext({ window: {}, console });
  vm.runInContext(fs.readFileSync('assets/js/modules/sidebar.js', 'utf8'), ctx);
  const api = ctx.window.DashboardSidebar;
  assert.ok(api && api.logic, 'модуль должен отдавать window.DashboardSidebar.logic');
  assert.equal(typeof api.init, 'function');
  assert.equal(typeof api.update, 'function');
  return api.logic;
}

const plain = (o) => JSON.parse(JSON.stringify(o));

test('поиск временно раскрывает папки, синхронизирует стрелку и не меняет сохранённый выбор', () => {
  function element(attrs = {}) {
    return {
      getAttribute: k => attrs[k] ?? null,
      hasAttribute: k => k in attrs,
      setAttribute(k, v) { attrs[k] = String(v); },
      removeAttribute(k) { delete attrs[k]; },
      classList: { contains: () => false, toggle() {} },
      addEventListener() {}
    };
  }
  function folder(name, open, statuses) {
    const button = element({ 'aria-expanded': String(open) });
    const rows = statuses.map(s => element({ 'data-status': s }));
    const body = { hidden: !open, querySelectorAll: () => rows };
    const nodes = { '.sb-fold': button, '.sb-fold-body': body, '.sb-fold .sb-name': { textContent: name } };
    return {
      ...element({ 'data-folder': name }),
      querySelector: s => nodes[s], querySelectorAll: () => rows,
      check(expanded) {
        assert.equal(button.getAttribute('aria-expanded'), String(expanded));
        assert.equal(body.hidden, !expanded);
      }
    };
  }
  const group = folder('work', false, ['Новые', 'Готовые']);
  const empty = folder('archive', true, []);
  const root = element();
  root.querySelectorAll = s => s === '#sbStatuses .sb-folder' ? [group, empty] : [];
  const field = { addEventListener(event, fn) { this[event] = fn; } };
  const ids = { macSidebar: root, sbSearch: field, sbNothing: {} };
  const document = { documentElement: element(), getElementById: id => ids[id], addEventListener() {} };
  const window = { location: { search: '' }, addEventListener() {} };
  vm.runInNewContext(fs.readFileSync('assets/js/modules/sidebar.js', 'utf8'), { window, document, URLSearchParams });
  window.DashboardSidebar.init();
  const search = value => field.input({ target: { value } });
  search('нов');
  search('новые');
  group.check(true);
  assert.equal(empty.hidden, true);
  window.DashboardSidebar.setFolderOpen('archive', false);
  assert.equal(document.cookie, undefined, 'скрытая папка тоже не должна менять cookie');
  search('archive');
  empty.check(true);
  assert.equal(ids.sbNothing.hidden, true, 'имя пустой папки тоже считается совпадением');
  search('несуществующий');
  assert.equal(ids.sbNothing.hidden, false);
  search('');
  group.check(false);
  empty.check(true);
});

test('поиск, навигация и обновление меняют только затронутые строки колонки', () => {
  const writes = [];
  function element(attrs = {}) {
    const classes = new Set();
    return {
      getAttribute: k => attrs[k] ?? null,
      hasAttribute: k => k in attrs,
      setAttribute(k, v) { writes.push(k); attrs[k] = String(v); },
      removeAttribute(k) { if (k in attrs) writes.push(k); delete attrs[k]; },
      get hidden() { return 'hidden' in attrs; },
      set hidden(v) { writes.push('hidden'); if (v) attrs.hidden = ''; else delete attrs.hidden; },
      get tabIndex() { return Number(attrs.tabindex ?? 0); },
      set tabIndex(v) { this.setAttribute('tabindex', v); },
      classList: {
        contains: k => classes.has(k),
        toggle(k, v) { if (v) classes.add(k); else classes.delete(k); }
      },
      focus() { document.activeElement = this; },
      addEventListener(k, fn) { this[k] = fn; }
    };
  }
  function tracked(key, value) {
    return {
      get [key]() { return value; },
      set [key](v) { writes.push(key); value = v; }
    };
  }
  const root = element(), list = element(), field = element();
  const rows = ['Готов', 'Новый', 'Новые'].map(name => element({ 'data-status': name }));
  const buttons = rows.map(row => {
    const button = element({ 'data-status': row.getAttribute('data-status') });
    const nodes = { '.sb-mark': element(), '.sb-mag i': { style: tracked('transform', '') } };
    button.querySelector = s => nodes[s];
    button.parentElement = row;
    row.closest = () => row.hidden ? row : null;
    return button;
  });
  const ids = { macSidebar: root, sbSearch: field, sbStatuses: list, sbNothing: element(), sbTotal: tracked('textContent', '0') };
  const document = { documentElement: element(), getElementById: id => ids[id], addEventListener() {} };
  const window = { location: { search: '' }, addEventListener(k, fn) { this[k] = fn; } };
  root.querySelectorAll = s => ({ '.sb-status': buttons, '#sbStatuses > .sb-row': rows })[s] || [];
  list.querySelectorAll = () => buttons;
  list.contains = x => rows.includes(x) || buttons.includes(x);
  vm.runInNewContext(fs.readFileSync('assets/js/modules/sidebar.js', 'utf8'), { window, document, URLSearchParams });
  const sidebar = window.DashboardSidebar;
  const update = () => sidebar.update({ Готов: 5, Новый: 2, Новые: 1 }, 8);
  const search = value => field.input({ target: { value } });
  const stops = () => buttons.filter(b => b.tabIndex === 0);
  sidebar.init();
  update();
  assert.equal(ids.sbTotal.textContent, '8');
  assert.equal(buttons[1].querySelector('.sb-mag i').style.transform, 'scaleX(0.4)');
  assert.deepEqual(stops(), [buttons[0]]);
  writes.length = 0;
  update();
  window.popstate();
  assert.deepEqual(writes, [], 'те же числа и выбор не должны переписывать атрибуты и текст');
  search('но');
  assert.deepEqual(stops(), [buttons[1]]);
  writes.length = 0;
  search('нов');
  assert.deepEqual(writes, [], 'при тех же совпадениях не переписываем hidden и tabindex');
  buttons[1].focus();
  const press = key => list.keydown({ key, currentTarget: list, preventDefault() {} });
  press('ArrowDown');
  assert.deepEqual(writes, ['tabindex', 'tabindex']);
  assert.equal(document.activeElement, buttons[2]);
  press('ArrowDown');
  assert.equal(writes.length, 2, 'у края списка стрелка не меняет DOM');
  press('Home');
  assert.equal(document.activeElement, buttons[1], 'пропускаем скрытую поиском первую строку');
  press('End');
  assert.equal(document.activeElement, buttons[2]);
  window.location.search = '?status[]=Новый';
  window.popstate();
  assert.deepEqual(stops(), [buttons[2]], 'фокус важнее подсветки');
  assert.equal(buttons[1].getAttribute('aria-current'), 'true');
  assert.equal(buttons[1].querySelector('.sb-mark').getAttribute('title'), 'Убрать из выбранных');
  field.focus();
  search('');
  assert.deepEqual(stops(), [buttons[1]], 'при выходе из списка Tab снова ведёт к выбранному');
  search('нет такого');
  assert.deepEqual(stops(), []);
  assert.equal(ids.sbNothing.hidden, false);
  search('');
  assert.deepEqual(stops(), [buttons[1]]);
});

test('полоски: как на сервере — от самого большого, не меньше 0.02, ноль — ноль', () => {
  const l = logic();
  const s = plain(l.shares({ sold: 1585, active: 101, '': 7, Ban: 0, archived: 12, 1: 3 }));
  assert.equal(s.sold, 1);
  assert.equal(s.active, Math.round((101 / 1585) * 1000) / 1000);
  assert.equal(s['1'], 0.02);
  assert.equal(s.Ban, 0);
  assert.ok(!('' in s), 'пустой статус — отдельная строка без полоски');
});

test('полоски: пустой ответ и мусор не роняют пересчёт', () => {
  const l = logic();
  assert.deepEqual(plain(l.shares({})), {});
  assert.deepEqual(plain(l.shares(null)), {});
  assert.deepEqual(plain(l.shares({ a: 'x', b: -5 })), { a: 0, b: 0 });
  assert.deepEqual(plain(l.shares({ '': 9 })), {}, 'самый большой считается без пустого статуса');
});

test('подсветка: без фильтра — «Аккаунты», с фильтром — выбранные', () => {
  const l = logic();
  assert.deepEqual(plain(l.activeFrom([], false)), { all: true, selected: {} });
  assert.deepEqual(plain(l.activeFrom(['sold'], false)), { all: false, selected: { sold: true } });
  assert.deepEqual(plain(l.activeFrom(['sold', 'ban'], true)), { all: false, selected: { sold: true, ban: true, '': true } });
  assert.deepEqual(plain(l.activeFrom([], true)), { all: false, selected: { '': true } }, '«Без статуса» — тоже фильтр');
  assert.deepEqual(plain(l.activeFrom(null, false)), { all: true, selected: {} });
});

test('значок: знак и разряды как на карточках', () => {
  const l = logic();
  assert.equal(l.formatDelta(12), '+12');
  assert.equal(l.formatDelta(-3), '−3', 'настоящий минус, не дефис');
  assert.equal(l.formatDelta(1234567), '+1\u00a0234\u00a0567', 'разряды — неразрывным пробелом, как toLocaleString(\'ru-RU\') на карточках');
  assert.equal(l.formatCount(147137), '147\u00a0137', 'число в строке — так же, как на карточке «Всего»');
  assert.equal(l.formatCount(-5), '0');
  assert.equal(l.formatCount('x'), '0');
});

// Ожидаемые значения те же, что в tests/test_sidebar_model.php (viewTitle) —
// сервер рисует заголовок при загрузке, JS переписывает его после обновления.
const VIEW_CASES = [
  [[], false, { a: 5, '': 2 }, 7, 'Все аккаунты', 7],
  [['ban'], false, { ban: 122, sold: 1585 }, 4198, 'ban', 122],
  [['ban', 'sold'], false, { ban: 122, sold: 1585 }, 4198, 'ban, sold', 1707],
  [['a', 'b', 'c', 'd'], false, { a: 1, b: 2, c: 3, d: 4 }, 99, 'a, b и ещё 2', 10],
  [[], true, { '': 7, ban: 3 }, 10, 'Без статуса', 7],
  [['ban'], true, { ban: 3, '': 7 }, 10, 'ban, Без статуса', 10],
  [['ban', 'ban'], false, { ban: 3 }, 10, 'ban', 3],
  [['нет_такого'], false, {}, 10, 'нет_такого', 0],
  [['1'], false, { 1: 4 }, 10, '1', 4],
];

test('заголовок «где я»: имя статуса и число в нём, как на сервере', () => {
  const l = logic();
  for (const [st, empty, by, total, title, count] of VIEW_CASES) {
    assert.deepEqual(plain(l.viewTitle(st, empty, by, total)), { title, count }, JSON.stringify([st, empty]));
  }
});

test('заголовок: мусор не роняет', () => {
  const l = logic();
  assert.deepEqual(plain(l.viewTitle(null, false, null, undefined)), { title: 'Все аккаунты', count: 0 });
  assert.deepEqual(plain(l.viewTitle(['ban'], false, { ban: 'x' }, 5)), { title: 'ban', count: 0 });
  assert.deepEqual(plain(l.viewTitle([], false, { a: 2, b: 3 }, null)), { title: 'Все аккаунты', count: 5 },
    'нет общего числа — сумма по статусам');
});

test('подпись под заголовком: «1 аккаунт / 2 аккаунта / 5 аккаунтов»', () => {
  const l = logic();
  const nb = '\u00a0';
  const cases = [[0, '0 аккаунтов'], [1, '1 аккаунт'], [2, '2 аккаунта'], [4, '4 аккаунта'], [5, '5 аккаунтов'],
    [11, '11 аккаунтов'], [14, '14 аккаунтов'], [21, '21 аккаунт'], [22, '22 аккаунта'], [111, '111 аккаунтов'],
    [1585, '1' + nb + '585 аккаунтов'], [1001, '1' + nb + '001 аккаунт']];
  for (const [n, want] of cases) assert.equal(l.countCaption(n), want, String(n));
});

test('модуль не пишет в разметку строками (имена статусов — из базы)', () => {
  const code = fs.readFileSync('assets/js/modules/sidebar.js', 'utf8');
  assert.ok(!/innerHTML|insertAdjacentHTML|outerHTML\s*=/.test(code));
});

// ── Избранное и корзина (с 05.12.2026) ───────────────────────────────────
// Там нет таблицы, которую колонка могла бы отфильтровать на месте: щелчок по
// статусу ведёт на главную с этим статусом. Адрес строится от ссылки
// «Аккаунты» в самой колонке — в ней уже есть выбранная таблица.

test('со страниц избранного и корзины статус открывает главную с этим статусом', () => {
  const l = logic();
  assert.equal(typeof l.homeHref, 'function', 'нужен logic.homeHref');
  assert.equal(l.homeHref('index.php', 'sold'), 'index.php?status%5B%5D=sold');
  assert.equal(l.homeHref('index.php?table=accounts_2', 'sold'), 'index.php?table=accounts_2&status%5B%5D=sold',
    'таблица сохраняется');
  assert.equal(l.homeHref('index.php', ''), 'index.php?empty_status=1', 'пустой статус — «Без статуса»');
  assert.equal(l.homeHref('index.php', 'Активен в работе'),
    'index.php?status%5B%5D=%D0%90%D0%BA%D1%82%D0%B8%D0%B2%D0%B5%D0%BD%20%D0%B2%20%D1%80%D0%B0%D0%B1%D0%BE%D1%82%D0%B5');
  assert.equal(l.homeHref('index.php', 'a&b=c#d'), 'index.php?status%5B%5D=a%26b%3Dc%23d', 'имя статуса не ломает адрес');
});

test('адрес главной: старый фильтр по статусу и номер страницы не тянутся, мусор не роняет', () => {
  const l = logic();
  assert.equal(l.homeHref('index.php?table=t&status%5B%5D=old&empty_status=1&page=3', 'new'),
    'index.php?table=t&status%5B%5D=new');
  assert.equal(l.homeHref('index.php?table=t#x', 'new'), 'index.php?table=t&status%5B%5D=new');
  assert.equal(l.homeHref(null, 'x'), 'index.php?status%5B%5D=x');
  assert.equal(l.homeHref('', 'x'), 'index.php?status%5B%5D=x');
  assert.equal(l.homeHref('index.php?table=t&status%5B%5D=old', ['a', '', 'b c']),
    'index.php?table=t&status%5B%5D=a&status%5B%5D=b%20c', 'папка — все её статусы, пустой пропускается');
  assert.equal(l.homeHref('index.php?%E0%A4%A=1', 'x'), 'index.php?%E0%A4%A=1&status%5B%5D=x', 'битая кодировка в адресе');
});

// ── Повторный щелчок снимает выбор (с 06.12.2026) ─────────────────────────
// Владелец: «если я ещё раз нажму на этот статус, то чтобы этот статус
// убрался». Раньше второй щелчок по выбранному статусу ничего не делал, а
// вернуться ко всем можно было только через «Аккаунты» наверху колонки —
// при ~180 статусах она уезжает за край. Снимаем выбор, только если выбрано
// РОВНО то, что щелчок и так выбрал бы: статус, выбранный в списке «Статус»
// вместе с другими, по щелчку остаётся единственным, как раньше.

test('повторный щелчок по единственному выбранному статусу снимает выбор', () => {
  const l = logic();
  assert.equal(typeof l.clickIntent, 'function', 'нужен logic.clickIntent');
  const sel = (statuses, empty) => l.activeFrom(statuses, !!empty).selected;
  assert.equal(l.clickIntent(sel([]), ['sold'], 1), 'select', 'ничего не выбрано — выбрать');
  assert.equal(l.clickIntent(sel(['ban']), ['sold'], 1), 'select', 'выбран другой — перейти на этот');
  assert.equal(l.clickIntent(sel(['sold']), ['sold'], 1), 'clear', 'выбран только он — снять');
  assert.equal(l.clickIntent(sel(['sold']), ['sold'], 0), 'clear', 'Enter/пробел (detail 0) — так же');
  assert.equal(l.clickIntent(sel([], true), [''], 1), 'clear', '«Без статуса» — так же');
  assert.equal(l.clickIntent(sel(['sold'], true), ['sold'], 1), 'select',
    'выбран он и «Без статуса» — оставить только его, а не снимать всё');
});

test('статус, выбранный в списке «Статус» вместе с другими, по щелчку остаётся единственным', () => {
  const l = logic();
  const sel = l.activeFrom(['sold', 'ban', 'used'], false).selected;
  assert.equal(l.clickIntent(sel, ['sold'], 1), 'select');
});

test('папка: щелчок по папке, выбранной целиком, снимает выбор; иначе выбирает её', () => {
  const l = logic();
  const sel = (statuses) => l.activeFrom(statuses, false).selected;
  assert.equal(l.clickIntent(sel([]), ['a', 'b'], 1), 'select');
  assert.equal(l.clickIntent(sel(['b', 'a']), ['a', 'b'], 1), 'clear', 'порядок не важен');
  assert.equal(l.clickIntent(sel(['a']), ['a', 'b'], 1), 'select', 'выбран один статус папки — выбрать всю');
  assert.equal(l.clickIntent(sel(['a', 'b', 'c']), ['a', 'b'], 1), 'select', 'выбрано больше папки — выбрать только её');
  assert.equal(l.clickIntent(sel(['a']), ['a', 'b'], 1, true), 'clear',
    'папка подсвечена как выбранная целиком (опустевший статус не в счёт) — снять');
  assert.equal(l.clickIntent(sel(['a']), ['a', 'a'], 1), 'clear', 'повторы в списке не мешают');
});

test('двойной щелчок не сбрасывает только что сделанный выбор', () => {
  const l = logic();
  const sel = l.activeFrom(['sold'], false).selected;
  // Первый щелчок двойного выбрал статус, второй (detail 2) пришёл, когда он уже выбран
  assert.equal(l.clickIntent(sel, ['sold'], 2), 'none');
  assert.equal(l.clickIntent(sel, ['sold'], 3), 'none', 'тройной — тоже');
  // Двойной по уже выбранному: первый снял, второй снова выбирает — итог «выбран»
  assert.equal(l.clickIntent(l.activeFrom([], false).selected, ['sold'], 2), 'select');
});

test('мусор не роняет: пустая цель — выбрать (как раньше), без выбора — выбрать', () => {
  const l = logic();
  assert.equal(l.clickIntent({}, [], 1), 'select');
  assert.equal(l.clickIntent(null, ['sold'], 1), 'select');
  assert.equal(l.clickIntent({ sold: true }, null, 1), 'select');
  assert.equal(l.clickIntent({ sold: true }, ['sold'], undefined), 'clear');
});

test('щелчок по строке и по папке идёт через clickIntent, снятие — как «Аккаунты»', () => {
  const code = fs.readFileSync('assets/js/modules/sidebar.js', 'utf8');
  const body = (name) => {
    const at = code.indexOf('function ' + name + '(');
    assert.ok(at !== -1, 'нет функции ' + name);
    return code.slice(at, code.indexOf('\n  }\n', at));
  };
  assert.match(body('onStatusClick'), /clickIntent\(/, 'строка статуса решает через clickIntent');
  assert.match(body('onFolderClick'), /clickIntent\(/, 'папка решает через clickIntent');
  assert.match(body('clearFromSidebar'), /clearStatuses\(\)/, 'снятие — тем же clearStatuses, что «Аккаунты»');
  assert.match(code, /onStatusClick\(st,\s*e\.detail\)/, 'в щелчок передаётся detail (двойной щелчок)');
  assert.match(code, /onFolderClick\(fold, .*, e\.detail\)/, 'в папку передаётся detail');
});

// ── Выбор нескольких статусов (с 07.12.2026) ──────────────────────────────
// Владелец: «чтобы я в боковой панели мог выбирать сразу несколько
// статусов… максимально просто и понятно». Щелчок по названию — как
// раньше «только этот»; кружок слева от названия (и Cmd/Ctrl-щелчок по
// строке) добавляет статус к выбранным или убирает его. Так же устроен
// список «Статус» в фильтрах: галочка слева добавляет, название — «только
// этот» (решение владельца 22.09.2026).

test('кружок: добавляет статус к выбранным и убирает, остальной выбор не трогает', () => {
  const l = logic();
  assert.equal(typeof l.pickToggle, 'function', 'нужен logic.pickToggle');
  const sel = (s, e) => l.activeFrom(s, !!e).selected;
  assert.deepEqual(plain(l.pickToggle(sel([]), ['sold'])), { statuses: ['sold'], empty: false }, 'ничего не выбрано — выбрать его');
  assert.deepEqual(plain(l.pickToggle(sel(['ban']), ['sold'])), { statuses: ['ban', 'sold'], empty: false }, 'добавить к выбранному');
  assert.deepEqual(plain(l.pickToggle(sel(['ban', 'sold']), ['sold'])), { statuses: ['ban'], empty: false }, 'убрать из выбранных');
  assert.deepEqual(plain(l.pickToggle(sel(['sold']), ['sold'])), { statuses: [], empty: false }, 'убрали последний — все аккаунты');
  assert.deepEqual(plain(l.pickToggle(sel(['sold']), [''])), { statuses: ['sold'], empty: true }, '«Без статуса» добавляется к другим');
  assert.deepEqual(plain(l.pickToggle(sel(['sold'], true), [''])), { statuses: ['sold'], empty: false }, 'и убирается');
});

test('Cmd/Ctrl-щелчок по папке: добавить её статусы; выбрана вся — убрать их', () => {
  const l = logic();
  const sel = (s) => l.activeFrom(s, false).selected;
  assert.deepEqual(plain(l.pickToggle(sel(['x']), ['a', 'b'])), { statuses: ['x', 'a', 'b'], empty: false });
  assert.deepEqual(plain(l.pickToggle(sel(['x', 'a']), ['a', 'b'])), { statuses: ['x', 'a', 'b'], empty: false },
    'выбрана часть папки — добрать остальные, а не снять');
  assert.deepEqual(plain(l.pickToggle(sel(['x', 'a', 'b']), ['b', 'a', 'a'])), { statuses: ['x'], empty: false });
});

test('кружок: мусор не роняет и выбор не теряет', () => {
  const l = logic();
  assert.deepEqual(plain(l.pickToggle(null, ['a'])), { statuses: ['a'], empty: false });
  assert.deepEqual(plain(l.pickToggle({ a: true }, [])), { statuses: ['a'], empty: false }, 'пустая цель — ничего не меняется');
  assert.deepEqual(plain(l.pickToggle({ a: true, b: false }, null)), { statuses: ['a'], empty: false });
  assert.deepEqual(plain(l.pickToggle({}, [null, undefined])), { statuses: [], empty: true },
    'null — то же, что пустой статус (как в homeHref)');
});

test('строка внизу колонки: «Выбрано 3 статуса», склонение как в жизни', () => {
  const l = logic();
  assert.equal(typeof l.pickedCaption, 'function', 'нужен logic.pickedCaption');
  const nb = ' ';
  const cases = [[2, 'Выбрано 2 статуса'], [4, 'Выбрано 4 статуса'], [5, 'Выбрано 5 статусов'], [11, 'Выбрано 11 статусов'],
    [12, 'Выбрано 12 статусов'], [21, 'Выбран 21 статус'], [22, 'Выбрано 22 статуса'], [111, 'Выбрано 111 статусов'],
    [1001, 'Выбран 1' + nb + '001 статус']];
  for (const [n, want] of cases) assert.equal(l.pickedCaption(n), want, String(n));
});

test('кружок и Cmd/Ctrl-щелчок идут через pickToggle; шторку на телефоне не закрывают', () => {
  const code = fs.readFileSync('assets/js/modules/sidebar.js', 'utf8');
  const body = (name) => {
    const at = code.indexOf('function ' + name + '(');
    assert.ok(at !== -1, 'нет функции ' + name);
    return code.slice(at, code.indexOf('\n  }\n', at));
  };
  assert.match(body('onPick'), /pickToggle\(/, 'добавление решает pickToggle');
  assert.match(body('onPick'), /selectStatuses\(/, 'и применяет тем же списком статусов фильтра');
  assert.doesNotMatch(body('onPick'), /closeDrawerAndRevealTable/, 'шторка остаётся открытой — можно выбрать ещё');
  const handler = code.slice(code.indexOf("root.addEventListener('click'"), code.indexOf("var all = document.getElementById('sbAll');\n    if (all) all.addEventListener"));
  assert.match(handler, /closest\('\.sb-mark'\)/, 'кружок узнаётся по .sb-mark');
  assert.match(handler, /metaKey/, 'Cmd-щелчок на Маке');
  assert.match(handler, /ctrlKey/, 'Ctrl-щелчок на Windows');
  assert.ok(handler.indexOf('onPick(') !== -1 && handler.indexOf('onPick(') < handler.indexOf('onStatusClick('),
    'кружок проверяется раньше, чем щелчок по названию');
});
