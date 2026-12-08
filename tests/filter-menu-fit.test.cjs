/**
 * На телефоне списки фильтров не уходят низом под нижние вкладки
 * (assets/js/modules/filter-menu-fit.js + DashboardStatusFilter.fitBelow).
 *
 * Запуск: node --test tests/filter-menu-fit.test.cjs
 *
 * Недочёт (стенд 08.12.2026): внизу экрана телефона закреплены вкладки
 * «Аккаунты / Избранное / Корзина», а Bootstrap раскрывает список вниз до
 * края экрана и про них не знает. 390×844, кнопка на 70% высоты экрана —
 * «Статус Marketplace» под вкладками на 52px, «Status RK» на 53, «Валюта»
 * на 10; 375×667, кнопка посередине — «Гео» на 45. Подгонку раньше умел
 * только список «Статус».
 *
 * Тест стережёт:
 *   1) на телефоне список кончается над вкладками: места мало — страница
 *      прокручивается, места чуть меньше обычного — список короче;
 *   2) места хватает — ничего не меняется, страница не двигается;
 *   3) на компьютере (вкладки не закреплены внизу) ничего не меняется;
 *   4) «Статус» не трогается — его ведёт status-filter.js; списки вне
 *      фильтров — тоже;
 *   5) закрыли — высота прежняя; повторное раскрытие считается от прежней,
 *      а не от прошлой подгонки, даже если закрытие прошло незаметно.
 *
 * Числа — из замеров стенда: вкладки с 789px (390×844) и с 612px
 * (375×667), низ липкой шапки — 116px, список «Гео» — 311px содержимого
 * при потолке 300px из разметки.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const ROOT = path.join(__dirname, '..');
const read = (p) => fs.readFileSync(path.join(ROOT, p), 'utf8');

function rect(top, bottom) {
  return { left: 8, right: 382, top, bottom, width: 374, height: bottom - top };
}

/**
 * Поддельная страница. По умолчанию — телефон 390×844: вкладки закреплены
 * внизу с 789px, шапка липкая до 116px.
 */
function page(opts) {
  const o = Object.assign({
    innerHeight: 844,
    tabTop: 789,
    navPosition: 'fixed',
    headerBottom: 116,
  }, opts);

  const docHandlers = {};
  const scrolls = [];

  const nav = { getBoundingClientRect: () => rect(o.tabTop, o.tabTop + 55) };
  const header = { getBoundingClientRect: () => rect(0, o.headerBottom) };

  const document = {
    querySelector(sel) {
      if (sel === '.workspace-header > .workspace-nav') return nav;
      if (sel === '.workspace-header') return header;
      return null;
    },
    querySelectorAll() { return []; },
    addEventListener(type, fn) { (docHandlers[type] = docHandlers[type] || []).push(fn); },
    getElementById() { return null; },
  };

  const window = {
    innerHeight: o.innerHeight,
    getComputedStyle(el) {
      if (el === nav) return { position: o.navPosition };
      if (el === header) return { position: 'sticky' };
      if (el && el.__menu) return { maxHeight: el.style.maxHeight || el.__cssMax || 'none' };
      throw new Error('неожиданный замер стиля');
    },
    scrollBy(arg) { scrolls.push(arg); },
  };

  const ctx = vm.createContext({ window, document, console });
  vm.runInContext(read('assets/js/modules/constants.js'), ctx);
  vm.runInContext(read('assets/js/modules/status-filter.js'), ctx);
  vm.runInContext(read('assets/js/modules/filter-menu-fit.js'), ctx);
  const api = window.DashboardFilterMenuFit;
  assert.ok(api, 'модуль должен объявить window.DashboardFilterMenuFit');
  api.init();

  /**
   * Список с кнопкой. content — высота содержимого с отступами, рамка 2px,
   * box-sizing: border-box, как у Bootstrap.
   */
  function dropdown(d) {
    const BORDER = 2;
    const menu = {
      __menu: true,
      __cssMax: d.cssMax,
      style: { maxHeight: d.inlineMax || '' },
      get offsetHeight() {
        const cap = parseFloat(window.getComputedStyle(menu).maxHeight);
        return Math.min(d.content + BORDER, cap > 0 ? cap : Infinity);
      },
      get clientHeight() { return menu.offsetHeight - BORDER; },
      get scrollHeight() { return Math.max(d.content, menu.clientHeight); },
    };
    const parent = {
      querySelector(sel) { return sel === '.dropdown-menu' ? menu : null; },
    };
    const toggle = {
      id: d.id || '',
      parentElement: parent,
      top: d.top,
      getBoundingClientRect() { return rect(toggle.top, toggle.top + 40); },
      closest(sel) { return sel === '.filters-modern' && d.inFilters !== false ? {} : null; },
    };
    return { menu, toggle };
  }

  function fire(type, target) {
    (docHandlers[type] || []).forEach((fn) => fn({ type, target }));
  }

  return {
    api,
    scrolls,
    dropdown,
    shown(dd) { fire('shown.bs.dropdown', dd.toggle); },
    hidden(dd) { fire('hidden.bs.dropdown', dd.toggle); },
  };
}

