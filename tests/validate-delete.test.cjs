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
 * С 07.12.2026 удаление идёт как перенос: расчёт (preview) → вопрос с
 * числами → удаление с отпечатком (expect) и статусом каждого аккаунта в
 * момент проверки (expect_status). Тест стережёт и это: кого после проверки
 * перевели дальше, окно не обещает удалить; 409 — ничего не удалено.
 *
 * Тест поднимает модуль в node без браузера: вместо DOM — горсть
 * поддельных элементов, вместо сервера — поддельный fetch, вместо окна
 * вопроса — заданный ответ.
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
 * @param {Object} [o.status] id → статус в момент проверки
 * @param {Function} o.fetch поддельный сервер: (body, url, opts) → ответ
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
    __validateInvalidStatus: o.status || {},
    DashboardConfig: { csrfToken: 'tok' },
    getTableAwareUrl: (u) => u + '?table=accounts',
    showToast: (msg, type) => calls.toasts.push([msg, type]),
    refreshDashboardData: () => { calls.refresh++; },
    DashboardSelection: { clearSelection: () => { calls.clearSelection++; } },
    DashboardDialogs: {
      confirm: (opts) => { calls.questions.push(opts); return Promise.resolve(o.agree !== false); }
    }
  };
  const fetch = (url, opts) => { const body = JSON.parse(opts.body); calls.fetch.push({ url, body, method: opts.method }); return o.fetch(body, url, opts); };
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

/** Поддельный delete.php: расчёт и удаление. */
function server(preview, apply) {
  return (body) => {
    if (body.preview) return typeof preview === 'function' ? preview(body) : reply(200, { success: true, preview: true, summary: preview });
    return typeof apply === 'function' ? apply(body) : reply(200, apply);
  };
}
const plan = (o) => Object.assign({ requested: 0, found: 0, missing: 0, moved: 0, change: 0, from: [], moved_to: [], fingerprint: 'fp1' }, o);

test('нажатие: расчёт, вопрос с числами, удаление с отпечатком и сверкой', async () => {
  const unhandled = [];
  const onRej = (e) => unhandled.push(e);
  process.on('unhandledRejection', onRej);
  try {
    const env = setup({
      ids: [5, 6, 7], status: { 5: 'a', 6: 'a', 7: 'b' },
      fetch: server(plan({ requested: 3, found: 3, change: 3, from: [{ status: 'a', count: 2 }, { status: 'b', count: 1 }] }),
        { success: true, deleted_count: 3, deleted_ids: [5, 6, 7] })
    });
    await clickDelete(env);
    assert.equal(unhandled.length, 0, 'без необработанных ошибок: ' + unhandled.map(String).join('; '));
    assert.equal(env.calls.fetch.length, 2, 'два запроса: расчёт и удаление');
    const [pre, del] = env.calls.fetch;
    assert.match(pre.url, /^delete\.php\?table=accounts$/, 'в delete.php своей таблицы');
    assert.equal(pre.body.preview, true);
    assert.deepEqual(pre.body.ids, [5, 6, 7]);
    assert.deepEqual(pre.body.expect_status, [{ status: 'a', ids: [5, 6] }, { status: 'b', ids: [7] }], 'статусы при проверке — группами');
    assert.equal(pre.body.csrf, 'tok');
    assert.equal(del.body.preview, undefined, 'второй запрос — уже удаление');
    assert.equal(del.body.expect, 'fp1', 'удаление с отпечатком расчёта');
    assert.deepEqual(del.body.expect_status, pre.body.expect_status);
    const q = env.calls.questions[0];
    assert.equal(q.title, 'Отправить в корзину 3 невалидных аккаунта?');
    assert.match(q.message, /Из «a» 2, «b» 1\./);
    assert.match(q.message, /Журнал/);
    const btn = env.els.vldActionDeleteBtn;
    assert.equal(btn.disabled, false, 'кнопка снова доступна');
    assert.match(btn.innerHTML, /В корзину/);
    assert.doesNotMatch(btn.innerHTML, /Удаляю|Считаю/);
    const res = env.els.vldActionResult;
    assert.ok(res.classList.contains('is-success'), 'итог в окне — успех');
    assert.match(res.textContent, /отправлено 3 аккаунта/);
    assert.match(res.textContent, /Журнал/, 'подсказка, где вернуть');
    assert.equal(env.calls.refresh, 1, 'таблица обновлена');
  } finally {
    process.off('unhandledRejection', onRej);
  }
});

test('кому после проверки сменили статус — не обещаем и не удаляем', async () => {
  const env = setup({
    ids: [1, 2, 3], status: { 1: 'x', 2: 'x', 3: 'x' },
    fetch: server(plan({ requested: 3, found: 3, moved: 2, change: 1, from: [{ status: 'x', count: 1 }], moved_to: [{ status: 'used', count: 2 }] }),
      { success: true, deleted_count: 1 })
  });
  await clickDelete(env);
  const q = env.calls.questions[0];
  assert.equal(q.title, 'Отправить в корзину 1 невалидный аккаунт?', 'в вопросе только те, кого удалим');
  assert.match(q.message, /Не тронем 2 аккаунта: после проверки им сменили статус \(сейчас «used» 2\)/);
  const res = env.els.vldActionResult;
  assert.ok(res.classList.contains('is-warning'));
  assert.match(res.textContent, /отправлено 1 аккаунт\./);
  assert.match(res.textContent, /Не тронуты 2/);
});

