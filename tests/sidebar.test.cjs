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
