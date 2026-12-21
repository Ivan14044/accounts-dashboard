/**
 * Одно действие — одно сообщение (assets/js/modules/undo.js и окна главной).
 *
 * Запуск: node --test tests/one-message-per-action.test.cjs
 *
 * Жалоба владельца 07.12.2026: «два вида всплывающих окна, непонятно
 * зачем». После любой правки, которую можно отменить, всплывали ДВА
 * сообщения: своё («Статус «sold»: изменено 3») и через полсекунды второе
 * («Можно отменить: Смена статуса на «sold» (3 акк.): из «ban» 3» с кнопкой
 * «Отменить»). Второе показывал журнал отмен: после каждого обновления
 * таблицы он видит новое действие и предлагает его отменить, не зная, что
 * окно уже сказало о нём. На стенде так было после смены статуса, переноса
 * и удаления в корзину (снимки и запись тостов, 07.12.2026).
 *
 * Теперь окно говорит о действии само — одним сообщением, и кнопка
 * «Отменить» стоит в нём же (UndoManager.notify). Окно проверки на
 * валидность пишет итог строкой внутри себя и только предупреждает журнал
 * (UndoManager.claim). Действия, которые о себе молчат (например, правка
 * из другой вкладки), журнал по-прежнему предлагает отменить сам.
 *
 * Здесь же — окно «Изменить статус»: строки «Изменится 3 → «sold»» и
 * «Сейчас: «ban» — 3» владелец попросил убрать.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const UNDO = fs.readFileSync('assets/js/modules/undo.js', 'utf8');
const MODALS = fs.readFileSync('assets/js/modules/dashboard-modals.js', 'utf8');

function el(id) {
  const classes = new Set();
  const listeners = {};
  return {
    id, disabled: false, innerHTML: '', textContent: '', hidden: false, value: '', style: {}, attrs: {}, listeners,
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
    focus() {}, select() {},
    fire(ev) { return Promise.all((listeners[ev] || []).map((fn) => fn({ preventDefault() {} }))); }
  };
}

/**
 * Страница главной с журналом отмен и (по желанию) окном смены статуса.
 * lastAction — номер последнего действия в базе; растёт, когда сервер
 * что-то меняет.
 */
function setup(o) {
  o = o || {};
  const els = {};
  const $ = (id) => els[id] || (els[id] = el(id));
  $('undoLastActionBtn');
  const calls = { toasts: [], subs: [] };
  const srv = { lastAction: 10, preview: o.preview || { change: 3, already: 0, missing: 0, from: [{ status: 'ban', count: 3 }], fingerprint: 'fp' } };
  const reply = (json, status) => Promise.resolve({ ok: !status || status < 300, status: status || 200, json: () => Promise.resolve(json) });
  const fetch = (url, opts) => {
    const b = opts && opts.body ? JSON.parse(opts.body) : {};
    if (/undo\.php/.test(url)) return reply({ success: true, action: { id: srv.lastAction, description: 'Действие №' + srv.lastAction, affected_count: 3, created_at: 'now' } });
    if (/status_update\.php/.test(url)) {
      if (b.preview) return reply({ success: true, preview: true, summary: srv.preview });
      srv.lastAction++;
      return reply({ success: true, affected: srv.preview.change, summary: srv.preview });
    }
    return reply({ success: false }, 404);
  };
  const toast = (type) => (msg, opts) => { calls.toasts.push({ msg, type, action: opts && opts.action ? opts.action.label : null }); return {}; };
  const window = {
    DashboardConfig: { csrfToken: 'tok', currentTable: 'accounts' },
    getTableAwareUrl: (u) => u + '?table=accounts',
    Toast: { show: (msg, opts) => toast(opts && opts.type)(msg, opts), info: toast('info'), success: toast('success'), warning: toast('warning'), error: toast('error') },
    DashboardRefresh: { onAfterRefresh: (fn) => calls.subs.push(fn) },
    DashboardDialogs: { confirm: () => Promise.resolve(false) },
    DashboardSelection: { getSelectedAllFiltered: () => false, getSelectedIds: () => new Set([1, 2, 3]), clearSelection() {} },
    matchMedia: () => ({ matches: false })
  };
  // Обновление таблицы, как в dashboard-refresh.js: после него зовутся подписчики
  // (подписчик журнала отмен не возвращает обещание — ждём его чтение отдельно)
  async function refreshDashboardData() { calls.subs.forEach((fn) => fn({ applied: true })); await new Promise((r) => setTimeout(r, 20)); }
  window.refreshDashboardData = refreshDashboardData;
  window.fetch = fetch;
  const document = { readyState: 'complete', getElementById: $, addEventListener() {}, querySelector: () => null, querySelectorAll: () => [] };
  const ctx = vm.createContext({
    window, document, fetch, console, setTimeout, clearTimeout, Promise, JSON, Object, Array, Math, Number, String, Date, URLSearchParams,
    location: { search: '' },
    // Старый код звал голое showToast — считаем и его
    showToast: (msg, type) => { calls.toasts.push({ msg, type, action: null }); },
    refreshDashboardData,
    bootstrap: { Modal: { getOrCreateInstance: () => ({ show() {} }), getInstance: () => ({ hide() {} }) } }
  });
  window.showToast = ctx.showToast;
  vm.runInContext(UNDO, ctx);
  if (o.modals) vm.runInContext(MODALS, ctx);
  return { ctx, window, els: $, calls, srv, refreshDashboardData };
}

