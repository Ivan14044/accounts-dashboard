/**
 * Окно «Проверка на валидность» от начала до конца: проверка → перенос →
 * «В корзину» (assets/js/modules/dashboard-validate.js).
 *
 * Запуск: node --test tests/validate-window-calm.test.cjs
 *
 * Жалобы владельца 07.12.2026 (снимки окна на живой панели):
 *   1. «В корзину» не работает — «двигается просто и всё». Повторено на
 *      стенде: проверка → перенос невалидных в «sold» → «В корзину» →
 *      «Ничего не удалено. Не тронуты 17 — после проверки им сменили
 *      статус», в базе удалено 0 из 17. Окно сверяет статус каждого
 *      аккаунта с тем, что был при проверке (чтобы не удалить тех, кого
 *      после проверки перевела дальше внешняя программа), и собственный
 *      перенос считало чужой правкой.
 *   2. После переноса — два всплывающих сообщения («Перенесено…» и «Можно
 *      отменить…»), а третье, то же самое, — строкой в самом окне.
 *   3. Строки «Переедут 17 → «sold» / Сейчас: «ban» — 17» под полем —
 *      «не нужны»; появляясь и исчезая, они двигали окно.
 *
 * Тест гоняет настоящий модуль в node: вместо страницы — поддельные
 * элементы, вместо сервера — поддельная база (статус и «в корзине» у
 * каждого id), вместо поля статуса — заглушка с тем же управлением.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const SRC = fs.readFileSync('assets/js/modules/dashboard-validate.js', 'utf8');

/** Поддельный элемент: ровно то, что трогает модуль. */
function el(id) {
  const classes = new Set();
  const listeners = {};
  const n = {
    id, disabled: false, innerHTML: '', hidden: false, style: {}, offsetParent: null,
    attrs: {}, listeners, children: [], value: '', _text: '',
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
    addEventListener(ev, fn) { (listeners[ev] = listeners[ev] || []).push(fn); },
    removeEventListener() {},
    setAttribute(k, v) { this.attrs[k] = String(v); },
    removeAttribute(k) { delete this.attrs[k]; },
    getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; },
    hasAttribute(k) { return k in this.attrs; },
    appendChild(c) { this.children.push(c); return c; },
    querySelector(sel) { return sel === 'span' ? (this._span || (this._span = el(id + ' span'))) : null; },
    querySelectorAll() { return []; },
    contains() { return false; },
    getBoundingClientRect() { return { width: 180, height: 32 }; },
    focus() {},
    click() { (listeners.click || []).forEach((fn) => fn({ preventDefault() {} })); }
  };
  return n;
}

/**
 * Страница, сервер и база.
 * База: id 1..9 в статусе «ban»; сервис проверки считает невалидными id,
 * кратные трём (3, 6, 9).
 */
