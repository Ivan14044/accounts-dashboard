/**
 * Движение строк в левой колонке (assets/js/modules/sidebar-motion.js).
 *
 * Запуск: node --test tests/sidebar-motion.test.cjs
 *
 * Зачем (06.12.2026). Владелец: закрепление и перенос статусов в колонке
 * «без анимации как-то работает. Вот мне не нравится». Колонка теперь
 * перерисовывается как раньше, а модуль доигрывает путь строки со старого
 * места на новое (приём FLIP: запомнить прямоугольники → перерисовать →
 * сыграть сдвиг от старого места к новому).
 *
 * Что стережёт тест (чистая логика, без браузера):
 *   - строка, сменившая место, получает сдвиг ровно на разницу мест;
 *   - строка внутри папки, которая сама уехала, не получает двойной сдвиг —
 *     иначе она улетала бы вдвое дальше и прыгала в конце;
 *   - новая копия в «Закреплённых» летит с места своей строки в списке,
 *     а открепленная тает на месте;
 *   - то, что не видно ни до, ни после (за краем прокрутки), не двигается:
 *     на проде в колонке ~180 статусов, анимировать все незачем;
 *   - скрытое (нулевой прямоугольник) считается «нет на экране»;
 *   - разделы никогда не растворяются — только едут;
 *   - «меньше движения»: модуль просто перерисовывает и ничего не меряет;
 *   - модуль не ждёт конца анимации (onfinish/finished): итог ставится
 *     сразу, анимация только доигрывает к нему.
 * Как это выглядит, проверяется в браузере на стенде.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const SRC = 'assets/js/modules/sidebar-motion.js';

function load(win) {
  const ctx = vm.createContext({ window: win || {}, console, document: (win && win.document) || undefined });
  vm.runInContext(fs.readFileSync(SRC, 'utf8'), ctx);
  const api = ctx.window.DashboardSidebarMotion;
  assert.ok(api && api.logic, 'модуль должен объявить window.DashboardSidebarMotion.logic');
  return api;
}

const plain = (o) => JSON.parse(JSON.stringify(o));
const R = (x, y, w, h) => ({ x, y, w: w === undefined ? 200 : w, h: h === undefined ? 30 : h });
const VIEW = { x: 0, y: 0, w: 264, h: 800 };

/** after — массив в порядке документа: [{key, parent, x, y, w, h}] */
function entry(key, rect, parent) { return Object.assign({ key, parent: parent || null }, rect); }

test('строка сменила место — сдвиг ровно на разницу мест', () => {
  const { plan } = load().logic;
  const before = { 'r:a': entry('r:a', R(10, 100)), 'r:b': entry('r:b', R(10, 130)) };
  const after = [entry('r:b', R(10, 100)), entry('r:a', R(10, 130))];
  const acts = plain(plan(before, after, VIEW));
  assert.deepEqual(acts.filter(a => a.type === 'move').map(a => [a.key, a.dx, a.dy]).sort(),
    [['r:a', 0, -30], ['r:b', 0, 30]]);
});

test('стоит на месте — ничего не делаем (порог полпикселя)', () => {
  const { plan } = load().logic;
  const before = { 'r:a': entry('r:a', R(10, 100)) };
  const after = [entry('r:a', R(10, 100.3))];
  assert.deepEqual(plain(plan(before, after, VIEW)), []);
});

test('строка в уехавшей папке не получает двойной сдвиг', () => {
  const { plan } = load().logic;
  const before = {
    'f:farm': entry('f:farm', R(10, 100, 200, 90)),
    'r:farm_1': entry('r:farm_1', R(10, 130), 'f:farm'),
    'r:farm_2': entry('r:farm_2', R(10, 160), 'f:farm'),
  };
  // папка уехала на 40px вниз, строки внутри — вместе с ней, а farm_2 ещё и поднялась внутри папки
  const after = [
    entry('f:farm', R(10, 140, 200, 90)),
    entry('r:farm_2', R(10, 170), 'f:farm'),
    entry('r:farm_1', R(10, 200), 'f:farm'),
  ];
  const acts = plain(plan(before, after, VIEW));
  const moves = Object.fromEntries(acts.filter(a => a.type === 'move').map(a => [a.key, [a.dx, a.dy]]));
  assert.deepEqual(moves['f:farm'], [0, -40], 'папка едет со старого места');
  // farm_1: было 130, стало 200, папка уже везёт её на 40 → своё −30
  assert.deepEqual(moves['r:farm_1'], [0, -30]);
  // farm_2: было 160, стало 170, папка везёт на 40 → своё +30
  assert.deepEqual(moves['r:farm_2'], [0, 30]);
});

