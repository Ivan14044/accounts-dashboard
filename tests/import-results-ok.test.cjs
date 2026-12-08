/**
 * Итог загрузки файла с аккаунтами: зелёная галочка с движением
 * (assets/js/modules/dashboard-upload.js → showImportResults и
 * assets/js/modules/validate-motion.js → marks.cheer).
 *
 * Запуск: node --test tests/import-results-ok.test.cjs
 *
 * Просьба владельца 08.12.2026: «при результате импорта тоже такая зелёная
 * галочка красивая с анимацией», как у «Валидных» в окне проверки. Было:
 * шрифтовой значок-кружок цвета «успеха» (на главной он графитовый), без
 * движения. Стало: та же рисованная зелёная галочка, что в окне проверки, —
 * у плитки «Добавлено» и крупно в «Импорт завершён успешно!» (круг
 * вырастает, галочка рисуется, волны и искры).
 *
 * Здесь проверяется, ЧТО рисуется и КОГДА зовётся движение; как это
 * выглядит — на стенде. Главное:
 *   - зелёная галочка только там, где всё хорошо: при ошибках строки
 *     «Импорт завершён успешно!» нет, и праздновать нечего;
 *   - движение стартует до показа окна (по задержке), а конечный вид
 *     галочка имеет сама — без кадров (скрытая вкладка) итог всё равно виден;
 *   - «меньше движения» в системе — ничего не двигается.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const MOTION = fs.readFileSync('assets/js/modules/validate-motion.js', 'utf8');
const UPLOAD = fs.readFileSync('assets/js/modules/dashboard-upload.js', 'utf8');

/** Элемент-заглушка, который запоминает, что и когда на нём анимировали. */
function node(name, log) {
  const kids = {};
  return {
    name, kids, clientWidth: 64, clientHeight: 64, parentNode: null,
    animate(frames, opts) { log.push({ on: name, frames, opts }); return { cancel() {} }; },
    querySelector(sel) { return kids[sel] || null; },
    querySelectorAll(sel) { return kids[sel] ? [kids[sel]] : []; },
    getContext: () => null
  };
}

function motionEnv(o) {
  o = o || {};
  const log = [];
  const window = {
    matchMedia: (q) => ({ matches: !!o.reduce && /reduced-motion/.test(q) }),
    devicePixelRatio: 1
  };
  const document = { body: { classList: { contains: () => false } }, getElementById: () => null };
  const ctx = vm.createContext({
    window, document, console, setTimeout, clearTimeout, Math, Number, String, Array, Object,
    getComputedStyle: () => ({ getPropertyValue: () => '' }),
    requestAnimationFrame: () => 1, cancelAnimationFrame() {}
  });
  vm.runInContext(MOTION, ctx);
  const badge = node('badge', log);
  badge.kids['.vld-mark path'] = node('check', log);
  badge.kids['.vld-ripple'] = node('ripple', log);
  return { M: window.DashboardValidateMotion, badge, log };
}

test('галочка успеха: круг вырастает, галочка рисуется штрихом, две волны', () => {
  const { M, badge, log } = motionEnv();
  assert.equal(typeof M.marks.cheer, 'function', 'DashboardValidateMotion.marks.cheer есть');
  M.marks.cheer(badge, 300);
  const on = (n) => log.filter((x) => x.on === n);
  assert.equal(on('badge').length, 1, 'круг вырастает');
  assert.equal(on('badge')[0].opts.fill, 'backwards', 'конечный вид — у самого круга, анимация только доигрывает');
  assert.ok(on('badge')[0].opts.delay >= 300, 'не раньше заданной задержки');
  assert.equal(on('check').length, 1, 'галочка рисуется');
  assert.deepEqual(JSON.parse(JSON.stringify(on('check')[0].frames)), [{ strokeDashoffset: 1 }, { strokeDashoffset: 0 }]);
  assert.ok(on('check')[0].opts.delay > on('badge')[0].opts.delay, 'штрих — по растущему кругу, не раньше него');
  assert.equal(on('ripple').length, 2, 'две волны');
});

test('галочка успеха: «меньше движения» — ничего не двигается', () => {
  const { M, badge, log } = motionEnv({ reduce: true });
  M.marks.cheer(badge, 300);
  assert.equal(log.length, 0);
});

test('галочка успеха: нет круга — тихо ничего', () => {
  const { M } = motionEnv();
  assert.doesNotThrow(() => M.marks.cheer(null, 0));
});

// ─── Окно итогов загрузки ─────────────────────────────────