function setup() {
  const els = {};
  const $ = (id) => els[id] || (els[id] = el(id));
  $('vldScopeSelect').value = 'selected';
  const db = {};
  for (let i = 1; i <= 9; i++) db[i] = { status: 'ban', deleted: false };
  const calls = { toasts: [], questions: [], claims: 0, refresh: 0, posts: [] };
  const pickers = {};

  function reply(json, status) {
    return Promise.resolve({ ok: !status || status < 300, status: status || 200, json: () => Promise.resolve(json) });
  }
  function statusServer(b) {
    const ids = b.ids || [];
    const found = ids.filter((id) => db[id] && !db[id].deleted);
    const change = found.filter((id) => db[id].status !== b.status);
    const from = {};
    change.forEach((id) => { from[db[id].status] = (from[db[id].status] || 0) + 1; });
    const summary = {
      requested: ids.length, found: found.length, missing: ids.length - found.length,
      already: found.length - change.length, change: change.length,
      from: Object.keys(from).map((s) => ({ status: s, count: from[s] })), fingerprint: 'fp-' + change.join(',')
    };
    if (b.preview) return reply({ success: true, preview: true, summary });
    if (b.expect && b.expect !== summary.fingerprint) return reply({ success: false, code: 'plan_changed', summary }, 409);
    change.forEach((id) => { db[id].status = b.status; });
    return reply({ success: true, affected: change.length, summary });
  }
  function deleteServer(b) {
    const ids = b.ids || [];
    const expected = {};
    (b.expect_status || []).forEach((g) => g.ids.forEach((id) => { expected[id] = g.status; }));
    const found = ids.filter((id) => db[id] && !db[id].deleted);
    const moved = found.filter((id) => id in expected && db[id].status !== expected[id]);
    const change = found.filter((id) => moved.indexOf(id) === -1);
    const summary = {
      requested: ids.length, found: found.length, missing: ids.length - found.length,
      moved: moved.length, change: change.length,
      from: change.length ? [{ status: db[change[0]].status, count: change.length }] : [],
      moved_to: moved.length ? [{ status: db[moved[0]].status, count: moved.length }] : [],
      fingerprint: 'fp-' + change.join(',')
    };
    if (b.preview) return reply({ success: true, preview: true, summary });
    change.forEach((id) => { db[id].deleted = true; });
    return reply({ success: true, deleted_count: change.length });
  }
  const fetch = (url, opts) => {
    const b = opts && opts.body ? JSON.parse(opts.body) : {};
    calls.posts.push({ url, b });
    if (/validate\/preview/.test(url)) return reply({ success: true, total: 9 });
    if (/validate\/prepare/.test(url)) {
      return reply({ success: true, total: 9, has_more: false, skipped: [],
        items: Object.keys(db).map(Number).map((id) => ({ id, login: 'l' + id, fb_id: '1000' + id, status: db[id].status })) });
    }
    if (/validate\/check/.test(url)) {
      const res = { success: true, valid: [], invalid: [], skipped: [], errored: [] };
      (b.items || []).forEach((it) => (it.id % 3 === 0 ? res.invalid : res.valid).push({ id: it.id, login: it.login }));
      return reply(res);
    }
    if (/validate\/progress/.test(url)) return reply({ success: true, checked: 0 });
    if (/status_update\.php/.test(url)) return statusServer(b);
    if (/delete\.php/.test(url)) return deleteServer(b);
    return reply({ success: false }, 404);
  };

  const document = {
    readyState: 'complete', body: el('body'), activeElement: null,
    getElementById: $, querySelector: () => null, querySelectorAll: () => [],
    addEventListener() {}, createElement: (t) => el(t)
  };
  const window = {
    DashboardConfig: { csrfToken: 'tok', currentTable: 'accounts' },
    getTableAwareUrl: (u) => u + (u.indexOf('?') === -1 ? '?' : '&') + 'table=accounts',
    showToast: (msg, type) => calls.toasts.push([msg, type]),
    Toast: { show: (msg) => calls.toasts.push([msg, 'Toast']) },
    refreshDashboardData: () => { calls.refresh++; return Promise.resolve(); },
    DashboardSelection: { getSelectedAllFiltered: () => false, getSelectedIds: () => new Set(Object.keys(db).map(Number)), clearSelection() {} },
    DashboardDialogs: { confirm: (o) => { calls.questions.push(o); return Promise.resolve(true); } },
    UndoManager: { claim: () => { calls.claims++; }, refresh() {}, performUndo() {} },
    DashboardStatusPicker: {
      readData: () => ({ statuses: ['ban', 'sold'], counts: null }),
      attach(input, opts) {
        const p = {
          v: '',
          getResolution() { return this.v ? { kind: 'existing', value: this.v, error: null, similar: null } : { kind: 'empty', value: '' }; },
          set(v) { this.v = v; opts.onChange(this.getResolution()); },
          last: () => '', clear() { this.v = ''; }, applied() {}, focus() {}
        };
        pickers[input.id] = p;
        return p;
      }
    }
  };
  window.fetch = fetch;
  const ctx = vm.createContext({
    window, document, fetch, console, setTimeout, clearTimeout, Promise, JSON, Object, Array, Math, Number, String, Date,
    AbortController, performance, requestAnimationFrame: (fn) => setTimeout(() => fn(performance.now()), 16),
    location: { search: '' }, crypto: { randomUUID: () => 'job-1' }
  });
  vm.runInContext(SRC, ctx);
  return { els: $, db, calls, pickers, window };
}

const settle = (ms) => new Promise((r) => setTimeout(r, ms || 0));
async function until(fn, what) {
  for (let i = 0; i < 200; i++) { if (fn()) return; await settle(10); }
  assert.fail('не дождались: ' + what);
}

/** Проверка → итоги на экране; невалидные — 3, 6, 9. */
async function checked() {
  const env = setup();
  env.els('vldStartBtn').click();
  await until(() => Array.isArray(env.window.__validateInvalidIds), 'итогов проверки');
  assert.deepEqual(Array.from(env.window.__validateInvalidIds), [3, 6, 9]);
  return env;
}

/** Выбрать статус для невалидных и дождаться расчёта. */
async function pickInvalid(env, status) {
  env.pickers.vldActionStatusInput.set(status);
  await settle(450);
}

async function clickAndSettle(env, id) {
  env.els(id).click();
  await settle(150);
}