test('раздел уехал, строки внутри стоят на своих местах в нём — едет только раздел', () => {
  const { plan } = load().logic;
  const before = {
    's:statuses': entry('s:statuses', R(0, 100, 264, 600)),
    'r:a': entry('r:a', R(10, 150), 's:statuses'),
    'r:b': entry('r:b', R(10, 180), 's:statuses'),
  };
  const after = [
    entry('s:statuses', R(0, 160, 264, 600)),
    entry('r:a', R(10, 210), 's:statuses'),
    entry('r:b', R(10, 240), 's:statuses'),
  ];
  const acts = plain(plan(before, after, VIEW));
  assert.deepEqual(acts.map(a => [a.type, a.key]), [['move', 's:statuses']]);
});

test('закрепили: копия летит с места строки в списке', () => {
  const { plan } = load().logic;
  const before = {
    's:statuses': entry('s:statuses', R(0, 100, 264, 600)),
    'r:ban': entry('r:ban', R(10, 400), 's:statuses'),
  };
  const after = [
    entry('s:pinned', R(0, 100, 264, 60)),
    entry('h:pinned', R(10, 100, 200, 20), 's:pinned'),
    entry('p:ban', R(10, 125), 's:pinned'),
    entry('s:statuses', R(0, 160, 264, 600)),
    entry('r:ban', R(10, 460), 's:statuses'),
  ];
  const acts = plain(plan(before, after, VIEW));
  const fly = acts.find(a => a.key === 'p:ban');
  assert.equal(fly.type, 'enter');
  assert.deepEqual(fly.from, { dx: 0, dy: 275 }, 'старт — там, где строка стояла в списке (400 − 125)');
  assert.equal(fly.lift, true, 'летит карточкой поверх соседей');
  assert.ok(acts.find(a => a.key === 'h:pinned' && a.type === 'enter'), 'заголовок «Закреплённые» проявляется');
  assert.ok(!acts.find(a => a.key === 's:pinned'), 'раздел не растворяется и не едет — его не было');
  assert.deepEqual(acts.find(a => a.key === 's:statuses'), { type: 'move', key: 's:statuses', dx: 0, dy: -60 });
});

test('закрепили статус, чья строка за краем прокрутки — копия просто проявляется', () => {
  const { plan } = load().logic;
  const before = { 'r:ban': entry('r:ban', R(10, 2400)) };
  const after = [entry('p:ban', R(10, 125)), entry('r:ban', R(10, 2460))];
  const fly = plain(plan(before, after, VIEW)).find(a => a.key === 'p:ban');
  assert.equal(fly.type, 'enter');
  assert.equal(fly.from, undefined, 'с невидимого места не летим через весь экран');
});

test('открепили: копия тает на месте, а не летит сквозь соседей', () => {
  const { plan } = load().logic;
  const before = {
    'p:ban': entry('p:ban', R(10, 125)),
    'r:ban': entry('r:ban', R(10, 460)),
  };
  const after = [entry('r:ban', R(10, 400))];
  const acts = plain(plan(before, after, VIEW));
  assert.deepEqual(acts.find(a => a.key === 'p:ban'), { type: 'leave', key: 'p:ban' });
});

test('открепили последний: раздел спрятался, а копия и заголовок всё равно тают', () => {
  const { plan } = load().logic;
  const before = {
    's:pinned': entry('s:pinned', R(0, 100, 264, 60)),
    'h:pinned': entry('h:pinned', R(10, 100, 200, 20), 's:pinned'),
    'p:ban': entry('p:ban', R(10, 125), 's:pinned'),
    's:statuses': entry('s:statuses', R(0, 160, 264, 600)),
  };
  const after = [entry('s:pinned', R(0, 0, 0, 0)), entry('s:statuses', R(0, 100, 264, 600))];
  const acts = plain(plan(before, after, VIEW));
  assert.deepEqual(acts.filter(a => a.type === 'leave').map(a => a.key).sort(), ['h:pinned', 'p:ban']);
  assert.deepEqual(acts.find(a => a.key === 's:statuses'), { type: 'move', key: 's:statuses', dx: 0, dy: 60 });
});