const settle = (ms) => new Promise((r) => setTimeout(r, ms || 0));

test('журнал отмен по-прежнему предлагает отменить действие, о котором никто не сказал', async () => {
  const env = setup();
  await settle(20); // первое чтение: последнее действие №10
  env.srv.lastAction = 11; // правка из другой вкладки
  await env.refreshDashboardData();
  assert.equal(env.calls.toasts.length, 1);
  assert.equal(env.calls.toasts[0].action, 'Отменить');
});

test('notify: одно сообщение с кнопкой «Отменить», второго после обновления таблицы нет', async () => {
  const env = setup();
  await settle(20);
  assert.equal(typeof env.window.UndoManager.notify, 'function', 'UndoManager.notify есть');
  env.srv.lastAction = 11;
  env.window.UndoManager.notify('Статус «sold»: изменено 3', 'success');
  await env.refreshDashboardData();
  assert.equal(env.calls.toasts.length, 1, 'сообщений: ' + JSON.stringify(env.calls.toasts));
  assert.equal(env.calls.toasts[0].msg, 'Статус «sold»: изменено 3');
  assert.equal(env.calls.toasts[0].action, 'Отменить', 'кнопка отмены — в том же сообщении');
  // Следующее действие, о котором никто не сказал, снова предлагается
  env.srv.lastAction = 12;
  await env.refreshDashboardData();
  assert.equal(env.calls.toasts.length, 2, 'предупреждение действует на одно действие, не навсегда');
});

test('claim: окно сказало о действии у себя — журнал отмен молчит', async () => {
  const env = setup();
  await settle(20);
  assert.equal(typeof env.window.UndoManager.claim, 'function', 'UndoManager.claim есть');
  env.window.UndoManager.claim();
  env.srv.lastAction = 11;
  await env.refreshDashboardData();
  assert.equal(env.calls.toasts.length, 0);
});

test('окно «Изменить статус»: под полем нет «Изменится N → …» и «Сейчас: …»', async () => {
  const env = setup({ modals: true });
  await settle(20);
  env.window.DashboardModals.initStatusModal();
  env.els('statusInput').value = 'sold';
  await env.els('changeStatusSelected').fire('click');
  await settle(60);
  const shown = ['statusPreviewHead', 'statusPreviewFrom', 'statusPreviewMeta'].map((id) => env.els(id).textContent).join(' | ');
  assert.doesNotMatch(shown, /Изменится|→|Сейчас:/, 'под полем: «' + shown + '»');
  assert.equal(env.els('statusPreview').hidden, true, 'когда менять есть что — блока под полем нет вовсе');
  assert.equal(env.els('applyStatusBtn').disabled, false);
});

test('окно «Изменить статус»: менять нечего — одна строка, «Применить» выключена', async () => {
  const env = setup({ modals: true, preview: { change: 0, already: 3, missing: 0, from: [], fingerprint: 'fp' } });
  await settle(20);
  env.window.DashboardModals.initStatusModal();
  env.els('statusInput').value = 'sold';
  await env.els('changeStatusSelected').fire('click');
  await settle(60);
  assert.equal(env.els('statusPreview').hidden, false);
  assert.match(env.els('statusPreviewHead').textContent, /Менять нечего — все найденные уже в «sold»/);
  assert.equal(env.els('applyStatusBtn').disabled, true);
});

test('окно «Изменить статус»: после «Применить» — одно сообщение, с кнопкой «Отменить»', async () => {
  const env = setup({ modals: true });
  await settle(20);
  env.window.DashboardModals.initStatusModal();
  env.els('statusInput').value = 'sold';
  await env.els('changeStatusSelected').fire('click');
  await settle(60);
  await env.els('applyStatusBtn').fire('click');
  await settle(60);
  assert.equal(env.calls.toasts.length, 1, 'сообщений: ' + JSON.stringify(env.calls.toasts));
  assert.match(env.calls.toasts[0].msg, /Статус «sold»: изменено 3/);
  assert.equal(env.calls.toasts[0].action, 'Отменить');
});

test('после отмены журнал не предлагает отменить ПРЕДЫДУЩЕЕ действие', async () => {
  // Стенд 07.12.2026: «Отменить» в сообщении об удалении → «Отменено
  // изменений: 2» и следом «Можно отменить: Массовый перенос…» — про
  // действие, сделанное раньше. Последним отменяемым после отмены
  // становится прежнее действие, и журнал принимал смену номера за новое.
  const env = setup();
  await settle(20);
  env.srv.lastAction = 11; // своё действие
  env.window.UndoManager.notify('В корзину: 2', 'success');
  await env.refreshDashboardData();
  assert.equal(env.calls.toasts.length, 1);
  env.srv.lastAction = 10; // №11 отменили — последним стало прежнее №10
  await env.refreshDashboardData();
  assert.equal(env.calls.toasts.length, 1, 'сообщений: ' + JSON.stringify(env.calls.toasts));
  // А по-настоящему новое (№12) снова предлагается
  env.srv.lastAction = 12;
  await env.refreshDashboardData();
  assert.equal(env.calls.toasts.length, 2);
});

test('при навигации не запрашиваем журнал заново, обновление после записи остаётся немедленным', async () => {
  const env = setup();
  await settle(20);
  env.srv.lastAction = 11;
  env.calls.subs.forEach(fn => fn({ applied: true, navigation: true }));
  await settle(20);
  assert.equal(env.calls.toasts.length, 0);
  await env.refreshDashboardData();
  assert.equal(env.calls.toasts.length, 1);
});
