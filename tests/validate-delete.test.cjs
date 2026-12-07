/**
 * Кнопка «В корзину» у невалидных в окне проверки на валидность
 * (assets/js/modules/dashboard-validate.js).
 *
 * Запуск: node --test tests/validate-delete.test.cjs
 *
 * Зачем: 06.12.2026 при переделке окна убрали общую функцию отправки
 * (sendInBatches), а кнопка удаления продолжала её звать. Нажатие давало
 * ReferenceError уже после «Удаляю…»: запрос не уходил, кнопка оставалась
 * заблокированной навсегда (даже после закрытия окна), сообщения не было.
 * Проверка синтаксиса (`node --check`) такое не видит — нужен тест, который
 * нажимает кнопку.
 *
 * Тест поднимает модуль в node без браузера: вместо DOM — горсть
 * поддельных элементов, вместо сервера — поддельный fetch, вместо окна
 * вопроса — сразу «да».
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const SRC = fs.readFileSync('assets/js/modules/dashboard-validate.js', 'utf8');
const NB = '\u00a0';

/** Поддельный элемент: ровно то, что трогает модуль. */
function el(id) {
  const classes = new Set();
  const listeners = {};
  return {
    id,
    disabled: false,
    innerHTML: '',
    textContent: '',
    hidden: false,
    style: {},
    offsetParent: null,
    attrs: {},
    listeners,
    get className() { return Array.from(classes).join(' '); },
    set className(v) { classes.clear(); String(v).split(/\s+/).filter(Boolean).forEach((c) => classes.add(c)); },
    classList: {
      add: (...c) => c.forEach((x) => classes.add(x)),
      remove: (...c) => c.forEach((x) => classes.delete(x)),
      contains: (c) => classes.has(c),
      toggle: (c, on) => { const want = on === undefined ? !classes.has(c) : !!on; if (want) classes.add(c); else classes.delete(c); return want; }
    },
    addEventListener(ev, fn) { (listeners[ev] = listeners[ev] || []).push(fn); },
    removeEventListener() {},
    setAttribute(k, v) { this.attrs[k] = String(v); },
    removeAttribute(k) { delete this.attrs[k]; },
    getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; },
    querySelector() { return null; },
    querySelectorAll() { return []; },
    contains() { return false; },
    focus() {}
  };
}

/**
 * Загрузить модуль с поддельной страницей.
 *
 * @param {Object} o
 * @param {Array} o.ids невалидные id после проверки
 * @param {Function} o.fetch поддельный fetch(url, opts)
 * @param {boolean} [o.agree=true] ответ на вопрос «удалить?»
 */
function setup(o) {
  const els = {};
  ['validateAccountsModal', 'vldActionDeleteBtn', 'vldActionResult'].forEach((id) => { els[id] = el(id); });
  els.vldActionDeleteBtn.innerHTML = '<i class="fas fa-trash-alt me-1" aria-hidden="true"></i>В корзину';
  const calls = { fetch: [], toasts: [], questions: [], refresh: 0, clearSelection: 0 };
  const document = {
    readyState: 'complete',
    body: el('body'),
    activeElement: null,
    getElementById: (id) => els[id] || null,
    querySelector: () => null,
    querySelectorAll: () => [],
    addEventListener() {},
    createElement: (t) => el(t)
  };
  const window = {
    __validateInvalidIds: o.ids,
    DashboardConfig: { csrfToken: 'tok' },
    getTableAwareUrl: (u) => u + '?table=accounts',
    showToast: (msg, type) => calls.toasts.push([msg, type]),
    refreshDashboardData: () => { calls.refresh++; },
    DashboardSelection: { clearSelection: () => { calls.clearSelection++; } },
    DashboardDialogs: {
      confirm: (opts) => { calls.questions.push(opts); return Promise.resolve(o.agree !== false); }
    }
  };
  const fetch = (url, opts) => { calls.fetch.push({ url, body: JSON.parse(opts.body), method: opts.method }); return o.fetch(url, opts); };
  window.fetch = fetch;
  const ctx = vm.createContext({ window, document, fetch, console, setTimeout, clearTimeout, Promise, JSON, Object, Array, Math, Number, String });
  vm.runInContext(SRC, ctx);
  return { els, calls, window };
}

/** Ответ сервера, как у fetch. */
function reply(status, json) {
  return Promise.resolve({ ok: status >= 200 && status < 300, status, json: () => Promise.resolve(json) });
}

/** Нажать «В корзину» и дождаться, пока всё уляжется. */
async function clickDelete(env) {
  const btn = env.els.vldActionDeleteBtn;
  assert.ok(btn.listeners.click && btn.listeners.click.length, 'на кнопке «В корзину» должен висеть обработчик');
  btn.listeners.click.forEach((fn) => fn({ preventDefault() {} }));
  for (let i = 0; i < 20; i++) await new Promise((r) => setImmediate(r));
}

