/**
 * Плавность ВНУТРИ открытых окон (06.12.2026, по просьбе владельца: «когда
 * нажимаю на статус, открывается форма, и вот этот текст „изменится 13 →
 * 100_days“ появляется резко», «переношу статусы — нет анимаций»).
 *
 * Что делает. Пока окно открыто, модуль следит за ним и сам проигрывает
 * движение там, где раньше всё прыгало:
 *   - блок, который появился (снят hidden, снят d-none, вставлен скриптом), —
 *     раскрывается по высоте и проявляется; всё, что ниже, плавно съезжает,
 *     а окно плавно растёт;
 *   - окно, которое сменило высоту по другой причине (блок спрятали,
 *     сменился шаг окна проверки), — плавно доезжает до новой высоты.
 * Сами окна про модуль не знают: ни одного вызова в dashboard-modals.js,
 * dashboard-validate.js и т.д. Поэтому новые блоки в окнах получают
 * плавность бесплатно.
 *
 * Появление и закрытие самого окна — в CSS (core-mac.css, раздел 9.2а):
 * там же «жидкое стекло» листа окна.
 *
 * Чего здесь сознательно НЕТ:
 *   - движения в первые OPEN_SETTLE_MS после открытия: окно наполняется
 *     содержимым, пока само выезжает — двойное движение выглядело бы
 *     суетой;
 *   - движения строк таблиц, списков и ленты окна проверки (у неё своё,
 *     validate-motion.js): элементы внутри [data-motion-skip], таблиц и
 *     списков пропускаются. Шаг окна ([data-motion-swap]) сам не
 *     раскрывается — сменяется целиком, и окно доезжает до его высоты; блоки
 *     ВНУТРИ шага раскрываются как обычно;
 *   - состояния, которое зависит от кадров. Конечный вид ставит сам скрипт
 *     окна (блок уже показан), анимация только доигрывает к нему
 *     (fill: 'backwards'). Не пришёл кадр — скрытая вкладка, встроенная
 *     панель проверки — блок всё равно на месте. Временный overflow снимает
 *     таймер, конца анимации никто не ждёт.
 *
 * «Меньше движения». Правило из core-base.css гасит только CSS-анимации;
 * element.animate() его не слушается. Поэтому calm() проверяет настройку
 * системы сама — плюс режим «лёгкая панель» (body.dashboard-perf-light).
 *
 * Наружу: window.DashboardWindowMotion = { init, reveal, logic }.
 * Чистая логика (logic) гоняется tests/window-motion.test.cjs без браузера.
 */
