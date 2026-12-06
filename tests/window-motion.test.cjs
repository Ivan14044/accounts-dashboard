/**
 * Плавность внутри открытых окон (assets/js/modules/window-motion.js).
 *
 * Запуск: node --test tests/window-motion.test.cjs
 *
 * Чистая логика без браузера: когда блок раскрывать, когда окну доезжать до
 * новой высоты, что считать «блок появился». Само движение проверяется на
 * стенде в браузере (замеры высоты по кадрам).
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function load() {
  const ctx = vm.createContext({ window: {}, console });
  vm.runInContext(fs.readFileSync('assets/js/modules/window-motion.js', 'utf8'), ctx);
  const api = ctx.window.DashboardWindowMotion;
  assert.ok(api && api.logic, 'модуль должен объявить window.DashboardWindowMotion.logic');
  assert.equal(typeof api.init, 'function');
  assert.equal(typeof api.reveal, 'function');
  return api.logic;
}

const base = { sinceOpenMs: 2000, height: 72, skipped: false, inList: false, animating: false, batch: 1 };

test('появившийся блок раскрывается по высоте', () => {
  const L = load();
  assert.equal(L.revealMode(base), 'expand');
});

test('пока окно открывается — ничего не двигаем', () => {
  const L = load();
  assert.equal(L.revealMode(Object.assign({}, base, { sinceOpenMs: L.OPEN_SETTLE_MS - 1 })), 'none');
  assert.equal(L.revealMode(Object.assign({}, base, { sinceOpenMs: NaN })), 'none');
});

test('строки таблиц, пропущенные, уже анимированные, пачка перерисовки — без движения', () => {
  const L = load();
  assert.equal(L.revealMode(Object.assign({}, base, { inList: true })), 'none');
  assert.equal(L.revealMode(Object.assign({}, base, { skipped: true })), 'none');
  assert.equal(L.revealMode(Object.assign({}, base, { animating: true })), 'none');
  assert.equal(L.revealMode(Object.assign({}, base, { batch: L.MAX_PER_BATCH + 1 })), 'none');
  assert.equal(L.revealMode(Object.assign({}, base, { batch: 0 })), 'none');
  assert.equal(L.revealMode(Object.assign({}, base, { height: 0 })), 'none');
  assert.equal(L.revealMode(null), 'none');
});

test('очень высокий блок только проявляется', () => {
  const L = load();
  assert.equal(L.revealMode(Object.assign({}, base, { height: 2000 })), 'fade');
});

test('окно доезжает до новой высоты в обе стороны, мелочь не двигаем', () => {
  const L = load();
  assert.equal(L.shouldMorph(500, 400, 2000), true);
  assert.equal(L.shouldMorph(400, 500, 2000), true);
  assert.equal(L.shouldMorph(500, 495, 2000), false);
  assert.equal(L.shouldMorph(500, 400, 10), false);
  assert.equal(L.shouldMorph(0, 400, 2000), false);
});

test('«появился» — снят hidden или снят d-none', () => {
  const L = load();
  assert.equal(L.becameShown('hidden', '', { hidden: false, dnone: false }), true);
  assert.equal(L.becameShown('hidden', null, { hidden: false, dnone: false }), false);
  assert.equal(L.becameShown('hidden', '', { hidden: true, dnone: false }), false);
  assert.equal(L.becameShown('class', 'x d-none y', { hidden: false, dnone: false }), true);
  assert.equal(L.becameShown('class', 'x y', { hidden: false, dnone: false }), false);
  assert.equal(L.becameShown('class', 'd-none-ish', { hidden: false, dnone: false }), false);
  assert.equal(L.becameShown('style', '', { hidden: false, dnone: false }), false);
});

test('модуль не ждёт конца анимации и не берёт кривых с перелётом', () => {
  const src = fs.readFileSync('assets/js/modules/window-motion.js', 'utf8');
  assert.doesNotMatch(src, /\.onfinish|\.finished\b/);
  for (const m of src.matchAll(/cubic-bezier\(\s*([-\d.]+)\s*,\s*([-\d.]+)\s*,\s*([-\d.]+)\s*,\s*([-\d.]+)\s*\)/g)) {
    assert.ok(+m[2] >= 0 && +m[2] <= 1 && +m[4] >= 0 && +m[4] <= 1, 'перелёт: ' + m[0]);
  }
  assert.match(src, /prefers-reduced-motion: reduce/);
  assert.match(src, /dashboard-perf-light/);
});