test('нажатие отправляет невалидных в корзину одним запросом и возвращает кнопку', async () => {
  const unhandled = [];
  const onRej = (e) => unhandled.push(e);
  process.on('unhandledRejection', onRej);
  try {
    const env = setup({ ids: [5, 6, 7], fetch: () => reply(200, { success: true, deleted_count: 3, deleted_ids: [5, 6, 7] }) });
    await clickDelete(env);
    assert.equal(unhandled.length, 0, 'без необработанных ошибок: ' + unhandled.map(String).join('; '));
    assert.equal(env.calls.fetch.length, 1, 'запрос на удаление должен уйти ровно один');
    const req = env.calls.fetch[0];
    assert.match(req.url, /^delete\.php\?table=accounts$/, 'в delete.php своей таблицы');
    assert.equal(req.method, 'POST');
    assert.deepEqual(req.body.ids, [5, 6, 7]);
    assert.equal(req.body.csrf, 'tok');
    const btn = env.els.vldActionDeleteBtn;
    assert.equal(btn.disabled, false, 'кнопка снова доступна');
    assert.match(btn.innerHTML, /В корзину/);
    assert.doesNotMatch(btn.innerHTML, /Удаляю/);
    const res = env.els.vldActionResult;
    assert.ok(res.classList.contains('is-success'), 'итог в окне — успех');
    assert.match(res.textContent, /3 аккаунта/);
    assert.match(res.textContent, /Журнал/, 'подсказка, где вернуть');
    assert.equal(env.calls.refresh, 1, 'таблица обновлена');
  } finally {
    process.off('unhandledRejection', onRej);
  }
});

test('сеть упала — кнопка возвращается, в окне ошибка, ничего не обещаем', async () => {
  const env = setup({ ids: [1, 2], fetch: () => Promise.reject(new TypeError('Failed to fetch')) });
  await clickDelete(env);
  const btn = env.els.vldActionDeleteBtn;
  assert.equal(btn.disabled, false);
  assert.doesNotMatch(btn.innerHTML, /Удаляю/);
  const res = env.els.vldActionResult;
  assert.ok(res.classList.contains('is-error'));
  assert.match(res.textContent, /не удалось/i);
  assert.match(res.textContent, /нет связи с сервером/, 'по-русски, без «Failed to fetch»');
  assert.doesNotMatch(res.textContent, /Failed to fetch/);
  assert.equal(env.calls.refresh, 0, 'при ошибке таблицу не дёргаем');
});

test('сервер ответил ошибкой — её текст виден в окне', async () => {
  const env = setup({ ids: [1], fetch: () => reply(400, { success: false, error: 'CSRF validation failed' }) });
  await clickDelete(env);
  assert.equal(env.els.vldActionDeleteBtn.disabled, false);
  assert.ok(env.els.vldActionResult.classList.contains('is-error'));
  assert.match(env.els.vldActionResult.textContent, /CSRF validation failed/);
});

test('ответ не JSON (страница входа, 500) — кнопка не зависает', async () => {
  const env = setup({ ids: [1], fetch: () => Promise.resolve({ ok: false, status: 500, json: () => Promise.reject(new SyntaxError('Unexpected token <')) }) });
  await clickDelete(env);
  assert.equal(env.els.vldActionDeleteBtn.disabled, false);
  assert.ok(env.els.vldActionResult.classList.contains('is-error'));
  assert.match(env.els.vldActionResult.textContent, /500/);
});

test('часть уже лежала в корзине — так и говорим', async () => {
  const env = setup({ ids: [1, 2, 3, 4, 5, 6, 7], fetch: () => reply(200, { success: true, deleted_count: 5 }) });
  await clickDelete(env);
  const t = env.els.vldActionResult.textContent;
  assert.match(t, /5 аккаунтов/);
  assert.match(t, /2 уже были в корзине/);
});

test('отказ в вопросе — запроса нет, кнопка не трогается', async () => {
  const env = setup({ ids: [1, 2], agree: false, fetch: () => reply(200, { success: true, deleted_count: 2 }) });
  await clickDelete(env);
  assert.equal(env.calls.fetch.length, 0);
  assert.equal(env.els.vldActionDeleteBtn.disabled, false);
  assert.match(env.els.vldActionDeleteBtn.innerHTML, /В корзину/);
});

test('вопрос называет группу и число по-русски', async () => {
  const cases = [[1, '1 невалидный аккаунт'], [2, '2 невалидных аккаунта'], [7, '7 невалидных аккаунтов'], [1234, '1' + NB + '234 невалидных аккаунта']];
  for (const [n, want] of cases) {
    const env = setup({ ids: Array.from({ length: n }, (_, i) => i + 1), agree: false, fetch: () => reply(200, {}) });
    await clickDelete(env);
    assert.equal(env.calls.questions.length, 1);
    assert.ok(env.calls.questions[0].title.includes(want), `«${env.calls.questions[0].title}» должно содержать «${want}»`);
  }
});

test('двойное нажатие — один запрос', async () => {
  let release;
  const env = setup({ ids: [1, 2], fetch: () => new Promise((r) => { release = () => r({ ok: true, status: 200, json: () => Promise.resolve({ success: true, deleted_count: 2 }) }); }) });
  const btn = env.els.vldActionDeleteBtn;
  btn.listeners.click.forEach((fn) => fn({}));
  for (let i = 0; i < 10; i++) await new Promise((r) => setImmediate(r));
  btn.listeners.click.forEach((fn) => fn({}));
  for (let i = 0; i < 10; i++) await new Promise((r) => setImmediate(r));
  release();
  for (let i = 0; i < 20; i++) await new Promise((r) => setImmediate(r));
  assert.equal(env.calls.fetch.length, 1);
  assert.equal(btn.disabled, false);
});

test('пустой список — запроса нет, сообщение', async () => {
  const env = setup({ ids: [], fetch: () => reply(200, {}) });
  await clickDelete(env);
  assert.equal(env.calls.fetch.length, 0);
  assert.equal(env.calls.questions.length, 0);
});