(function () {
  'use strict';

  var REVEAL_MS = 280;          // раскрытие блока
  var MORPH_MS = 240;           // окно доезжает до новой высоты
  var OPEN_SETTLE_MS = 350;     // столько после открытия окна не двигаем ничего
  var MAX_PER_BATCH = 4;        // больше блоков разом — это перерисовка, не «появился блок»
  var MAX_REVEAL_PX = 640;      // выше — только проявляем, без раскрытия по высоте
  var MIN_MORPH_PX = 8;         // мельче — не смена высоты, а дрожь вёрстки
  // Плавное замедление без перелёта — как в validate-motion.js
  var EASE_OUT = 'cubic-bezier(.2, .8, .2, 1)';

  // ─── Чистая логика ─────────────────────────────────────

  /**
   * Нужно ли проиграть появление блока.
   *
   * @param {{sinceOpenMs:number, height:number, skipped:boolean,
   *          inList:boolean, animating:boolean, batch:number}} s
   *        sinceOpenMs — сколько прошло с открытия окна;
   *        height — высота блока после показа (px);
   *        skipped — блок внутри [data-motion-skip];
   *        inList — блок — строка таблицы/списка или внутри них;
   *        animating — у блока уже идёт своя анимация;
   *        batch — сколько блоков появилось в этой же пачке изменений.
   * @return {'none'|'fade'|'expand'}
   */
  function revealMode(s) {
    if (!s || s.skipped || s.inList || s.animating) return 'none';
    if (!(s.sinceOpenMs >= OPEN_SETTLE_MS)) return 'none';
    if (!(s.batch >= 1) || s.batch > MAX_PER_BATCH) return 'none';
    if (!(s.height > 0)) return 'none';
    return s.height > MAX_REVEAL_PX ? 'fade' : 'expand';
  }

  /**
   * Нужно ли довести окно до новой высоты плавно (в обе стороны).
   *
   * @param {number} before высота листа окна до изменения
   * @param {number} after  после
   * @param {number} sinceOpenMs
   * @return {boolean}
   */
  function shouldMorph(before, after, sinceOpenMs) {
    if (!(sinceOpenMs >= OPEN_SETTLE_MS)) return false;
    if (!(before > 0) || !(after > 0)) return false;
    return Math.abs(before - after) >= MIN_MORPH_PX;
  }

  /**
   * Появился ли блок по этой записи об изменении атрибута.
   *
   * @param {string} attr  'hidden' | 'class'
   * @param {?string} oldValue прежнее значение атрибута
   * @param {{hidden:boolean, dnone:boolean}} now текущее состояние
   * @return {boolean}
   */
  function becameShown(attr, oldValue, now) {
    if (attr === 'hidden') return oldValue !== null && !now.hidden;
    if (attr === 'class') {
      var was = (' ' + (oldValue || '') + ' ').indexOf(' d-none ') !== -1;
      return was && !now.dnone;
    }
    return false;
  }

  // ─── Браузер ───────────────────────────────────────────

  /** Двигать ли что-то вообще: «меньше движения» в системе или «лёгкая панель». */
  function calm() {
    var reduce = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    var light = !!(document.body && document.body.classList.contains('dashboard-perf-light'));
    return reduce || light;
  }

  var LIST_SELECTOR = 'table, thead, tbody, tr, ul, ol, li, select, option, datalist';

  /** Временный overflow: hidden на время анимации; прежнее значение вернёт таймер. */
  function clipFor(el, ms) {
    if (el.__wmClip) clearTimeout(el.__wmClip.t);
    var prev = el.__wmClip ? el.__wmClip.prev : el.style.overflow;
    el.style.overflow = 'hidden';
    el.__wmClip = {
      prev: prev,
      t: setTimeout(function () {
        el.style.overflow = prev;
        el.__wmClip = null;
      }, ms + 60)
    };
  }

  /**
   * Проиграть появление уже показанного блока: раскрытие по высоте (вместе с
   * отступами и рамкой — иначе соседи прыгнули бы на них) и проявление.
   *
   * @param {Element} el
   * @param {'fade'|'expand'} [mode='expand']
   */
  function reveal(el, mode) {
    if (!el || typeof el.animate !== 'function' || calm()) return;
    var cs = window.getComputedStyle(el);
    if (cs.display === 'none' || cs.display === 'contents') return;
    if (mode === 'fade') {
      el.animate([{ opacity: 0 }, { opacity: 1 }], { duration: REVEAL_MS, easing: 'ease-out', fill: 'backwards' });
      return;
    }
    var h = el.getBoundingClientRect().height;
    var to = {
      height: h + 'px',
      paddingTop: cs.paddingTop,
      paddingBottom: cs.paddingBottom,
      marginTop: cs.marginTop,
      marginBottom: cs.marginBottom,
      borderTopWidth: cs.borderTopWidth,
      borderBottomWidth: cs.borderBottomWidth,
      opacity: 1
    };
    var from = {
      height: '0px',
      paddingTop: '0px',
      paddingBottom: '0px',
      marginTop: '0px',
      marginBottom: '0px',
      borderTopWidth: '0px',
      borderBottomWidth: '0px',
      opacity: 0
    };
    clipFor(el, REVEAL_MS);
    // box-sizing у проекта border-box (Bootstrap): height уже включает отступы
    el.__wmReveal = el.animate([from, to], { duration: REVEAL_MS, easing: EASE_OUT, fill: 'backwards' });
  }

  /**
   * Блок ещё раскрывается, а его содержимое уже выросло (текст расчёта
   * приходит вторым шагом). Анимация держит старую цель, и в её конце блок
   * прыгнул бы до настоящей высоты одним кадром (замер на стенде: 19 → 55px).
   * Поэтому раскрытие перецеливается: с текущей высоты к новой.
   *
   * @param {Element} el блок, у которого идёт раскрытие
   */
  function retarget(el) {
    var a = el.__wmReveal;
    if (!a || a.playState !== 'running') return;
    var now = el.getBoundingClientRect().height;
    a.cancel();
    el.__wmReveal = null;
    var h = el.getBoundingClientRect().height;
    if (Math.abs(h - now) < 1) return;
    clipFor(el, MORPH_MS);
    el.__wmReveal = el.animate([{ height: now + 'px' }, { height: h + 'px' }],
      { duration: MORPH_MS, easing: EASE_OUT, fill: 'backwards' });
  }

  /** Ближайший предок (или сам узел), у которого идёт раскрытие. */
  function revealingAncestor(node, stop) {
    var el = node && node.nodeType === 1 ? node : node && node.parentElement;
    while (el && el !== stop) {
      if (el.__wmReveal && el.__wmReveal.playState === 'running') return el;
      el = el.parentElement;
    }
    return null;
  }

  /**
   * Довести лист окна со старой высоты до новой (новая уже стоит).
   * Пока идёт анимация, высоту листа держит она, поэтому изменение
   * содержимого посреди неё ResizeObserver увидит только в конце — и тогда
   * окно продолжит с того места, где остановилось, а не прыгнет.
   */
  function morph(content, before, after) {
    if (typeof content.animate !== 'function' || calm()) return;
    clipFor(content, MORPH_MS);
    content.animate([{ height: before + 'px' }, { height: after + 'px' }],
      { duration: MORPH_MS, easing: EASE_OUT, fill: 'backwards' });
  }

  function isSkipped(el) {
    if (el.hasAttribute && el.hasAttribute('data-motion-swap')) return true;
    return !!(el.closest && el.closest('[data-motion-skip]'));
  }

  function inList(el) {
    return !!(el.matches && (el.matches(LIST_SELECTOR) || (el.parentElement && el.parentElement.closest(LIST_SELECTOR))));
  }

  function isAnimating(el) {
    return typeof el.getAnimations === 'function' && el.getAnimations().length > 0;
  }

  /** Окно открыто: следим за появлением блоков и за высотой листа. */
  function watch(modal) {
    if (modal.__wm) return;
    var openedAt = performance.now();
    var content = modal.querySelector('.modal-content');
    var lastH = content ? content.getBoundingClientRect().height : 0;
    var revealing = 0;   // пока раскрывается блок, окно растёт само — не доводим

    var mo = new MutationObserver(function (records) {
      var since = performance.now() - openedAt;
      var shown = [];
      var grown = [];
      records.forEach(function (r) {
        var ra = revealingAncestor(r.target, modal);
        if (ra && grown.indexOf(ra) === -1) grown.push(ra);
        if (r.type === 'attributes') {
          var t = r.target;
          if (becameShown(r.attributeName, r.oldValue, { hidden: t.hidden, dnone: t.classList.contains('d-none') })) shown.push(t);
        } else if (r.type === 'childList') {
          r.addedNodes.forEach(function (n) { if (n.nodeType === 1) shown.push(n); });
        }
      });
      grown.forEach(retarget);
      if (!shown.length) return;
      // Только верхние: блок внутри другого появившегося двигается вместе с ним
      var top = shown.filter(function (el, i) {
        if (shown.indexOf(el) !== i) return false;
        return !shown.some(function (o) { return o !== el && o.contains(el); });
      });
      top.forEach(function (el) {
        if (!el.isConnected || !modal.contains(el)) return;
        var h = el.getBoundingClientRect().height;
        var mode = revealMode({
          sinceOpenMs: since,
          height: h,
          skipped: isSkipped(el),
          inList: inList(el),
          animating: isAnimating(el),
          batch: top.length
        });
        if (mode === 'none') return;
        reveal(el, mode);
        revealing = performance.now() + REVEAL_MS;
      });
    });
    mo.observe(modal, {
      subtree: true,
      childList: true,
      characterData: true,
      attributes: true,
      attributeOldValue: true,
      attributeFilter: ['hidden', 'class']
    });

    var ro = null;
    if (content && typeof ResizeObserver === 'function') {
      ro = new ResizeObserver(function () {
        var h = content.getBoundingClientRect().height;
        var before = lastH;
        lastH = h;
        if (performance.now() < revealing || isAnimating(content)) return;
        if (shouldMorph(before, h, performance.now() - openedAt)) morph(content, before, h);
      });
      ro.observe(content);
    }

    modal.__wm = { mo: mo, ro: ro };
  }

  function unwatch(modal) {
    if (!modal.__wm) return;
    modal.__wm.mo.disconnect();
    if (modal.__wm.ro) modal.__wm.ro.disconnect();
    modal.__wm = null;
  }

  var started = false;

  /** Запуск один раз на страницу: события окон Bootstrap всплывают до document. */
  function init() {
    if (started || typeof MutationObserver !== 'function') return;
    started = true;
    document.addEventListener('shown.bs.modal', function (e) {
      if (e.target && e.target.classList && e.target.classList.contains('modal')) watch(e.target);
    });
    document.addEventListener('hide.bs.modal', function (e) {
      if (e.target && e.target.classList && e.target.classList.contains('modal')) unwatch(e.target);
    });
    // Окно, открытое до запуска модуля
    document.querySelectorAll('.modal.show').forEach(watch);
  }

  window.DashboardWindowMotion = {
    init: init,
    reveal: reveal,
    calm: calm,
    logic: {
      revealMode: revealMode,
      shouldMorph: shouldMorph,
      becameShown: becameShown,
      OPEN_SETTLE_MS: OPEN_SETTLE_MS,
      MAX_PER_BATCH: MAX_PER_BATCH
    }
  };
})();
