/**
 * Свои окна вопросов вместо системных (assets/js/modules/dialogs.js).
 *
 * Запуск: node --test tests/dialogs.test.cjs
 *
 * Здесь проверяется только то, что можно проверить без браузера:
 *   - модуль при загрузке не трогает страницу и объявляет window.DashboardDialogs;
 *   - запасной путь: в браузере без <dialog> вопрос всё равно задаётся
 *     (системным окошком) и ответ доходит до вызывающего кода. Сломать его
 *     незаметно легко: в современном браузере он не выполняется никогда;
 *   - само окно собирается только из текста и отвечает на кнопки, Esc и
 *     щелчок по затемнению — на подставной странице.
 *
 * Как окно выглядит, куда встаёт фокус и как оно ведёт себя поверх открытого
 * окна панели — проверяется на стенде в браузере; что системных вызовов в
 * скриптах не осталось — tests/test_app_dialogs.php.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const SOURCE = 'assets/js/modules/dialogs.js';

/** Загрузить модуль в чистом окружении с заданными window и document. */
function load(win, doc) {
  const ctx = vm.createContext({ window: win, document: doc, console });
  vm.runInContext(fs.readFileSync(SOURCE, 'utf8'), ctx);
  assert.ok(win.DashboardDialogs, 'модуль должен объявить window.DashboardDialogs');
  return win.DashboardDialogs;
}

/** Браузер без <dialog>: системные окошки записывают, что у них спросили. */
function oldBrowser(answers) {
  const asked = [];
  const win = {
    confirm(text) { asked.push(['confirm', text]); return answers.confirm; },
    prompt(text, value) { asked.push(['prompt', text, value]); return answers.prompt; },
    alert(text) { asked.push(['alert', text]); }
  };
  return { api: load(win, { body: {} }), asked };
}

test('загрузка: модуль не трогает страницу, пока его не позвали', () => {
  // document без единого метода: любое обращение к нему при загрузке упало бы
  const api = load({}, {});
  assert.deepEqual(Object.keys(api).sort(), ['alert', 'confirm', 'isOpen', 'prompt']);
  assert.equal(api.isOpen(), false);
});

test('запасной путь: confirm спрашивает системным окошком и возвращает его ответ', async () => {
  const yes = oldBrowser({ confirm: true });
  assert.equal(await yes.api.confirm({ title: 'Удалить?', message: 'Нельзя отменить.' }), true);
  assert.deepEqual(yes.asked, [['confirm', 'Удалить?\n\nНельзя отменить.']]);

  const no = oldBrowser({ confirm: false });
  assert.equal(await no.api.confirm('Удалить?'), false, 'строка вместо объекта — это заголовок');
  assert.deepEqual(no.asked, [['confirm', 'Удалить?']]);
});

test('запасной путь: prompt возвращает введённое, а при отмене — null', async () => {
  const typed = oldBrowser({ prompt: 'Мой фильтр' });
  assert.equal(await typed.api.prompt({ title: 'Сохранить фильтр', value: 'старое' }), 'Мой фильтр');
  assert.deepEqual(typed.asked, [['prompt', 'Сохранить фильтр', 'старое']]);

  const cancelled = oldBrowser({ prompt: null });
  assert.equal(await cancelled.api.prompt({ label: 'Название' }), null);
  assert.deepEqual(cancelled.asked, [['prompt', 'Название', '']], 'без заголовка в вопрос идёт подпись поля');
});

test('запасной путь: alert показывает текст и ничего не возвращает', async () => {
  const b = oldBrowser({});
  assert.equal(await b.api.alert({ title: 'Ошибка', message: 'Не вышло' }), undefined);
  assert.deepEqual(b.asked, [['alert', 'Ошибка\n\nНе вышло']]);
});

// ── Подставная страница: ровно то, чем пользуется модуль ────────────────────

/** Узел разметки: запоминает детей, обработчики и текст; innerHTML запрещён. */
function fakeNode(tag) {
  const handlers = {};
  const node = {
    tagName: tag.toUpperCase(), className: '', children: [], attrs: {}, textContent: '', open: false, removed: false,
    get classList() { return { contains: (c) => node.className.split(/\s+/).includes(c) }; },
    setAttribute(k, v) { node.attrs[k] = String(v); },
    getAttribute(k) { return Object.prototype.hasOwnProperty.call(node.attrs, k) ? node.attrs[k] : null; },
    appendChild(child) { node.children.push(child); child.parent = node; return child; },
    addEventListener(type, fn) { (handlers[type] = handlers[type] || []).push(fn); },
    /** Послать событие узлу; возвращает сам объект события. */
    fire(type, extra) {
      const ev = Object.assign({ type, target: node, defaultPrevented: false, stopped: false,
        preventDefault() { ev.defaultPrevented = true; }, stopPropagation() { ev.stopped = true; } }, extra || {});
      (handlers[type] || []).forEach((fn) => fn(ev));
      return ev;
    },
    remove() { node.removed = true; },
    select() { node.selected = true; },
    showModal() { node.open = true; },
    close() { node.open = false; },
    /** Все потомки с данным классом. */
    find(cls) {
      const out = [];
      (function walk(n) { n.children.forEach((c) => { if (c.className.split(/\s+/).includes(cls)) out.push(c); walk(c); }); })(node);
      return out;
    }
  };
  Object.defineProperty(node, 'innerHTML', { set() { throw new Error('innerHTML запрещён: текст вставляется только как текст'); } });
  return node;
}