test('выбор статуса — под полем НЕ появляются строки «Переедут N → …» и «Сейчас: …»', async () => {
  const env = await checked();
  await pickInvalid(env, 'sold');
  const plan = env.els('vldInvalidPlan');
  assert.doesNotMatch(plan.textContent, /Переедут|→|Сейчас:/, 'строка расчёта: «' + plan.textContent + '»');
  assert.ok(plan.hidden, 'когда переносить есть кого — места под строку нет вовсе (окно не растёт и не прыгает)');
  assert.match(env.els('vldActionSetStatusBtn').querySelector('span').textContent, /Перенести 3 невалидных/,
    'сколько переедет — на кнопке, как и раньше');
});

test('перенос — одно сообщение, в самом окне; всплывающих нет', async () => {
  const env = await checked();
  await pickInvalid(env, 'sold');
  await clickAndSettle(env, 'vldActionSetStatusBtn');
  await until(() => env.els('vldActionResult').textContent !== '', 'итога переноса');
  assert.match(env.els('vldActionResult').textContent, /Перенесено в «sold»: 3 невалидных/);
  assert.deepEqual(env.calls.toasts, [], 'всплывающее «Перенесено…» повторяло строку в окне');
  assert.equal(env.calls.claims, 1,
    'журнал отмен предупреждён: второе всплывающее «Можно отменить…» после обновления таблицы не нужно');
  assert.equal([3, 6, 9].filter((id) => env.db[id].status === 'sold').length, 3, 'в базе перенесены все трое');
  // После переноса строка «Менять нечего — все уже там» не дублирует итог
  assert.ok(env.els('vldInvalidPlan').hidden, 'под полем ничего, кроме итога: «' + env.els('vldInvalidPlan').textContent + '»');
});

test('перенёс в окне, потом «В корзину» — удаляются все (свой перенос не «чужая правка»)', async () => {
  const env = await checked();
  await pickInvalid(env, 'sold');
  await clickAndSettle(env, 'vldActionSetStatusBtn');
  await until(() => env.els('vldActionResult').textContent !== '', 'итога переноса');

  await clickAndSettle(env, 'vldActionDeleteBtn');
  await until(() => /корзин|Ничего не удалено/.test(env.els('vldActionResult').textContent) && !env.els('vldActionDeleteBtn').disabled, 'итога удаления');
  const pre = env.calls.posts.filter((p) => /delete\.php/.test(p.url))[0];
  assert.deepEqual(JSON.parse(JSON.stringify(pre.b.expect_status)), [{ status: 'sold', ids: [3, 6, 9] }],
    'сверка с текущим статусом: окно само перенесло их в «sold»');
  assert.equal(env.calls.questions.length, 1, 'вопрос «Отправить в корзину?» задан');
  assert.match(env.calls.questions[0].title, /Отправить в корзину 3 невалидных/);
  assert.equal([3, 6, 9].filter((id) => env.db[id].deleted).length, 3, 'в базе в корзине все трое');
  assert.match(env.els('vldActionResult').textContent, /В корзину отправлено 3 аккаунта/);
  assert.deepEqual(env.calls.toasts, [], 'итог удаления — строкой в окне, без всплывающих');
  assert.equal(env.calls.claims, 2, 'и про удаление журнал отмен предупреждён');
});

test('чужая правка после проверки по-прежнему защищена: такого не удаляем', async () => {
  const env = await checked();
  env.db[6].status = 'used'; // внешняя программа перевела аккаунт после проверки
  await clickAndSettle(env, 'vldActionDeleteBtn');
  await until(() => !env.els('vldActionDeleteBtn').disabled && env.els('vldActionResult').textContent !== '', 'итога удаления');
  assert.equal(env.db[6].deleted, false, 'переведённого после проверки не трогаем');
  assert.equal(env.db[3].deleted && env.db[9].deleted, true, 'остальных удалили');
  assert.match(env.els('vldActionResult').textContent, /Не тронуты 1/);
});

test('свой перенос учитывается только для применённой части и только у невалидных', () => {
  const { afterOwnMove } = setup().window.DashboardValidate.logic;
  const plain = (x) => JSON.parse(JSON.stringify(x));
  const before = { 3: 'ban', 6: 'ban', 9: 'new' };
  assert.deepEqual(plain(afterOwnMove(before, [[3, 6]], 'sold')), { 3: 'sold', 6: 'sold', 9: 'new' });
  assert.deepEqual(plain(before), { 3: 'ban', 6: 'ban', 9: 'new' }, 'исходная карта не меняется');
  assert.deepEqual(plain(afterOwnMove(before, [[1, 2]], 'sold')), before, 'валидные (их нет в карте) карту не трогают');
  assert.deepEqual(plain(afterOwnMove(before, [], 'sold')), before);
  assert.deepEqual(plain(afterOwnMove(null, [[3]], 'sold')), {});
});