// Списки из разметки фильтров: потолок 300px прямо в style.
const GEO = { id: 'geoDropdown', content: 311, inlineMax: '300px' };
const CURRENCY = { id: 'currencyDropdown', content: 183, inlineMax: '300px' };

test('телефон: «Гео» у нижнего края — страница прокручивается, список целиком над вкладками', () => {
  const p = page();
  const geo = p.dropdown(Object.assign({ top: 571 }, GEO));
  p.shown(geo);
  // Под кнопкой 789 − 611 − 12 = 166px: меньше 220 — прокрутить на 134,
  // чтобы влезла обычная высота 300
  assert.equal(p.scrolls.length, 1, 'страница прокручена один раз');
  assert.equal(p.scrolls[0].top, 134);
  assert.equal(p.scrolls[0].behavior, 'instant', 'без плавной прокрутки — Bootstrap ставит список сразу');
  assert.equal(geo.menu.style.maxHeight, '300px');
  // После прокрутки кнопка на 611 − 134 = 477, список до 477 + 12 + 300 = 789
  assert.ok(611 - 134 + 12 + 300 <= 789, 'конец списка — не ниже верха вкладок');
});

test('телефон: места хватает — список прежний, страница на месте', () => {
  const p = page();
  const geo = p.dropdown(Object.assign({ top: 260 }, GEO));
  p.shown(geo);
  assert.equal(p.scrolls.length, 0);
  assert.equal(geo.menu.style.maxHeight, '300px');
});

test('телефон: короткий список не растягивается до потолка и прокручивает ровно на недостающее', () => {
  const p = page();
  const cur = p.dropdown(Object.assign({ top: 571 }, CURRENCY));
  p.shown(cur);
  // Своя высота 185 (183 + рамка): под кнопкой 166 — не хватает 19px
  assert.equal(p.scrolls.length, 1);
  assert.equal(p.scrolls[0].top, 19);
  assert.equal(cur.menu.style.maxHeight, '185px');
});

test('невысокий телефон 375×667: места чуть меньше обычного — список короче, без прокрутки', () => {
  const p = page({ innerHeight: 667, tabTop: 612 });
  const geo = p.dropdown(Object.assign({ top: 314 }, GEO));
  p.shown(geo);
  // Под кнопкой 612 − 354 − 12 = 246 ≥ 220: укоротить до 246
  assert.equal(p.scrolls.length, 0);
  assert.equal(geo.menu.style.maxHeight, '246px');
});

test('компьютер: вкладки не закреплены внизу — ничего не меняется', () => {
  const p = page({ innerHeight: 900, navPosition: 'static', tabTop: 60 });
  const geo = p.dropdown(Object.assign({ top: 760 }, GEO));
  p.shown(geo);
  assert.equal(p.scrolls.length, 0);
  assert.equal(geo.menu.style.maxHeight, '300px');
});

test('«Статус» не трогается — его подгоняет status-filter.js', () => {
  const p = page();
  const st = p.dropdown({ id: 'statusDropdown', top: 571, content: 900, inlineMax: '450px' });
  p.shown(st);
  assert.equal(p.scrolls.length, 0);
  assert.equal(st.menu.style.maxHeight, '450px');
});