test('удалять некого — без вопроса и без удаления', async () => {
  const env = setup({
    ids: [1, 2], status: { 1: 'x', 2: 'x' },
    fetch: server(plan({ requested: 2, found: 1, missing: 1, moved: 1, moved_to: [{ status: 'sale', count: 1 }] }), { success: true, deleted_count: 99 })
  });
  await clickDelete(env);
  assert.equal(env.calls.fetch.length, 1, 'только расчёт');
  assert.equal(env.calls.questions.length, 0, 'вопрос не задаём');
  assert.ok(env.els.vldActionResult.classList.contains('is-warning'));
  assert.match(env.els.vldActionResult.textContent, /Ничего не удалено/);
  assert.equal(env.els.vldActionDeleteBtn.disabled, false);
});

test('набор изменился между вопросом и «да» (409) — ничего не удалено, понятно почему', async () => {
  const env = setup({
    ids: [1, 2, 3],
    fetch: server(plan({ requested: 3, found: 3, change: 3, from: [{ status: 'x', count: 3 }] }),
      () => reply(409, { success: false, code: 'plan_changed', error: '…', summary: plan({ change: 2, fingerprint: 'fp2' }) }))
  });
  await clickDelete(env);
  const res = env.els.vldActionResult;
  assert.ok(res.classList.contains('is-warning'));
  assert.match(res.textContent, /собирались удалить 3, сейчас — 2\. Ничего не удалено/);
  assert.equal(env.calls.refresh, 0);
  assert.equal(env.els.vldActionDeleteBtn.disabled, false);
});

test('сеть упала на расчёте — кнопка возвращается, ошибка по-русски, вопроса нет', async () => {
  const env = setup({ ids: [1, 2], fetch: () => Promise.reject(new TypeError('Failed to fetch')) });
  await clickDelete(env);
  const btn = env.els.vldActionDeleteBtn;
  assert.equal(btn.disabled, false);
  assert.doesNotMatch(btn.innerHTML, /Удаляю|Считаю/);
  assert.equal(env.calls.questions.length, 0);
  const res = env.els.vldActionResult;
  assert.ok(res.classList.contains('is-error'));
  assert.match(res.textContent, /нет связи с сервером/);
  assert.doesNotMatch(res.textContent, /Failed to fetch/);
  assert.match(res.textContent, /Ничего не удалено/);
});

test('сеть упала на удалении — кнопка возвращается, в окне ошибка', async () => {
  const env = setup({
    ids: [1, 2],
    fetch: server(plan({ requested: 2, found: 2, change: 2, from: [{ status: 'x', count: 2 }] }), () => Promise.reject(new TypeError('Failed to fetch')))
  });
  await clickDelete(env);
  assert.equal(env.els.vldActionDeleteBtn.disabled, false);
  const res = env.els.vldActionResult;
  assert.ok(res.classList.contains('is-error'));
  assert.match(res.textContent, /Не удалось отправить в корзину: нет связи с сервером\. Ничего не удалено\./);
  assert.equal(env.calls.refresh, 0, 'при ошибке таблицу не дёргаем');
});

test('сервер ответил ошибкой (журнал не записался) — её текст виден в окне', async () => {
  const env = setup({
    ids: [1],
    fetch: server(plan({ requested: 1, found: 1, change: 1, from: [{ status: 'x', count: 1 }] }),
      () => reply(400, { success: false, error: 'Не удалось записать удаление в журнал — ничего не удалено. Попробуйте ещё раз.' }))
  });
  await clickDelete(env);
  assert.equal(env.els.vldActionDeleteBtn.disabled, false);
  assert.ok(env.els.vldActionResult.classList.contains('is-error'));
  assert.match(env.els.vldActionResult.textContent, /записать удаление в журнал/);
  // Живой прогон на стенде 07.12.2026 показал «…ещё раз.. Ничего не удалено.»:
  // точка удваивалась, а «ничего не удалено» звучало дважды.
  const t = env.els.vldActionResult.textContent;
  assert.doesNotMatch(t, /\.\./, 'без двойной точки');
  assert.equal((t.match(/ничего не удалено/gi) || []).length, 1, '«ничего не удалено» — один раз');
});

test('ответ не JSON (страница входа, 500) — кнопка не зависает', async () => {
  const env = setup({ ids: [1], fetch: () => Promise.resolve({ ok: false, status: 500, json: () => Promise.reject(new SyntaxError('Unexpected token <')) }) });
  await clickDelete(env);
  assert.equal(env.els.vldActionDeleteBtn.disabled, false);
  assert.ok(env.els.vldActionResult.classList.contains('is-error'));
  assert.match(env.els.vldActionResult.textContent, /500/);
});

