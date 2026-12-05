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

test('модуль не пишет в разметку строками (имена статусов — из базы)', () => {
  const code = fs.readFileSync('assets/js/modules/sidebar.js', 'utf8');
  assert.ok(!/innerHTML|insertAdjacentHTML|outerHTML\s*=/.test(code));
});
