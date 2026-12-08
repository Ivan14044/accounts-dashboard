/**
 * Панель выбранных и кнопка «Наверх» уступают место раскрытому выпадающему
 * списку.
 *
 * Панель выбранных («Сбросить», «Статус», «Поле», «CSV», «Удалить») — fixed
 * у нижнего края: на телефоне во всю ширину над вкладками (core-touch.css,
 * раздел 6), от 1200px — стеклянная «таблетка» внизу посередине
 * (core-mac.css). Выпадающие списки фильтров живут внутри #filtersBody, а у
 * него `contain: layout` (core-plugins.css) — это свой слой, и любой z-index
 * списка внутри него ниже панели (1035 на телефоне, 1030 на широком экране).
 * Поднять список над панелью нельзя ничем.
 *
 * Что было (стенд 08.12.2026, отмечено 3 строки): на 390×844 панель
 * (610–778px) закрывала низ каждого из пяти списков фильтров — «Статус» на
 * 168px, «Гео» на 135px, остальные на 21–63px; щелчок в эту часть списка
 * попадал в панель. На широком экране то же при низком экране или списке у
 * нижнего края: 1280×720 — «Статус» на 52px, 1440×900 — «Гео» на 22px.
 *
 * Что делает модуль: когда раскрытый список ложится на панель, панель
 * уезжает вниз — тот же уход, что без выбора (класс is-yielding, правила
 * рядом с body.has-selection в core-touch.css и core-mac.css). Все списки
 * закрылись — панель возвращается. Отметка строк не трогается.
 *
 * Кнопка «Наверх» (#scrollToTop, круглая, fixed в правом нижнем углу; на
 * телефоне — над вкладками) лежит поверх списков по той же причине. Стенд
 * 08.12.2026, 390×844: раскрытый у низа экрана «Status RK» — кнопка
 * закрывала число у последней строки («Не указано»), то же у «Гео» на
 * 375×667. Уходит так же — классом is-yielding (правило рядом с
 * .scroll-to-top.show в templates/dashboard.php). Её место меряется, даже
 * пока она спрятана: она появляется по прокрутке (auto-refresh.js), а
 * прокрутка бывает и из-за самого списка (подгонка по месту,
 * filter-menu-fit.js).
 *
 * Чего здесь нет, нарочно:
 *  - список, который панель не задевает, панель не двигает: на широком
 *    экране «таблетка» почти никогда не мешает, и ездить на каждый щелчок
 *    по фильтру ей незачем;
 *  - ушедшая панель не возвращается, пока открыт хоть один список, даже если
 *    его прокрутили выше неё: иначе при прокрутке она бы выезжала и уезжала
 *    на каждом шаге;
 *  - от 768 до 1199px панель — обычный ряд над таблицей (не fixed) и никому
 *    не мешает, поэтому модуль её не трогает;
 *  - списки не из Bootstrap (выбор статуса в окнах, меню колонки) сюда не
 *    входят: окна лежат выше панели, колонка — в стороне.
 *
 * Почему проверка не в момент shown.bs.dropdown, а следующей задачей:
 * Bootstrap шлёт shown сразу после создания Popper, а Popper расставляет
 * список микрозадачей позже — в обработчике shown список ещё не на месте.
 * Плюс список «выпрыгивает» (mac-pop-in: scale .96 и сдвиг на 4px, 0,22с) —
 * поэтому проверка повторяется по animationend. requestAnimationFrame не
 * годится: в скрытой вкладке кадров нет, и панель так и лежала бы на списке.
 *
 * Стережёт tests/selection-dock.test.cjs, правила — tests/test_toolbar_dock.php.
 */
