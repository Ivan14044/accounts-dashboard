/**
 * На телефоне выпадающие списки фильтров не заходят под нижние вкладки.
 *
 * Внизу экрана телефона закреплена полоса разделов («Аккаунты / Избранное /
 * Корзина», core-touch.css). Bootstrap размещает список по краю экрана и про
 * эту полосу не знает: кнопка в нижней половине экрана — список
 * раскрывается вниз и уходит концом под вкладки. Стенд 08.12.2026, 390×844,
 * кнопка на 70% высоты экрана: «Статус Marketplace» под вкладками на 52px,
 * «Status RK» на 53, «Валюта» на 10; 375×667, кнопка посередине: «Гео» на 45.
 * Поднять список над вкладками нельзя: фильтры — свой слой (contain: layout
 * у #filtersBody, core-plugins.css).
 *
 * Что делает модуль: в момент раскрытия подгоняет высоту списка под место
 * до вкладок по тому же правилу, что у списка «Статус»
 * (DashboardStatusFilter.fitBelow → menuFit): места хватает — как было;
 * хватает на 220px — список чуть короче, прокручивается внутри; меньше —
 * страница сама прокручивается, чтобы кнопка поднялась. Помещаясь снизу,
 * список и не переворачивается вверх — а перевёрнутый на невысоком экране
 * мог уйти под шапку. После закрытия высота возвращается прежняя.
 *
 * Чего здесь нет, нарочно:
 *  - список «Статус» подгоняет status-filter.js сам — его здесь пропускаем;
 *  - на компьютере и планшете вкладок внизу нет, а замер 08.12.2026
 *    (1024×768, 1280×720, 1440×900, по 28 раскрытий) наездов не нашёл —
 *    там Bootstrap размещает как раньше;
 *  - списки вне блока фильтров (шапка, колонка) не трогаем: они
 *    открываются сверху экрана и до вкладок не достают.
 *
 * Почему в shown.bs.dropdown, а не в show: до shown список скрыт и его
 * настоящую высоту не измерить. Bootstrap шлёт shown синхронно, а
 * размещает список (Popper) следующей микрозадачей — то есть уже после
 * нашей прокрутки и новой высоты, в том же кадре, без мелькания.
 *
 * Стережёт tests/filter-menu-fit.test.cjs.
 */
(function () {
  'use strict';

  /** Меньше — неудобно выбирать; то же, что MENU_MIN у списка «Статус». */
  var MIN = 220;
  /** Список, который ведёт status-filter.js. */
  var OWN_TOGGLE = 'statusDropdown';

  /** Высота списка до подгонки (что стояло в style), чтобы вернуть её. */
  var saved = new WeakMap();
  var started = false;

  /**
   * Обычная высота списка: вся его высота, но не больше потолка из стилей
   * (в разметке у списков фильтров 300px, на телефоне у прочих — 70% экрана).
   *
   * @param {number} natural вся высота содержимого с рамкой, px
   * @param {string} maxHeight потолок из стилей (computed max-height)
   * @return {number}
   */
  function preferredHeight(natural, maxHeight) {
    var cap = parseFloat(maxHeight);
    var n = Math.max(0, Math.ceil(Number(natural) || 0));
    return cap > 0 ? Math.min(Math.floor(cap), n) : n;
  }

  function menuOf(toggle) {
    var parent = toggle.parentElement;
    return parent ? parent.querySelector('.dropdown-menu') : null;
  }

  function onShown(e) {
    var toggle = e.target;
    if (!toggle || typeof toggle.closest !== 'function' || toggle.id === OWN_TOGGLE) return;
    if (!toggle.closest('.filters-modern')) return;
    var sf = window.DashboardStatusFilter;
    if (!sf || typeof sf.fitBelow !== 'function' || !sf.screenBounds().tabbar) return;
    var menu = menuOf(toggle);
    if (!menu) return;
    // Потолок мерим по исходной высоте, а не по прошлой подгонке: закрытие
    // могло пройти мимо hidden (список перерисовали) — тогда список
    // навсегда остался бы коротким
    if (saved.has(menu)) menu.style.maxHeight = saved.get(menu);
    else saved.set(menu, menu.style.maxHeight);
    var natural = menu.scrollHeight + (menu.offsetHeight - menu.clientHeight);
    var preferred = preferredHeight(natural, window.getComputedStyle(menu).maxHeight);
    if (!(preferred > 0)) return;
    sf.fitBelow(toggle, menu, preferred, Math.min(preferred, MIN));
  }

  function onHidden(e) {
    var toggle = e.target;
    if (!toggle || typeof toggle.closest !== 'function') return;
    var menu = menuOf(toggle);
    if (menu && saved.has(menu)) menu.style.maxHeight = saved.get(menu);
  }

  /**
   * Начать подгонку списков фильтров. Повторный вызов ничего не делает.
   * Слушает document, поэтому подхватывает и списки, созданные позже
   * («Сохранённые фильтры» рисует saved-filters.js).
   */
  function init() {
    if (started) return;
    started = true;
    document.addEventListener('shown.bs.dropdown', onShown);
    document.addEventListener('hidden.bs.dropdown', onHidden);
  }

  window.DashboardFilterMenuFit = {
    init: init,
    logic: { preferredHeight: preferredHeight, MIN: MIN }
  };
})();
