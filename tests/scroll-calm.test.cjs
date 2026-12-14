/**
 * Пока колесо крутит таблицу, строки под неподвижной мышкой не подсвечиваются
 * и не получают панельку с кнопками (assets/js/modules/scroll-calm.js).
 *
 * Запуск: node --test tests/scroll-calm.test.cjs
 *
 * Жалоба владельца (14.12.2026): «когда колёсиком мышки листаю, иногда
 * какие-то мерцания». Замер на стенде (200 строк, 1707×1213, плотность 2,
 * Хромиум с видеокартой): мышь стоит, таблица едет под ней, и на каждый
 * щелчок колеса браузер переносит наведение на новую строку — строка
 * подсвечивается, в ячейку под курсором вставляется панелька «глазик /
 * карандаш / копировать» (101 перенос за 100 щелчков). Подсветка при этом
 * отстаёт: прокрутку двигает видеокарта сразу, а наведение пересчитывается
 * позже, поэтому на снимках подсветка и панелька едут вверх вместе со
 * «своей» строкой и потом перескакивают под курсор. Отставших кадров
 * (кадр показан, а наведение в нём старое) — 236–238 из ~1000 за прогон.
 *
 * Тест стережёт:
 *   1) первая прокрутка включает «тихий режим», дальнейшие только продлевают
 *      его — одно включение на всю прокрутку;
 *   2) режим снимается через SETTLE_MS без прокрутки, а не раньше;
 *   3) настоящее движение мыши снимает режим сразу (человек тянется к строке
 *      — подсветка нужна немедленно), а движение с зажатой кнопкой (тянут
 *      полосу прокрутки, выделяют текст) — нет;
 *   4) на странице режим — класс is-scrolling на САМОЙ таблице и событие
 *      dashboard:scrollcalm; слушаются прокрутка рамки таблицы и страницы;
 *   5) повторный init ничего не дублирует, без таблицы и на телефоне (нет
 *      мышки — наведение при прокрутке пальцем не прыгает) модуль молчит;
 *   6) режим не трогает pointer-events: щелчки по строкам во время и сразу
 *      после прокрутки работают как раньше.
 *
 * Про п. 6. Первая проба делала таблицу «прозрачной для мыши»
 * (pointer-events: none). Это свойство наследуется всеми ~35 000 элементами
 * таблицы, и каждое переключение стоило 49–65 мс пересчёта стилей (замер на
 * стенде) — то есть заметная заминка в начале и в конце каждой прокрутки, да
 * ещё и щелчок сразу после прокрутки пропадал бы. Класс на таблице, от
 * которого зависят только правила наведения строк, — 1,1–2,3 мс.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const SRC = path.join(__dirname, '../assets/js/modules/scroll-calm.js');

function fakeTimers() {
  let now = 0;
  let seq = 1;
  const timers = new Map();
  return {
    setTimeout(fn, ms) { const id = seq++; timers.set(id, { fn, at: now + ms }); return id; },
    clearTimeout(id) { timers.delete(id); },
    advance(ms) {
      const until = now + ms;
      for (;;) {
        let next = null;
        for (const [id, t] of timers) if (t.at <= until && (!next || t.at < next[1].at)) next = [id, t];
        if (!next) break;
        timers.delete(next[0]);
        now = next[1].at;
        next[1].fn();
      }
      now = until;
    },
    pending() { return timers.size; },
  };
}

function load(env) {
  const code = fs.readFileSync(SRC, 'utf8');
  vm.runInNewContext(code, env, { filename: 'scroll-calm.js' });
  return env.window.DashboardScrollCalm;
}

function classList() {
  const set = new Set();
  return {
    set,
    add(c) { set.add(c); },
    remove(c) { set.delete(c); },
    contains(c) { return set.has(c); },
    toggle(c, on) { if (on === undefined) on = !set.has(c); if (on) set.add(c); else set.delete(c); return on; },
  };
}

function target() {
  const listeners = [];
  return {
    listeners,
    addEventListener(type, fn, opts) { listeners.push({ type, fn, opts }); },
    removeEventListener(type, fn) { const i = listeners.findIndex(l => l.type === type && l.fn === fn); if (i >= 0) listeners.splice(i, 1); },
    fire(type, ev) { listeners.filter(l => l.type === type).forEach(l => l.fn(ev || {})); },
    count(type) { return listeners.filter(l => l.type === type).length; },
  };
}

function page(opts) {
  opts = opts || {};
  const timers = fakeTimers();
  const wrap = target();
  const table = Object.assign(target(), { classList: classList() });
  const doc = target();
  const events = [];
  doc.getElementById = (id) => {
    if (id === 'tableWrap') return opts.noTable ? null : wrap;
    if (id === 'accountsTable') return opts.noTable ? null : table;
    return null;
  };
  doc.dispatchEvent = (ev) => { events.push(ev); return true; };
  const win = target();
  win.matchMedia = (q) => ({ matches: q === '(hover: none)' ? !!opts.noHover : false });
  class CustomEvent { constructor(type, init) { this.type = type; this.detail = init && init.detail; } }
  const env = {
    window: win,
    document: doc,
    CustomEvent,
    setTimeout: timers.setTimeout,
    clearTimeout: timers.clearTimeout,
  };
  win.document = doc;
  const api = load(env);
  return { api, timers, wrap, table, doc, win, events };
}

// ── чистая логика ──────────────────────────────────────────────────────────

function logic() {
  const p = page();
  const changes = [];
  const t = fakeTimers();
  const calm = p.api.logic.createCalm({
    settleMs: 200,
    setTimeout: t.setTimeout,
    clearTimeout: t.clearTimeout,
    onChange: (on) => changes.push(on),
  });
  return { calm, changes, t };
}

test('первая прокрутка включает режим один раз, дальнейшие его только продлевают', () => {
  const { calm, changes, t } = logic();
  assert.equal(calm.isCalm(), false);
  calm.scrolled();
  calm.scrolled();
  t.advance(100);
  calm.scrolled();
  assert.deepEqual(changes, [true]);
  assert.equal(calm.isCalm(), true);
  assert.equal(t.pending(), 1, 'таймер снятия один, а не по таймеру на каждую прокрутку');
});

test('режим снимается через settleMs без прокрутки, и не раньше', () => {
  const { calm, changes, t } = logic();
  calm.scrolled();
  t.advance(150);
  calm.scrolled();          // прокрутка продолжается — отсчёт заново
  t.advance(150);
  assert.deepEqual(changes, [true], 'через 150 мс после последней прокрутки ещё рано');
  t.advance(60);
  assert.deepEqual(changes, [true, false]);
  assert.equal(calm.isCalm(), false);
  assert.equal(t.pending(), 0);
});

test('настоящее движение мыши снимает режим сразу', () => {
  const { calm, changes, t } = logic();
  calm.scrolled();
  calm.moved(3, 0, 0);
  assert.deepEqual(changes, [true, false]);
  assert.equal(t.pending(), 0, 'отложенное снятие отменено — второго «снято» не будет');
  t.advance(1000);
  assert.deepEqual(changes, [true, false]);
});

test('движение без сдвига и движение с зажатой кнопкой режим не снимают', () => {
  const { calm, changes } = logic();
  calm.scrolled();
  calm.moved(0, 0, 0);       // браузер иногда шлёт движение без сдвига
  calm.moved(12, 4, 1);      // тянут полосу прокрутки или выделяют текст
  assert.deepEqual(changes, [true]);
  assert.equal(calm.isCalm(), true);
});

test('движение мыши без прокрутки ничего не делает', () => {
  const { calm, changes } = logic();
  calm.moved(5, 5, 0);
  assert.deepEqual(changes, []);
});

// ── модуль на странице ─────────────────────────────────────────────────────

test('init слушает прокрутку рамки таблицы и страницы, без блокировки прокрутки', () => {
  const p = page();
  p.api.init();
  assert.equal(p.wrap.count('scroll'), 1);
  assert.equal(p.win.count('scroll'), 1);
  assert.equal(p.doc.count('pointermove'), 1);
  for (const l of [...p.wrap.listeners, ...p.win.listeners, ...p.doc.listeners]) {
    assert.ok(l.opts && l.opts.passive === true, `${l.type}: обработчик обязан быть passive`);
  }
});

test('прокрутка рамки таблицы ставит класс на таблицу и сообщает об этом', () => {
  const p = page();
  p.api.init();
  p.wrap.fire('scroll');
  assert.ok(p.table.classList.contains('is-scrolling'));
  assert.equal(p.api.isCalm(), true);
  assert.equal(p.events.length, 1);
  assert.equal(p.events[0].type, 'dashboard:scrollcalm');
  assert.equal(p.events[0].detail.calm, true);
  p.timers.advance(p.api.logic.SETTLE_MS + 1);
  assert.ok(!p.table.classList.contains('is-scrolling'));
  assert.equal(p.api.isCalm(), false);
  assert.equal(p.events.length, 2);
  assert.equal(p.events[1].detail.calm, false);
});

test('прокрутка страницы тоже включает режим: строки едут под мышкой и тогда', () => {
  const p = page();
  p.api.init();
  p.win.fire('scroll');
  assert.ok(p.table.classList.contains('is-scrolling'));
});

test('движение мыши на странице снимает режим сразу', () => {
  const p = page();
  p.api.init();
  p.wrap.fire('scroll');
  p.doc.fire('pointermove', { movementX: 2, movementY: 1, buttons: 0 });
  assert.ok(!p.table.classList.contains('is-scrolling'));
  assert.equal(p.events.map(e => e.detail.calm).join(), 'true,false');
});

test('повторный init не дублирует обработчики', () => {
  const p = page();
  p.api.init();
  p.api.init();
  assert.equal(p.wrap.count('scroll'), 1);
  assert.equal(p.win.count('scroll'), 1);
  assert.equal(p.doc.count('pointermove'), 1);
});

test('на устройстве без мышки (телефон) модуль не включается', () => {
  const p = page({ noHover: true });
  p.api.init();
  assert.equal(p.wrap.count('scroll'), 0);
  assert.equal(p.win.count('scroll'), 0);
  assert.equal(p.doc.count('pointermove'), 0);
});

test('без таблицы модуль молчит', () => {
  const p = page({ noTable: true });
  p.api.init();
  assert.equal(p.win.count('scroll'), 0);
  assert.equal(p.doc.count('pointermove'), 0);
  assert.equal(p.api.isCalm(), false);
});

test('модуль не трогает pointer-events — щелчки по строкам не пропадают', () => {
  const code = fs.readFileSync(SRC, 'utf8').replace(/\/\*[\s\S]*?\*\/|\/\/[^\n]*/g, '');
  assert.ok(!/pointer-?events/i.test(code), 'в коде модуля не должно быть pointer-events');
  const css = fs.readdirSync(path.join(__dirname, '../assets/css'))
    .filter(f => f.endsWith('.css'))
    .map(f => fs.readFileSync(path.join(__dirname, '../assets/css', f), 'utf8'))
    .join('\n')
    .replace(/\/\*[\s\S]*?\*\//g, '');
  const bad = css.match(/[^{}]*\.is-scrolling[^{}]*\{[^}]*pointer-events[^}]*\}/g);
  assert.equal(bad, null, 'правило с .is-scrolling не должно менять pointer-events: ' + (bad && bad[0]));
});