(function () {
  'use strict';

  var DOCK = '.toolbar-row--selection';
  var OPEN_MENUS = '.dropdown-menu.show';
  var YIELD = 'is-yielding';
  /** Список, кончившийся ближе 8px к панели, на глаз уже «лежит» на ней. */
  var GAP = 8;

  var TOP_BUTTON = '#scrollToTop';

  var dock = null;
  var topBtn = null;
  var started = false;
  var timer = 0;
  var watching = false;

  /**
   * Пересекаются ли два прямоугольника. Панель раздувается на gap сверху и
   * снизу. Касание по краю без зазора — не пересечение.
   *
   * @param {{left:number,right:number,top:number,bottom:number}} menu
   * @param {{left:number,right:number,top:number,bottom:number}} bar
   * @param {number} [gap]
   * @returns {boolean}
   */
  function overlaps(menu, bar, gap) {
    var g = gap || 0;
    return menu.right > bar.left && menu.left < bar.right &&
      menu.bottom > bar.top - g && menu.top < bar.bottom + g;
  }

  /**
   * Должна ли панель уйти: хоть один из раскрытых списков на ней.
   *
   * @param {Array<Object>} menuRects прямоугольники раскрытых списков
   * @param {Object} barRect прямоугольник панели на её обычном месте
   * @returns {boolean}
   */
  function shouldYield(menuRects, barRect) {
    for (var i = 0; i < menuRects.length; i++) {
      var r = menuRects[i];
      if (r.width > 0 && r.height > 0 && overlaps(r, barRect, GAP)) return true;
    }
    return false;
  }

  /** Панель сейчас на экране и плавает (телефон или от 1200px). */
  function dockFloats() {
    if (!document.body.classList.contains('has-selection')) return false;
    var cs = window.getComputedStyle(dock);
    return cs.position === 'fixed' && cs.visibility !== 'hidden';
  }

  function watch(on) {
    if (on === watching) return;
    watching = on;
    var fn = on ? 'addEventListener' : 'removeEventListener';
    window[fn]('scroll', schedule, { passive: true });
    window[fn]('resize', schedule, { passive: true });
  }

  function release() {
    if (dock) dock.classList.remove(YIELD);
    if (topBtn) topBtn.classList.remove(YIELD);
    watch(false);
  }

  /** Прямоугольник есть на экране (у пустого места ширина или высота 0). */
  function hasBox(r) {
    return r.width > 0 && r.height > 0;
  }

  function update() {
    timer = 0;
    var menus = document.querySelectorAll(OPEN_MENUS);
    if (!menus.length) {
      release();
      return;
    }
    watch(true);
    var rects = null;
    function menuRects() {
      if (!rects) {
        rects = [];
        for (var i = 0; i < menus.length; i++) rects.push(menus[i].getBoundingClientRect());
      }
      return rects;
    }
    if (dock && !dock.classList.contains(YIELD) && dockFloats()) {
      var bar = dock.getBoundingClientRect();
      if (hasBox(bar) && shouldYield(menuRects(), bar)) dock.classList.add(YIELD);
    }
    if (topBtn && !topBtn.classList.contains(YIELD)) {
      var btn = topBtn.getBoundingClientRect();
      if (hasBox(btn) && shouldYield(menuRects(), btn)) topBtn.classList.add(YIELD);
    }
  }

  function schedule() {
    if (!timer) timer = window.setTimeout(update, 0);
  }

  function onAnimationEnd(e) {
    var t = e.target;
    if (t && t.classList && t.classList.contains('dropdown-menu')) schedule();
  }

  /**
   * Начать следить за выпадающими списками. Без панели и без кнопки
   * «Наверх» на странице ничего не делает; повторный вызов тоже.
   */
  function init() {
    if (started) return;
    dock = document.querySelector(DOCK);
    topBtn = document.querySelector(TOP_BUTTON);
    if (!dock && !topBtn) return;
    started = true;
    document.addEventListener('shown.bs.dropdown', schedule);
    document.addEventListener('hidden.bs.dropdown', schedule);
    document.addEventListener('animationend', onAnimationEnd);
  }

  window.DashboardSelectionDock = {
    init: init,
    logic: { overlaps: overlaps, shouldYield: shouldYield, GAP: GAP }
  };
})();