test('свернули папку: растворяется только верхний уходящий, не каждая строка внутри', () => {
  const { plan } = load().logic;
  const before = {
    'f:farm': entry('f:farm', R(10, 100, 200, 120)),
    'r:farm_1': entry('r:farm_1', R(10, 130), 'f:farm'),
    'r:farm_2': entry('r:farm_2', R(10, 160), 'f:farm'),
    'f:king': entry('f:king', R(10, 220, 200, 30)),
  };
  const after = [entry('f:farm', R(10, 100, 200, 30)), entry('f:king', R(10, 130, 200, 30))];
  const acts = plain(plan(before, after, VIEW));
  assert.deepEqual(acts.filter(a => a.type === 'leave').map(a => a.key).sort(), ['r:farm_1', 'r:farm_2']);
  assert.deepEqual(acts.find(a => a.key === 'f:king'), { type: 'move', key: 'f:king', dx: 0, dy: 90 });
  // Удалили папку целиком — тает она одна, а не она и её строки
  const gone = plain(plan(before, [entry('f:king', R(10, 100, 200, 30))], VIEW));
  assert.deepEqual(gone.filter(a => a.type === 'leave').map(a => a.key), ['f:farm']);
});

test('раскрыли папку: строки проявляются лесенкой, лесенка короткая', () => {
  const { plan, ENTER_STEP_MS, ENTER_MAX_STEPS } = load().logic;
  const before = { 'f:farm': entry('f:farm', R(10, 100, 200, 30)) };
  const after = [entry('f:farm', R(10, 100, 200, 30 * 21))];
  for (let i = 0; i < 20; i++) after.push(entry('r:s' + i, R(10, 130 + 30 * i), 'f:farm'));
  const enters = plain(plan(before, after, VIEW)).filter(a => a.type === 'enter');
  assert.equal(enters.length, 20);
  assert.equal(enters[0].delay, 0);
  assert.equal(enters[1].delay, ENTER_STEP_MS);
  assert.ok(Math.max(...enters.map(a => a.delay)) <= ENTER_STEP_MS * ENTER_MAX_STEPS, 'двадцатая строка не ждёт полсекунды');
});

test('карточкой летит только сменившая папку строка, а не все съехавшие', () => {
  const { plan } = load().logic;
  const before = {
    'f:farm': entry('f:farm', R(10, 100, 200, 30)),
    'r:ban': entry('r:ban', R(10, 300)),
    'r:sold': entry('r:sold', R(10, 330)),
  };
  const after = [
    entry('f:farm', R(10, 100, 200, 60)),
    entry('r:ban', R(10, 130), 'f:farm'),
    entry('r:sold', R(10, 360)),
  ];
  const acts = plain(plan(before, after, VIEW));
  assert.equal(acts.find(a => a.key === 'r:ban').lift, true, 'переехала в папку');
  assert.equal(acts.find(a => a.key === 'r:sold').lift, undefined, 'просто съехала ниже');
});

test('отпечаток раскладки: места не важны, порядок, папка и видимость — важны', () => {
  const { signature } = load().logic;
  const a = [entry('f:farm', R(10, 100)), entry('r:ban', R(10, 130), 'f:farm'), entry('r:sold', R(10, 160))];
  const shifted = [entry('f:farm', R(10, 140)), entry('r:ban', R(10, 172), 'f:farm'), entry('r:sold', R(10, 199))];
  assert.equal(signature(a), signature(shifted), 'строки ещё едут — раскладка та же');
  const moved = [entry('f:farm', R(10, 100)), entry('r:ban', R(10, 130)), entry('r:sold', R(10, 160))];
  assert.notEqual(signature(a), signature(moved), 'вынули из папки');
  const hidden = [entry('f:farm', R(10, 100)), entry('r:ban', R(0, 0, 0, 0), 'f:farm'), entry('r:sold', R(10, 160))];
  assert.notEqual(signature(a), signature(hidden), 'свернули папку');
  const order = [entry('r:sold', R(10, 100)), entry('f:farm', R(10, 130)), entry('r:ban', R(10, 160), 'f:farm')];
  assert.notEqual(signature(a), signature(order), 'порядок поменялся');
});

