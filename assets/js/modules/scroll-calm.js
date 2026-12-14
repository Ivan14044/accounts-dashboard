/**
 * Пока колесо крутит таблицу (или страницу), строки под неподвижной мышкой
 * не подсвечиваются и не получают панельку с кнопками.
 *
 * Жалоба владельца (14.12.2026): «когда колёсиком мышки листаю, иногда
 * какие-то мерцания». Что происходило (стенд, 200 строк, 1707×1213, Хромиум
 * с видеокартой): мышь стоит, таблица едет под ней. На каждый щелчок колеса
 * браузер переносит наведение на следующую строку — она подсвечивается, а
 * cell-actions.js вставляет в ячейку под курсором панельку «глазик /
 * карандаш / копировать»: 101 перенос за 100 щелчков. Прокрутку двигает
 * видеокарта сразу, наведение браузер пересчитывает позже, поэтому на
 * снимках подсветка с панелькой уезжает вверх вместе со «своей» строкой и
 * потом перескакивает под курсор — мелькающая полоска под мышкой. Кадров,
 * где наведение отстало от прокрутки, — 236–238 на ~1000 за прогон; из-за
 * переноса панельки кадров, не показанных вовсе, — 157–193 против 66–83 без
 * неё.
 *
 * Что делает модуль. На первую прокрутку ставит на таблицу класс
 * is-scrolling и шлёт событие dashboard:scrollcalm {calm: true}; через
 * SETTLE_MS без прокрутки — или сразу, как только мышь по-настоящему
 * сдвинулась, — снимает класс и шлёт {calm: false}. Правила подсветки строк
 * в стилях написаны с условием «:where(:not(.is-scrolling))» на таблице и во
 * время прокрутки не срабатывают; cell-actions.js по событию убирает
 * панельку, а после прокрутки ставит её в ячейку под курсором.
 *
 * Чего здесь нет, нарочно:
 *  - pointer-events: none на таблице. Первая проба так и делала: свойство
 *    наследуется всеми ~35 000 элементами таблицы, и каждое переключение
 *    стоило 49–65 мс пересчёта стилей (замер на стенде) — заминка в начале и
 *    в конце каждой прокрутки, а щелчок сразу после прокрутки уходил бы в
 *    пустоту. Класс, от которого зависят только правила наведения строк,
 *    стоит 1,1–2,3 мс, щелчки работают как раньше;
 *  - своего чтения позиций и раскладки — обработчики только ставят таймер;
 *  - работы на устройствах без мышки (hover: none) — см. init();
 *  - снятия по движению с зажатой кнопкой: тянут полосу прокрутки или
 *    выделяют текст — это продолжение прокрутки, а не «человек тянется к
 *    строке». Браузер, пока крутят колесо, движения мыши не шлёт вовсе
 *    (проверено на стенде: 20 щелчков — 0 mousemove/pointermove).
 *
 * Наружу: window.DashboardScrollCalm = { init, isCalm, logic }.
 * Стерегут tests/scroll-calm.test.cjs и tests/test_scroll_calm_wiring.php.
 */
(function () {
  'use strict';

  /** Сколько ждать после последней прокрутки. Колесо на Маке докатывает
   *  каждый щелчок плавно, щелчки при обычном вращении идут чаще 200 мс —
   *  режим держится на всю прокрутку, а не мигает между щелчками. */
  var SETTLE_MS = 200;
  var CLASS = 'is-scrolling';
  var EVENT = 'dashboard:scrollcalm';

  /**
   * Чистая логика режима, без DOM.
   *
   * @param {{settleMs: number, setTimeout: Function, clearTimeout: Function,
   *          onChange: function(boolean): void}} opts
   * @returns {{scrolled: function(): void,
   *            moved: function(number, number, number): void,
   *            isCalm: function(): boolean}}
   *   scrolled — была прокрутка (включает режим или продлевает его);
   *   moved(dx, dy, buttons) — мышь сдвинулась; снимает режим только при
   *   ненулевом сдвиге и отпущенных кнопках.
   */
  function createCalm(opts) {
    var calm = false;
    var timer = null;

    function settle() {
      if (timer !== null) {
        opts.clearTimeout(timer);
        timer = null;
      }
      if (!calm) return;
      calm = false;
      opts.onChange(false);
    }

    return {
      scrolled: function () {
        if (!calm) {
          calm = true;
          opts.onChange(true);
        }
        if (timer !== null) opts.clearTimeout(timer);
        timer = opts.setTimeout(settle, opts.settleMs);
      },
      moved: function (dx, dy, buttons) {
        if (!calm || buttons) return;
        if (dx || dy) settle();
      },
      isCalm: function () { return calm; }
    };
  }

  var state = null;

  function apply(on) {
    var table = document.getElementById('accountsTable');
    if (table) table.classList.toggle(CLASS, on);
    document.dispatchEvent(new CustomEvent(EVENT, { detail: { calm: on } }));
  }

  /**
   * Начать следить за прокруткой. Повторный вызов ничего не делает;
   * на странице без таблицы аккаунтов модуль молчит.
   */
  function init() {
    if (state) return;
    // Телефон и планшет без мышки: строки под пальцем не «наводятся», а
    // наведение от последнего касания стоит на месте и при прокрутке не
    // прыгает. Режим там только прятал бы кнопки ячейки на каждую прокрутку
    // и возвращал после — новое мелькание вместо старого.
    if (window.matchMedia && window.matchMedia('(hover: none)').matches) return;
    var wrap = document.getElementById('tableWrap');
    if (!wrap || !document.getElementById('accountsTable')) return;
    state = createCalm({
      settleMs: SETTLE_MS,
      setTimeout: function (fn, ms) { return setTimeout(fn, ms); },
      clearTimeout: function (id) { clearTimeout(id); },
      onChange: apply
    });
    var onScroll = function () { state.scrolled(); };
    wrap.addEventListener('scroll', onScroll, { passive: true });
    window.addEventListener('scroll', onScroll, { passive: true });
    document.addEventListener('pointermove', function (e) {
      state.moved(e.movementX, e.movementY, e.buttons);
    }, { passive: true });
  }

  window.DashboardScrollCalm = {
    init: init,
    isCalm: function () { return !!(state && state.isCalm()); },
    logic: { createCalm: createCalm, SETTLE_MS: SETTLE_MS, CLASS: CLASS, EVENT: EVENT }
  };
})();
