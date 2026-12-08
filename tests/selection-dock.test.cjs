/**
 * Панель выбранных уступает место раскрытому выпадающему списку
 * (assets/js/modules/selection-dock.js).
 *
 * Запуск: node --test tests/selection-dock.test.cjs
 *
 * Недочёт (стенд 08.12.2026, отмечено 3 строки, 390×844): панель выбранных
 * (610–778px от верха) закрывала низ каждого списка фильтров — «Статус»
 * на 168px, «Гео» на 135px; все точки пересечения доставались панели, а не
 * списку. Поднять список выше панели нельзя: фильтры — свой слой
 * (`contain: layout` у #filtersBody). Поэтому панель уходит сама.
 *
 * Тест стережёт:
 *   1) список на панели — панель уходит; список выше — остаётся;
 *   2) без отметки и там, где панель не плавает (планшет), — не трогается;
 *   3) место списка меряется не в момент shown: Popper ставит список
 *      позже, а «выпрыгивание» меняет размер до конца анимации;
 *   4) панель возвращается, только когда закрыты ВСЕ списки, и не
 *      выезжает обратно от прокрутки, пока список открыт;
 *   5) прокрутка и смена размера слушаются только при открытом списке.
 *   6) так же уходит кнопка «Наверх» — с отметкой строк и без неё.
 *
 * Поддельная страница здесь — минимум, который модуль трогает: панель,
 * <body> с классом has-selection, раскрытые .dropdown-menu.show, события
 * на document и window, setTimeout. Сам вид (уход вниз, возврат) стерегут
 * правила в tests/test_toolbar_dock.php.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const SRC = path.join(__dirname, '../assets/js/modules/selection-dock.js');

/** Прямоугольник как у getBoundingClientRect. */
function rect(left, top, right, bottom) {
  return { left, top, right, bottom, width: right - left, height: bottom - top };
}

function classList(set) {
  return {
    add(c) { set.add(c); },
    remove(c) { set.delete(c); },
    contains(c) { return set.has(c); },
    toggle(c, on) { if (on === undefined) on = !set.has(c); if (on) set.add(c); else set.delete(c); return on; },
  };
}

/**
 * Поддельная страница главной. По умолчанию — телефон 390×844: отмечены
 * строки, панель fixed над вкладками, как на стенде.
 */
function page(opts) {
  const o = Object.assign({
    selection: true,
    position: 'fixed',
    visibility: 'visible',
    dock: rect(8, 610, 382, 778),
    withDock: true,
    // Кнопка «Наверх» на стенде 390×844: 40×40 в правом нижнем углу над вкладками
    withButton: false,
    btn: rect(336, 737, 376, 777),
  }, opts);

  const timers = [];
  const docHandlers = {};
  const winHandlers = {};
  const menus = [];

  const dockCls = new Set();
  const dockEl = { classList: classList(dockCls), getBoundingClientRect: () => o.dock };
  const btnCls = new Set(['scroll-to-top']);
  const btnEl = { classList: classList(btnCls), getBoundingClientRect: () => o.btn };
  const bodyCls = new Set(o.selection ? ['has-selection'] : []);

  const document = {
    body: { classList: classList(bodyCls) },
    querySelector(sel) {
      if (sel === '.toolbar-row--selection') return o.withDock ? dockEl : null;
      if (sel === '#scrollToTop') return o.withButton ? btnEl : null;
      return null;
    },
    querySelectorAll(sel) {
      assert.equal(sel, '.dropdown-menu.show', 'модуль ищет только раскрытые списки Bootstrap');
      return menus.filter((m) => m.open).map((m) => m.el);
    },
    addEventListener(type, fn) { (docHandlers[type] = docHandlers[type] || []).push(fn); },
  };
  const window = {
    getComputedStyle(el) {
      assert.equal(el, dockEl, 'стиль меряется только у панели');
      return { position: o.position, visibility: o.visibility };
    },
    setTimeout(fn) { timers.push(fn); return timers.length; },
    addEventListener(type, fn) { (winHandlers[type] = winHandlers[type] || []).push(fn); },
    removeEventListener(type, fn) {
      winHandlers[type] = (winHandlers[type] || []).filter((f) => f !== fn);
    },
  };

  vm.runInContext(fs.readFileSync(SRC, 'utf8'), vm.createContext({ window, document }));
  const api = window.DashboardSelectionDock;
  assert.ok(api, 'модуль должен объявить window.DashboardSelectionDock');

  function fire(type, target) {
    (docHandlers[type] || []).forEach((fn) => fn({ type, target }));
  }

  return {
    api,
    opts: o,
    bodyCls,
    docHandlers,
    winHandlers,
    timers,
    /** Раскрыть список с прямоугольником r (Bootstrap: класс show и событие shown). */
    open(r) {
      const cls = new Set(['dropdown-menu', 'show']);
      const m = { r, open: true, el: null };
      m.el = { classList: classList(cls), getBoundingClientRect: () => m.r };
      menus.push(m);
      fire('shown.bs.dropdown', {});
      return m;
    },
    close(m) {
      m.open = false;
      fire('hidden.bs.dropdown', {});
    },
    fire,
    winFire(type) { (winHandlers[type] || []).slice().forEach((fn) => fn({ type })); },
    /** Выполнить отложенные задачи (setTimeout 0). */
    flush() { while (timers.length) timers.shift()(); },
    yielding() { return dockCls.has('is-yielding'); },
    btnYielding() { return btnCls.has('is-yielding'); },
  };
}

