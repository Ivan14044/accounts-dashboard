/**
 * «Что изменилось с прошлого захода» (assets/js/modules/status-changes.js) —
 * чистая логика: когда начинается новый заход, что считается изменением,
 * как пишутся числа и время.
 *
 * Запуск: node --test tests/status-changes.test.cjs
 *
 * Зачем: снимок чисел по статусам лежит в браузере (localStorage). Ошибка в
 * «новый заход или тот же» тихо превращает функцию в шум («+0 везде») или в
 * обман (база сравнения съезжает на каждый щелчок фильтра, и изменения за
 * ночь пропадают после первого обновления таблицы).
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function logic() {
  const ctx = vm.createContext({ window: {}, console });
  vm.runInContext(fs.readFileSync('assets/js/modules/status-changes.js', 'utf8'), ctx);
  const api = ctx.window.DashboardStatusChanges;
  assert.ok(api && api.logic, 'модуль должен отдавать window.DashboardStatusChanges.logic');
  return api.logic;
}

const MIN = 60 * 1000;
const snap = (at, counts, total) => ({ at, counts, total });

test('первый заход: сравнивать не с чем — база = текущие числа', () => {
  const l = logic();
  const s = l.nextState(null, snap(1000, { a: 5 }, 5), 30 * MIN);
  assert.equal(s.baseline.at, 1000);
  assert.deepEqual(JSON.parse(JSON.stringify(s.baseline.counts)), { a: 5 });
  assert.equal(s.last.at, 1000);
});

test('тот же заход (перерыв меньше получаса): база не двигается', () => {
  const l = logic();
  const s0 = { baseline: snap(0, { a: 5 }, 5), last: snap(10 * MIN, { a: 6 }, 6) };
  const s = l.nextState(s0, snap(25 * MIN, { a: 9 }, 9), 30 * MIN);
  assert.equal(s.baseline.at, 0, 'база — с прошлого захода, а не с прошлого щелчка');
  assert.equal(s.last.at, 25 * MIN);
});

test('новый заход (перерыв больше получаса): база = как было в конце прошлого захода', () => {
  const l = logic();
  const s0 = { baseline: snap(0, { a: 5 }, 5), last: snap(10 * MIN, { a: 6 }, 6) };
  const s = l.nextState(s0, snap(10 * MIN + 31 * MIN, { a: 9 }, 9), 30 * MIN);
  assert.equal(s.baseline.at, 10 * MIN);
  assert.deepEqual(JSON.parse(JSON.stringify(s.baseline.counts)), { a: 6 });
});

test('испорченный снимок в хранилище = первый заход, а не падение', () => {
  const l = logic();
  for (const bad of [{}, { baseline: 1 }, { baseline: snap(0, null, 0), last: 'x' }, 'строка']) {
    const s = l.nextState(bad, snap(5, { a: 1 }, 1), 30 * MIN);
    assert.equal(s.baseline.at, 5);
  }
});

test('изменения: появившиеся, исчезнувшие, без изменений; крупные сверху', () => {
  const l = logic();
  const d = l.diff({ a: 10, b: 5, c: 7, gone: 3 }, { a: 12, b: 5, c: 1, fresh: 40 });
  const plain = JSON.parse(JSON.stringify(d));
  assert.deepEqual(plain.map(x => [x.name, x.before, x.after, x.delta]), [
    ['fresh', 0, 40, 40],
    ['c', 7, 1, -6],
    ['gone', 3, 0, -3],
    ['a', 10, 12, 2],
  ]);
});

test('изменения: пустые и мусорные значения не роняют подсчёт', () => {
  const l = logic();
  assert.deepEqual(JSON.parse(JSON.stringify(l.diff(null, { a: 1 }))).map(x => x.delta), [1]);
  assert.deepEqual(JSON.parse(JSON.stringify(l.diff({ a: 'x' }, { a: 2 }))).map(x => x.delta), [2]);
  assert.equal(l.diff({}, {}).length, 0);
});

test('число изменения: плюс, настоящий минус и разряды', () => {
  const l = logic();
  assert.equal(l.formatDelta(12), '+12');
  assert.equal(l.formatDelta(-3), '−3');
  assert.equal(l.formatDelta(1234).replace(/\s/g, ' '), '+1 234');
});

test('время прошлого захода — по часам браузера', () => {
  const l = logic();
  const now = new Date(2026, 11, 5, 14, 35).getTime();
  assert.equal(l.formatSince(new Date(2026, 11, 5, 9, 5).getTime(), now), 'сегодня в 09:05');
  assert.equal(l.formatSince(new Date(2026, 11, 4, 18, 2).getTime(), now), 'вчера в 18:02');
  assert.equal(l.formatSince(new Date(2026, 11, 1, 7, 0).getTime(), now), '01.12 в 07:00');
  assert.equal(l.formatSince(new Date(2025, 10, 1, 7, 0).getTime(), now), '01.11.2025 в 07:00');
});

test('ключ хранилища — своя таблица', () => {
  const l = logic();
  assert.notEqual(l.storageKey('accounts'), l.storageKey('accounts_2'));
  assert.equal(l.storageKey(''), l.storageKey('accounts'));
});