test('список вне фильтров не трогается', () => {
  const p = page();
  const other = p.dropdown(Object.assign({ top: 571, inFilters: false }, GEO));
  p.shown(other);
  assert.equal(p.scrolls.length, 0);
  assert.equal(other.menu.style.maxHeight, '300px');
});

test('закрыли — высота из разметки возвращается', () => {
  const p = page({ innerHeight: 667, tabTop: 612 });
  const geo = p.dropdown(Object.assign({ top: 314 }, GEO));
  p.shown(geo);
  assert.equal(geo.menu.style.maxHeight, '246px');
  p.hidden(geo);
  assert.equal(geo.menu.style.maxHeight, '300px');
});

test('повторное раскрытие считается от высоты из разметки, даже если закрытие прошло незаметно', () => {
  const p = page({ innerHeight: 667, tabTop: 612 });
  const geo = p.dropdown(Object.assign({ top: 314 }, GEO));
  p.shown(geo);
  assert.equal(geo.menu.style.maxHeight, '246px');
  // Без hidden: кнопку подняли выше, места теперь много
  geo.toggle.top = 150;
  p.shown(geo);
  assert.equal(geo.menu.style.maxHeight, '300px', 'не застрял на прошлых 246px');
});

test('«Сохранённые фильтры»: потолок из стилей телефона (70% экрана), после закрытия — снова из стилей', () => {
  const p = page();
  // 70vh на 844 — 590.8px; в style ничего нет
  const saved = p.dropdown({ top: 571, content: 640, cssMax: '590.8px' });
  p.shown(saved);
  // Своя высота 590 (потолок), под кнопкой 166: прокрутить на недостающие
  // 590 − 166 = 424 — над кнопкой до шапки места больше (571 − 116 − 12 = 443)
  assert.equal(p.scrolls.length, 1);
  assert.equal(p.scrolls[0].top, 424);
  assert.equal(saved.menu.style.maxHeight, '590px');
  p.hidden(saved);
  assert.equal(saved.menu.style.maxHeight, '', 'вернули как было — без своей высоты');
});

test('без модуля списка статусов ничего не делает и не падает', () => {
  const docHandlers = {};
  const document = {
    addEventListener(type, fn) { (docHandlers[type] = docHandlers[type] || []).push(fn); },
  };
  const window = {};
  vm.runInContext(read('assets/js/modules/filter-menu-fit.js'), vm.createContext({ window, document }));
  window.DashboardFilterMenuFit.init();
  const toggle = { id: 'geoDropdown', closest: () => ({}), parentElement: { querySelector: () => ({ style: {} }) } };
  assert.doesNotThrow(() => docHandlers['shown.bs.dropdown'].forEach((fn) => fn({ target: toggle })));
});

test('init повторно не вешает второй обработчик', () => {
  const docHandlers = {};
  const document = {
    addEventListener(type, fn) { (docHandlers[type] = docHandlers[type] || []).push(fn); },
  };
  const window = {};
  vm.runInContext(read('assets/js/modules/filter-menu-fit.js'), vm.createContext({ window, document }));
  window.DashboardFilterMenuFit.init();
  window.DashboardFilterMenuFit.init();
  assert.equal(docHandlers['shown.bs.dropdown'].length, 1);
  assert.equal(docHandlers['hidden.bs.dropdown'].length, 1);
});

test('обычная высота: меньшее из своей и потолка; без потолка — своя', () => {
  const { preferredHeight, MIN } = page().api.logic;
  assert.equal(MIN, 220, 'как MENU_MIN у списка «Статус»');
  assert.equal(preferredHeight(313, '300px'), 300);
  assert.equal(preferredHeight(185, '300px'), 185);
  assert.equal(preferredHeight(642, '590.8px'), 590, 'дробный потолок — вниз, чтобы не вылезти на пиксель');
  assert.equal(preferredHeight(184.2, '300px'), 185, 'дробная своя — вверх, чтобы не появилась прокрутка');
  assert.equal(preferredHeight(400, 'none'), 400);
  assert.equal(preferredHeight(0, '300px'), 0);
});