// Список «Статус» на стенде 390×844: 446–779px, панель 610–778px.
const STATUS_MENU = rect(8, 446, 382, 779);

// ── Логика пересечения ──────────────────────────────────────────────────

test('пересечение: зазор 8px считается «легло на панель», дальше — нет', () => {
  const { overlaps, GAP } = page().api.logic;
  const bar = rect(8, 610, 382, 778);
  assert.equal(GAP, 8);
  assert.equal(overlaps(rect(8, 400, 382, 602), bar, GAP), false, 'кончился ровно на 8px выше — не задевает');
  assert.equal(overlaps(rect(8, 400, 382, 603), bar, GAP), true, 'ближе 8px — задевает');
  assert.equal(overlaps(STATUS_MENU, bar, GAP), true);
  assert.equal(overlaps(rect(400, 446, 600, 779), bar, GAP), false, 'сбоку от панели — не задевает');
});

test('пустой (нулевой) список панель не двигает', () => {
  const { shouldYield } = page().api.logic;
  assert.equal(shouldYield([rect(8, 700, 8, 700)], rect(8, 610, 382, 778)), false);
  assert.equal(shouldYield([], rect(8, 610, 382, 778)), false);
});

// ── Телефон ─────────────────────────────────────────────────────────────

test('список «Статус» на панели — панель уходит', () => {
  const p = page();
  p.api.init();
  p.open(STATUS_MENU);
  p.flush();
  assert.equal(p.yielding(), true);
});

test('список выше панели — панель на месте', () => {
  const p = page();
  p.api.init();
  p.open(rect(8, 300, 382, 560));
  p.flush();
  assert.equal(p.yielding(), false);
});

test('без отмеченных строк панель не трогается', () => {
  const p = page({ selection: false });
  p.api.init();
  p.open(STATUS_MENU);
  p.flush();
  assert.equal(p.yielding(), false);
});

test('планшет: панель — обычный ряд (не fixed), её не трогаем', () => {
  const p = page({ position: 'static', dock: rect(49, 610, 975, 657) });
  p.api.init();
  p.open(rect(49, 446, 400, 779));
  p.flush();
  assert.equal(p.yielding(), false);
});

test('панель уже спрятана (клавиатура на экране) — класс не ставится', () => {
  const p = page({ visibility: 'hidden' });
  p.api.init();
  p.open(STATUS_MENU);
  p.flush();
  assert.equal(p.yielding(), false);
});

// ── Когда меряется место списка ─────────────────────────────────────────

test('место меряется не в shown: Popper ставит список позже', () => {
  const p = page();
  p.api.init();
  // В момент shown список ещё в начальной точке (Popper не успел)…
  const m = p.open(rect(8, 0, 382, 333));
  assert.equal(p.yielding(), false, 'в самом обработчике shown ничего не решается');
  // …а к следующей задаче он уже на месте и лежит на панели.
  m.r = STATUS_MENU;
  p.flush();
  assert.equal(p.yielding(), true);
});

test('после «выпрыгивания» (animationend) место меряется ещё раз', () => {
  const p = page();
  p.api.init();
  // Начало анимации: список меньше на 4% и выше на 4px — до панели не достал
  const m = p.open(rect(8, 442, 382, 596));
  p.flush();
  assert.equal(p.yielding(), false);
  // Конец анимации: настоящий размер
  m.r = rect(8, 446, 382, 606);
  p.fire('animationend', m.el);
  p.flush();
  assert.equal(p.yielding(), true);
});

test('конец чужой анимации (не списка) проверку не запускает', () => {
  const p = page();
  p.api.init();
  p.fire('animationend', { classList: classList(new Set(['stat-card'])) });
  p.fire('animationend', {});
  assert.equal(p.timers.length, 0);
});

// ── Возврат ─────────────────────────────────────────────────────────────