test('за краем прокрутки ни до, ни после — не трогаем; скрытое — как отсутствующее', () => {
  const { plan } = load().logic;
  const before = { 'r:far': entry('r:far', R(10, 2000)), 'r:hid': entry('r:hid', R(0, 0, 0, 0)) };
  const after = [entry('r:far', R(10, 2030)), entry('r:hid', R(10, 300))];
  const acts = plain(plan(before, after, VIEW));
  assert.deepEqual(acts.map(a => [a.type, a.key]), [['enter', 'r:hid']]);
});

test('уехала с экрана или приехала из-за края — двигаем (видно хотя бы одно место)', () => {
  const { plan } = load().logic;
  const before = { 'r:a': entry('r:a', R(10, 780)), 'r:b': entry('r:b', R(10, 1500)) };
  const after = [entry('r:a', R(10, 1200)), entry('r:b', R(10, 700))];
  assert.deepEqual(plain(plan(before, after, VIEW)).map(a => a.key).sort(), ['r:a', 'r:b']);
});

test('разделы никогда не растворяются и не проявляются', () => {
  const { plan } = load().logic;
  const acts = plain(plan({ 's:pinned': entry('s:pinned', R(0, 100, 264, 60)) }, [entry('s:statuses', R(0, 100, 264, 600))], VIEW));
  assert.deepEqual(acts, []);
});

test('потолок числа анимаций за раз', () => {
  const { plan, MAX_ACTIONS } = load().logic;
  const before = {};
  const after = [];
  for (let i = 0; i < 300; i++) { before['r:' + i] = entry('r:' + i, R(10, i * 2)); after.push(entry('r:' + i, R(10, i * 2 + 1))); }
  assert.ok(plan(before, after, { x: 0, y: 0, w: 264, h: 10000 }).length <= MAX_ACTIONS);
});

test('«меньше движения»: перерисовка идёт, мерить и двигать нечего', () => {
  let touched = 0;
  const trap = new Proxy({}, { get() { touched++; return () => { throw new Error('модуль полез в колонку при «меньше движения»'); }; } });
  const win = {
    matchMedia: (q) => ({ matches: /prefers-reduced-motion:\s*reduce/.test(q) }),
    document: { body: { classList: { contains: () => false } }, visibilityState: 'visible' },
  };
  const api = load(win);
  assert.equal(api.calm(), true);
  let ran = 0;
  const out = api.around(trap, () => { ran++; return 42; });
  assert.equal(ran, 1, 'перерисовка выполнена ровно один раз');
  assert.equal(out, 42, 'результат перерисовки возвращается как есть');
  assert.equal(touched, 0, 'в колонку не лезли');
});

test('«лёгкая панель» — то же, что «меньше движения»', () => {
  const win = {
    matchMedia: () => ({ matches: false }),
    document: { body: { classList: { contains: (c) => c === 'dashboard-perf-light' } }, visibilityState: 'visible' },
  };
  assert.equal(load(win).calm(), true);
  const win2 = {
    matchMedia: () => ({ matches: false }),
    document: { body: { classList: { contains: () => false } }, visibilityState: 'visible' },
  };
  assert.equal(load(win2).calm(), false);
});

test('ошибка внутри перерисовки не глотается и не ломает следующий вызов', () => {
  const win = {
    matchMedia: (q) => ({ matches: true }),
    document: { body: { classList: { contains: () => false } }, visibilityState: 'visible' },
  };
  const api = load(win);
  assert.throws(() => api.around({}, () => { throw new Error('boom'); }), /boom/);
  assert.equal(api.around({}, () => 7), 7);
});

test('конца анимации никто не ждёт, конечный вид — сразу', () => {
  const src = fs.readFileSync(SRC, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/.*$/gm, '');
  assert.ok(!/\.onfinish\b|\.finished\b/.test(src), 'onfinish / finished в модуле не используются');
  assert.ok(/fill:\s*'backwards'/.test(src), 'анимации строк доигрывают к уже стоящему виду (fill: backwards)');
  // Кривые без перелёта: у cubic-bezier обе ординаты в [0, 1]
  const curves = src.match(/cubic-bezier\(([^)]*)\)/g) || [];
  assert.ok(curves.length > 0);
  curves.forEach((c) => {
    const n = c.replace(/cubic-bezier\(|\)/g, '').split(',').map(Number);
    assert.ok(n[1] >= 0 && n[1] <= 1 && n[3] >= 0 && n[3] <= 1, 'кривая без перелёта: ' + c);
  });
});