/** Современный браузер: <dialog> есть. Возвращает модуль и список открытых окон. */
function modernBrowser() {
  const opened = [];
  function HTMLDialogElement() {}
  HTMLDialogElement.prototype.showModal = function () {};
  const doc = {
    body: { appendChild(n) { opened.push(n); return n; } },
    createElement: fakeNode
  };
  const win = { HTMLDialogElement, confirm() { throw new Error('системное окошко звать нельзя'); },
    prompt() { throw new Error('системное окошко звать нельзя'); }, alert() { throw new Error('системное окошко звать нельзя'); } };
  return { api: load(win, doc), opened };
}

/** Кнопки окна: [отмена, главная] (у сообщения — только главная). */
function buttons(dlg) { return dlg.find('btn'); }

test('окно: заголовок и пояснение — текстом; «да» отвечает true и убирает окно', async () => {
  const b = modernBrowser();
  const answer = b.api.confirm({ title: '<b>Удалить</b>?', message: 'строка 1\nстрока 2', confirmText: 'Удалить' });
  const dlg = b.opened[0];
  assert.equal(dlg.open, true);
  assert.equal(b.api.isOpen(), true);
  assert.equal(dlg.find('app-dialog__title')[0].textContent, '<b>Удалить</b>?', 'разметка в тексте остаётся текстом');
  assert.equal(dlg.find('app-dialog__message')[0].textContent, 'строка 1\nстрока 2');
  assert.deepEqual(buttons(dlg).map((x) => x.textContent), ['Отмена', 'Удалить']);

  dlg.find('app-dialog__sheet')[0].fire('submit');   // главная кнопка — это отправка формы
  assert.equal(await answer, true);
  assert.equal(dlg.open, false);
  assert.equal(dlg.removed, true);
  assert.equal(b.api.isOpen(), false);
});

test('окно: «Отмена», Esc и щелчок по затемнению отвечают false', async () => {
  const b = modernBrowser();

  const byButton = b.api.confirm('Удалить?');
  buttons(b.opened[0])[0].fire('click');
  assert.equal(await byButton, false);

  const byEsc = b.api.confirm('Удалить?');
  const ev = b.opened[1].fire('cancel');
  assert.equal(ev.defaultPrevented, true);
  assert.equal(await byEsc, false);

  const byBackdrop = b.api.confirm('Удалить?');
  const dlg = b.opened[2];
  dlg.fire('mousedown');   // нажали на затемнении (цель — само окно)
  dlg.fire('click');
  assert.equal(await byBackdrop, false);
});

test('окно: мышь, отпущенная за окном после выделения текста, — не отмена', async () => {
  const b = modernBrowser();
  let settled = false;
  const answer = b.api.prompt({ title: 'Название' }).then((v) => { settled = true; return v; });
  const dlg = b.opened[0];
  const input = dlg.find('app-dialog__input')[0];
  dlg.fire('mousedown', { target: input });   // нажали в поле
  dlg.fire('click');                          // отпустили на затемнении
  await Promise.resolve();
  assert.equal(settled, false, 'окно должно остаться открытым');
  assert.equal(dlg.open, true);

  input.value = 'Мой фильтр';
  dlg.find('app-dialog__sheet')[0].fire('submit');
  assert.equal(await answer, 'Мой фильтр');
});

test('окно: необратимое — красная кнопка и фокус на «Отмена»; обычное — фокус на главной', () => {
  const b = modernBrowser();
  b.api.confirm({ title: 'Удалить навсегда?', danger: true });
  const danger = b.opened[0];
  assert.ok(danger.classList.contains('is-danger'));
  assert.equal(danger.getAttribute('role'), 'alertdialog');
  const [cancel, ok] = buttons(danger);
  assert.ok(ok.className.includes('btn-danger'));
  assert.equal(cancel.getAttribute('autofocus'), '', 'случайный Enter не должен удалять');
  assert.equal(ok.getAttribute('autofocus'), null);

  b.api.confirm({ title: 'Восстановить?' });
  const [cancel2, ok2] = buttons(b.opened[1]);
  assert.equal(ok2.getAttribute('autofocus'), '');
  assert.equal(cancel2.getAttribute('autofocus'), null);
  assert.ok(ok2.className.includes('btn-primary'));
});

test('окно: клавиши не уходят из окна на страницу', () => {
  const b = modernBrowser();
  b.api.confirm('Удалить?');
  for (const type of ['keydown', 'keyup', 'keypress']) {
    assert.equal(b.opened[0].fire(type).stopped, true, type);
  }
});

test('окно: сообщение — одна кнопка, ответ undefined', async () => {
  const b = modernBrowser();
  const answer = b.api.alert({ title: 'Не удалось сохранить' });
  const dlg = b.opened[0];
  assert.deepEqual(buttons(dlg).map((x) => x.textContent), ['Понятно']);
  dlg.fire('cancel');
  assert.equal(await answer, undefined);
});

test('окно: если браузер не дал его открыть, вопрос задаётся системным окошком', async () => {
  const asked = [];
  function HTMLDialogElement() {}
  HTMLDialogElement.prototype.showModal = function () {};
  const doc = { body: { appendChild(n) { return n; } },
    createElement(tag) { const n = fakeNode(tag); n.showModal = () => { throw new Error('InvalidStateError'); }; return n; } };
  const win = { HTMLDialogElement, confirm(text) { asked.push(text); return true; } };
  const api = load(win, doc);
  assert.equal(await api.confirm('Удалить?'), true);
  assert.deepEqual(asked, ['Удалить?']);
  assert.equal(api.isOpen(), false);
});