test('список закрыли — панель возвращается', () => {
  const p = page();
  p.api.init();
  const m = p.open(STATUS_MENU);
  p.flush();
  assert.equal(p.yielding(), true);
  p.close(m);
  p.flush();
  assert.equal(p.yielding(), false);
});

test('пока открыт хоть один список, панель не возвращается', () => {
  const p = page();
  p.api.init();
  const a = p.open(STATUS_MENU);
  const b = p.open(rect(8, 200, 382, 300));
  p.flush();
  assert.equal(p.yielding(), true);
  p.close(a);
  p.flush();
  assert.equal(p.yielding(), true, 'второй список ещё открыт');
  p.close(b);
  p.flush();
  assert.equal(p.yielding(), false);
});

test('прокрутка уводит список выше — панель не выскакивает обратно', () => {
  const p = page();
  p.api.init();
  const m = p.open(STATUS_MENU);
  p.flush();
  m.r = rect(8, 100, 382, 433);
  p.winFire('scroll');
  p.flush();
  assert.equal(p.yielding(), true);
});

test('прокрутка приводит список на панель — панель уходит', () => {
  const p = page();
  p.api.init();
  const m = p.open(rect(8, 200, 382, 533));
  p.flush();
  assert.equal(p.yielding(), false);
  m.r = STATUS_MENU;
  p.winFire('scroll');
  p.flush();
  assert.equal(p.yielding(), true);
});

// ── Подписки ────────────────────────────────────────────────────────────

test('прокрутку слушаем только пока открыт список', () => {
  const p = page();
  p.api.init();
  assert.equal((p.winHandlers.scroll || []).length, 0, 'без списка — не слушаем');
  const m = p.open(rect(8, 200, 382, 300));
  p.flush();
  assert.equal(p.winHandlers.scroll.length, 1);
  assert.equal(p.winHandlers.resize.length, 1);
  p.close(m);
  p.flush();
  assert.equal(p.winHandlers.scroll.length, 0);
  assert.equal(p.winHandlers.resize.length, 0);
});

test('много событий подряд — одна проверка', () => {
  const p = page();
  p.api.init();
  const m = p.open(rect(8, 200, 382, 300));
  p.flush();
  p.winFire('scroll');
  p.winFire('scroll');
  p.winFire('resize');
  assert.equal(p.timers.length, 1);
  p.close(m);
});

test('без панели на странице модуль ничего не слушает', () => {
  const p = page({ withDock: false });
  p.api.init();
  assert.deepEqual(Object.keys(p.docHandlers), []);
});

test('повторный init не задваивает подписки', () => {
  const p = page();
  p.api.init();
  p.api.init();
  assert.equal(p.docHandlers['shown.bs.dropdown'].length, 1);
  assert.equal(p.docHandlers['hidden.bs.dropdown'].length, 1);
  assert.equal(p.docHandlers.animationend.length, 1);
});

// ── Кнопка «Наверх» ─────────────────────────────────────────────────────
// Стенд 08.12.2026, 390×844: «Status RK», раскрытый у низа экрана (551–778px),
// — кнопка (336–376 × 737–777) закрывала число у последней строки.

test('кнопка «Наверх» под концом списка — уходит', () => {
  const p = page({ withButton: true });
  p.api.init();
  p.open(rect(8, 551, 382, 778));
  p.flush();
  assert.equal(p.btnYielding(), true);
});

test('список кончился выше кнопки — кнопка на месте', () => {
  const p = page({ withButton: true });
  p.api.init();
  p.open(rect(8, 192, 382, 420));
  p.flush();
  assert.equal(p.btnYielding(), false);
});

test('кнопка уходит и без отмеченных строк, панель при этом не трогается', () => {
  const p = page({ withButton: true, selection: false });
  p.api.init();
  p.open(rect(8, 551, 382, 778));
  p.flush();
  assert.equal(p.btnYielding(), true);
  assert.equal(p.yielding(), false);
});

test('все списки закрыли — кнопка возвращается', () => {
  const p = page({ withButton: true });
  p.api.init();
  const m = p.open(rect(8, 551, 382, 778));
  p.flush();
  assert.equal(p.btnYielding(), true);
  p.close(m);
  p.flush();
  assert.equal(p.btnYielding(), false);
});

test('на странице только кнопка, без панели — модуль всё равно следит', () => {
  const p = page({ withButton: true, withDock: false });
  p.api.init();
  assert.ok(p.docHandlers['shown.bs.dropdown'], 'подписка на раскрытие есть');
  p.open(rect(8, 551, 382, 778));
  p.flush();
  assert.equal(p.btnYielding(), true);
});