function uploadEnv() {
  const calls = { cheer: [], drawIn: [], shown: 0, order: [] };
  const els = {};
  const mk = (id) => ({
    id, innerHTML: '', textContent: '', classList: { add() {}, remove() {}, toggle() {}, contains: () => false },
    addEventListener() {}, setAttribute() {}, removeAttribute() {}, getAttribute: () => null,
    // Достаточно, чтобы отличать «то, что нарисовано», от пустоты
    querySelector(sel) {
      if (id !== 'importResultsBody') return null;
      if (sel === '.imp-done__badge') return this.innerHTML.indexOf('imp-done__badge') !== -1 ? { sel } : null;
      if (sel === '.imp-tiles') return this.innerHTML.indexOf('imp-tiles') !== -1 ? { sel } : null;
      return null;
    }
  });
  const $ = (id) => els[id] || (els[id] = mk(id));
  const window = {
    DashboardValidateMotion: {
      marks: {
        cheer: (badge, delay) => { calls.cheer.push({ badge, delay }); calls.order.push('cheer'); },
        drawIn: (box, delay) => { calls.drawIn.push({ box, delay }); calls.order.push('drawIn'); }
      }
    }
  };
  const document = {
    readyState: 'complete',
    getElementById: $,
    querySelector: () => null,
    querySelectorAll: () => [],
    addEventListener() {},
    createElement: () => {
      const d = { _t: '' };
      Object.defineProperty(d, 'textContent', { set(v) { d._t = String(v); }, get() { return d._t; } });
      Object.defineProperty(d, 'innerHTML', { get() { return d._t.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); } });
      return d;
    }
  };
  const ctx = vm.createContext({
    window, document, console, setTimeout, clearTimeout, Promise, JSON, Object, Array, Math, Number, String,
    fetch: () => Promise.resolve({ ok: false, json: () => Promise.resolve({}) }),
    bootstrap: { Modal: { getOrCreateInstance: () => ({ show() { calls.shown++; calls.order.push('show'); } }) } }
  });
  vm.runInContext(UPLOAD, ctx);
  return { window, calls, body: $('importResultsBody'), modal: $('importResultsModal') };
}

test('итог без ошибок: у «Добавлено» и в «Импорт завершён» — зелёная рисованная галочка', () => {
  const env = uploadEnv();
  assert.equal(typeof env.window.DashboardUpload.showImportResults, 'function', 'showImportResults доступна снаружи');
  env.window.DashboardUpload.showImportResults({ success: true, created: 100, updated: 0, skipped: 0, errors: [], total: 100 });
  const html = env.body.innerHTML;
  assert.match(html, /Импорт завершён успешно!/);
  assert.match(html, /class="imp-done__badge"/, 'крупная галочка в итоге');
  const tiles = html.slice(0, html.indexOf('imp-done'));
  assert.match(tiles, /vld-mark vld-mark--valid/, 'у плитки «Добавлено» — та же галочка, что у «Валидных»');
  assert.doesNotMatch(html, /fa-check-circle/, 'шрифтовых кружков больше нет');
  assert.equal(env.calls.cheer.length, 1, 'крупная галочка празднует один раз');
  assert.ok(env.calls.cheer[0].badge, 'празднует именно круг из итога');
  assert.ok(env.calls.cheer[0].delay > 0, 'с задержкой: окно ещё проявляется');
  assert.equal(env.calls.drawIn.length, 1, 'галочка плитки дорисовывается');
  assert.deepEqual(env.calls.order, ['drawIn', 'cheer', 'show'], 'движение заведено до показа окна');
});

test('итог с ошибками: «Импорт завершён успешно!» нет, праздновать нечего', () => {
  const env = uploadEnv();
  env.window.DashboardUpload.showImportResults({ success: true, created: 3, updated: 0, skipped: 0, errors: [{ message: 'Login is required', row: 4 }], total: 4 });
  const html = env.body.innerHTML;
  assert.doesNotMatch(html, /Импорт завершён успешно!/);
  assert.doesNotMatch(html, /imp-done__badge/);
  assert.equal(env.calls.cheer.length, 0);
  assert.match(html, /vld-mark vld-mark--valid/, 'добавленные всё равно с зелёной галочкой');
  assert.equal(env.calls.shown, 1);
});

test('итог без добавленных и без ошибок (только дубликаты): зелёного нет', () => {
  const env = uploadEnv();
  env.window.DashboardUpload.showImportResults({ success: true, created: 0, updated: 0, skipped: 5, skipped_details: [{ login: 'a' }], errors: [], total: 5 });
  const html = env.body.innerHTML;
  assert.doesNotMatch(html, /vld-mark--valid/);
  assert.equal(env.calls.cheer.length, 0);
  assert.equal(env.calls.shown, 1, 'окно всё равно показывается');
});

test('модуль движения не загрузился — окно итогов показывается как обычно', () => {
  const env = uploadEnv();
  delete env.window.DashboardValidateMotion;
  env.window.DashboardUpload.showImportResults({ success: true, created: 2, updated: 0, skipped: 0, errors: [], total: 2 });
  assert.match(env.body.innerHTML, /Импорт завершён успешно!/);
  assert.equal(env.calls.shown, 1);
});