test('часть уже лежала в корзине — так и говорим', async () => {
  const env = setup({
    ids: [1, 2, 3, 4, 5, 6, 7],
    fetch: server(plan({ requested: 7, found: 5, missing: 2, change: 5, from: [{ status: 'x', count: 5 }] }), { success: true, deleted_count: 5 })
  });
  await clickDelete(env);
  assert.match(env.calls.questions[0].message, /Уже в корзине или стёрты: 2\./);
  const t = env.els.vldActionResult.textContent;
  assert.match(t, /5 аккаунтов/);
  assert.match(t, /Уже в корзине или стёрты: 2\./);
});

test('отказ в вопросе — удаления нет, кнопка возвращается', async () => {
  const env = setup({ ids: [1, 2], agree: false, fetch: server(plan({ requested: 2, found: 2, change: 2, from: [{ status: 'x', count: 2 }] }), { success: true, deleted_count: 2 }) });
  await clickDelete(env);
  assert.equal(env.calls.fetch.length, 1, 'только расчёт');
  assert.equal(env.els.vldActionDeleteBtn.disabled, false);
  assert.match(env.els.vldActionDeleteBtn.innerHTML, /В корзину/);
});

test('вопрос называет группу и число по-русски', () => {
  const { deleteQuestion } = setup({ ids: [], fetch: () => reply(200, {}) }).window.DashboardValidate.logic;
  assert.equal(deleteQuestion(1), 'Отправить в корзину 1 невалидный аккаунт?');
  assert.equal(deleteQuestion(2), 'Отправить в корзину 2 невалидных аккаунта?');
  assert.equal(deleteQuestion(7), 'Отправить в корзину 7 невалидных аккаунтов?');
  assert.equal(deleteQuestion(1234), 'Отправить в корзину 1' + NB + '234 невалидных аккаунта?');
});

test('двойное нажатие — один расчёт', async () => {
  let release;
  const env = setup({ ids: [1, 2], agree: false, fetch: () => new Promise((r) => { release = () => r({ ok: true, status: 200, json: () => Promise.resolve({ success: true, summary: plan({ change: 2, requested: 2, found: 2 }) }) }); }) });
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

test('пустой список — ни запроса, ни вопроса', async () => {
  const env = setup({ ids: [], fetch: () => reply(200, {}) });
  await clickDelete(env);
  assert.equal(env.calls.fetch.length, 0);
  assert.equal(env.calls.questions.length, 0);
});

test('сверка группируется по статусу, без статуса — не сверяется', () => {
  const { expectGroups, mergeDeleteSummaries } = setup({ ids: [], fetch: () => reply(200, {}) }).window.DashboardValidate.logic;
  const plain = (x) => JSON.parse(JSON.stringify(x));
  assert.deepEqual(plain(expectGroups([1, 2, 3, 4], { 1: 'a', 2: '', 3: 'a' })), [{ status: 'a', ids: [1, 3] }, { status: '', ids: [2] }]);
  assert.deepEqual(plain(expectGroups([], {})), []);
  assert.deepEqual(plain(expectGroups([1], null)), []);
  const m = plain(mergeDeleteSummaries([
    plan({ requested: 3, found: 3, moved: 1, change: 2, from: [{ status: 'a', count: 2 }], moved_to: [{ status: 'u', count: 1 }] }),
    plan({ requested: 2, found: 1, missing: 1, change: 1, from: [{ status: 'b', count: 1 }] })
  ]));
  assert.deepEqual(m, { requested: 5, found: 4, missing: 1, moved: 1, change: 3, from: [{ status: 'a', count: 2 }, { status: 'b', count: 1 }], moved_to: [{ status: 'u', count: 1 }] });
});

test('фраза об ошибке: одна точка, «ничего не удалено» не повторяется, успевшие названы', () => {
  const f = setup({ ids: [], fetch: () => reply(200, {}) }).window.DashboardValidate.logic.deleteFailText;
  assert.equal(f('Не удалось отправить в корзину', 'нет связи с сервером', 0),
    'Не удалось отправить в корзину: нет связи с сервером. Ничего не удалено.');
  assert.equal(f('Не удалось отправить в корзину', 'Журнал не записался — ничего не удалено. Попробуйте ещё раз.', 0),
    'Не удалось отправить в корзину: Журнал не записался — ничего не удалено. Попробуйте ещё раз.');
  assert.equal(f('Не удалось посчитать, кого удалять', undefined, 0),
    'Не удалось посчитать, кого удалять: нет связи с сервером. Ничего не удалено.');
  assert.equal(f('Не удалось отправить в корзину', 'HTTP 500.', 1200),
    'Не удалось отправить в корзину: HTTP 500. До этого успели уйти 1' + NB + '200 аккаунтов — их можно вернуть в «Журнале».');
});
