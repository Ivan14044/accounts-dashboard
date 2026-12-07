/**
 * Закреплённые ячейки таблицы залипают только у строк рядом с экраном.
 *
 * Что закреплено: галочка слева и «Открыть» справа (core-tables.css), на
 * телефоне ещё номер аккаунта (core-touch.css, раздел 8). При прокрутке
 * таблицы вбок они стоят на месте.
 *
 * Почему не у всех строк. Каждая залипающая ячейка внутри прокручиваемой
 * вбок таблицы — отдельный слой у браузера, и на КАЖДОЕ наведение, щелчок и
 * прокрутку браузер заново раскладывает все слои. 200 строк × 2 ячейки —
 * 446 слоёв на страницу. Замер на стенде 07.12.2026 (200 строк, 176
 * колонок, 1707×1100, плотность 2): 4 щелчка по строкам — 483–534 мс одной
 * этой раскладки, 20 движений мыши — 433–446 мс. Строкам далеко за экраном
 * залипание не нужно — их не видно. Модуль помечает их классом is-far, а
 * core-tables.css снимает с их ячеек position: sticky: слоёв 68, раскладка
 * на тех же щелчках 101–106 мс, на наведении 94–98 мс.
 *
 * Чего здесь нет, нарочно:
 *  - строка без отметки залипает как раньше. Пока наблюдатель не ответил
 *    (первый кадр, только что перерисованные строки) всё выглядит ровно так
 *    же, как до модуля, — ошибиться можно только в сторону лишнего слоя;
 *  - без IntersectionObserver или без его scrollMargin модуль молчит:
 *    залипают все строки (см. ниже про рамку);
 *  - строка, которую убрали из таблицы, теряет is-far: виртуализация
 *    (per_page > 200) возвращает те же строки обратно, и они должны прийти
 *    закреплёнными, а не ждать ответа наблюдателя.
 *
 * Запас 1000px сверху и снизу: строка закрепляется за ~15 строк до появления.
 * Прокручивается и страница, и рамка таблицы (.table-wrap, max-height), поэтому
 * запас нужен дважды: rootMargin — вокруг экрана, scrollMargin — вокруг рамки.
 * Без второго рамка обрезает запас: на стенде 07.12.2026 строки сразу под её
 * краем ходили с is-far, и при прокрутке рамки новая строка закреплялась кадром
 * позже — у сдвинутой вбок таблицы галочка мелькала не на месте. Браузер, не
 * знающий scrollMargin, лучше оставить как было, чем с таким мельканием.
 *
 * Стережёт tests/table-pinned-rows.test.cjs.
 */
(function () {
  'use strict';

  var MARGIN = '1000px 0px';
  var io = null;

  function mark(entries) {
    for (var i = 0; i < entries.length; i++) {
      entries[i].target.classList.toggle('is-far', !entries[i].isIntersecting);
    }
  }

  function eachRow(nodes, fn) {
    for (var i = 0; i < nodes.length; i++) {
      if (nodes[i].nodeName === 'TR') fn(nodes[i]);
    }
  }

  function onRowsChanged(records) {
    for (var i = 0; i < records.length; i++) {
      eachRow(records[i].removedNodes, function (tr) {
        io.unobserve(tr);
        tr.classList.remove('is-far');
      });
      eachRow(records[i].addedNodes, function (tr) { io.observe(tr); });
    }
  }

  /**
   * Начать следить за строками #accountsTable. Повторный вызов ничего не
   * делает. Строки tbody перерисовываются целиком (обновление таблицы,
   * виртуализация) — новые подхватываются сами.
   */
  function init() {
    if (io || typeof IntersectionObserver !== 'function' || typeof MutationObserver !== 'function') return;
    if (!('scrollMargin' in IntersectionObserver.prototype)) return;
    var table = document.getElementById('accountsTable');
    var body = table && table.tBodies && table.tBodies[0];
    if (!body) return;
    io = new IntersectionObserver(mark, { rootMargin: MARGIN, scrollMargin: MARGIN });
    eachRow(body.rows, function (tr) { io.observe(tr); });
    new MutationObserver(onRowsChanged).observe(body, { childList: true });
  }

  window.DashboardPinnedRows = { init: init };
})();
