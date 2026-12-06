/**
 * Движение строк в левой колонке (06.12.2026, по просьбе владельца:
 * закрепление и перенос статусов «без анимации как-то работает»).
 *
 * Как устроено (приём FLIP). Колонка перерисовывается как и раньше —
 * мгновенно и целиком: закреплённые собираются заново, строки переезжают по
 * папкам. Модуль оборачивает перерисовку: до неё запоминает, где на экране
 * стояла каждая строка, после — где она встала, и проигрывает путь со
 * старого места на новое. Новая копия в «Закреплённых» вылетает с места
 * своей строки в списке, открепленная — тает на месте; раскрытая
 * папка проявляет строки короткой лесенкой, у свёрнутой они тают; всё, что
 * ниже, плавно съезжает. Булавка при нажатии коротко наклоняется.
 *
 * Чего здесь сознательно НЕТ:
 *   - решений «что где стоит». Порядок, папки, закреплённые — sidebar.js и
 *     sidebar-folders.js; сюда приходит только «перерисуй вот так»;
 *   - состояния, которое зависит от кадров. Конечный вид ставит сама
 *     перерисовка, анимация только доигрывает к нему (fill: 'backwards').
 *     Не пришёл кадр — скрытая вкладка, встроенная панель проверки (см.
 *     CLAUDE.md, «браузерная панель не рисует кадры») — строки всё равно
 *     стоят на своих местах. Конца анимации никто не ждёт: тающие копии
 *     убирает таймер;
 *   - движения при поиске в колонке: там строки прячутся мгновенно, иначе
 *     каждая буква дёргала бы список;
 *   - сторонних библиотек: только встроенная анимация браузера.
 *
 * «Меньше движения». Правило из core-base.css гасит только CSS-анимации;
 * element.animate() его не слушается (замер 06.12.2026: CSS-анимация 1 с →
 * 1e-05 с, element.animate идёт полную секунду). Поэтому calm() проверяет
 * настройку системы сама — плюс режим «лёгкая панель»
 * (body.dashboard-perf-light). Тогда модуль просто перерисовывает и ничего не
 * меряет.
 *
 * Сколько двигаем. На проде в колонке ~180 статусов. Двигается только то,
 * что видно в окне прокрутки колонки до или после перерисовки, и не больше
 * MAX_ACTIONS за раз. Строка внутри уехавшего раздела или папки получает
 * только СВОЙ сдвиг относительно него — иначе она улетала бы вдвое дальше.
 *
 * Наружу: window.DashboardSidebarMotion = { around, calm, logic }.
 *   around(root, fn) — выполнить перерисовку fn() с движением; возвращает
 *   то, что вернула fn. Вложенные вызовы (relayout → refresh → renderPinned)
 *   просто перерисовывают: движение считает внешний.
 * Логику (logic.plan) гоняет tests/sidebar-motion.test.cjs без браузера,
 * подключение — tests/test_sidebar_motion_wiring.php.
 */
(function () {
  'use strict';

  var MOVE_MS = 300;
  var FLY_MS = 340;
  var ENTER_MS = 200;
  var LEAVE_MS = 160;
  var ENTER_STEP_MS = 18;
  var ENTER_MAX_STEPS = 8;
  var MAX_ACTIONS = 80;
  var MIN_SHIFT = 0.5;
  // Та же кривая, что у колонки (--mac-ease): быстрый старт, мягкая посадка, без перелёта
  var EASE = 'cubic-bezier(.16, 1, .3, 1)';
  var ANIM_ID = 'sb-motion';

  // ─── Чистая логика (её стережёт tests/sidebar-motion.test.cjs) ─────────

  function visible(r) { return !!r && r.w > 0 && r.h > 0; }

  function intersects(r, view) {
    return visible(r) && r.x < view.x + view.w && r.x + r.w > view.x &&
      r.y < view.y + view.h && r.y + r.h > view.y;
  }

  /** Откуда вылетает копия закреплённого: строка того же статуса в списке. */
  function partnerOf(key) {
    return key.indexOf('p:') === 0 ? 'r:' + key.slice(2) : null;
  }

  function isSection(key) { return key.indexOf('s:') === 0; }

  /**
   * Что сыграть после перерисовки.
   * @param {Object<string, {x,y,w,h,parent:?string}>} before места до
   * @param {Array<{key,x,y,w,h,parent:?string}>} after места после, в порядке документа
   *        (родитель раньше детей); parent — ближайший предок со своим ключом
   * @param {{x,y,w,h}} view видимая часть колонки
   * @return {Array<{type:'move',key,dx,dy,lift?}|{type:'enter',key,delay,from?:{dx,dy},lift?}|{type:'leave',key}>}
   *   dx/dy у move и from — откуда строка стартует относительно нового места
   *   (за вычетом того, что уже даёт сдвиг предка); lift — лететь
   *   приподнятой карточкой поверх соседей.
   */
  function plan(before, after, view) {
    var acts = [];
    var now = {};
    // Насколько предок уже сдвинут на экране к началу анимации
    var offset = {};
    var stepsByParent = {};

    after.forEach(function (a) {
      now[a.key] = a;
      var parentOff = a.parent && offset[a.parent] ? offset[a.parent] : { dx: 0, dy: 0 };
      var b = before[a.key];
      var was = b && visible(b);
      var is = visible(a);
      offset[a.key] = parentOff;
      if (!is) return;

      if (was) {
        var seen = intersects(a, view) || intersects(b, view);
        if (!seen) return;
        var abs = { dx: b.x - a.x, dy: b.y - a.y };
        offset[a.key] = abs;
        var dx = abs.dx - parentOff.dx;
        var dy = abs.dy - parentOff.dy;
        if (Math.abs(dx) >= MIN_SHIFT || Math.abs(dy) >= MIN_SHIFT) {
          var act = { type: 'move', key: a.key, dx: dx, dy: dy };
          // Сменила место жительства (в папку, из папки) — «главная героиня»:
          // летит приподнятой карточкой поверх соседей, а не сквозь них
          if (a.key.indexOf('r:') === 0 && (b.parent || null) !== (a.parent || null)) act.lift = true;
          acts.push(act);
        }
        return;
      }

      // Появилось
      if (isSection(a.key) || !intersects(a, view)) return;
      var src = partnerOf(a.key) ? before[partnerOf(a.key)] : null;
      if (src && intersects(src, view)) {
        acts.push({ type: 'enter', key: a.key, delay: 0, lift: true, from: { dx: src.x - a.x - parentOff.dx, dy: src.y - a.y - parentOff.dy } });
        return;
      }
      var p = a.parent || '';
      var step = stepsByParent[p] || 0;
      stepsByParent[p] = step + 1;
      acts.push({ type: 'enter', key: a.key, delay: Math.min(step, ENTER_MAX_STEPS) * ENTER_STEP_MS });
    });

    // Пропало: тает только верхний уходящий — его копия везёт с собой детей.
    // Раздел не тает никогда, поэтому за его детей он не отвечает: открепили
    // последний статус — раздел «Закреплённые» спрятался, а копия строки и
    // заголовок всё равно тают каждый сам.
    Object.keys(before).forEach(function (key) {
      var b = before[key];
      if (!visible(b) || isSection(key)) return;
      if (now[key] && visible(now[key])) return;
      if (b.parent && !isSection(b.parent) && before[b.parent] && visible(before[b.parent]) &&
          !(now[b.parent] && visible(now[b.parent]))) return;
      if (!intersects(b, view)) return;
      acts.push({ type: 'leave', key: key });
    });

    return acts.slice(0, MAX_ACTIONS);
  }

  /**
   * Отпечаток раскладки: какие части есть, в каком порядке, у кого в
   * каком предке и видны ли. Места на экране в него НЕ входят — по ним
   * нельзя понять «поменялось ли», пока что-то ещё едет.
   * @param {Array<{key,parent,w,h}>} order
   */
  function signature(order) {
    return order.map(function (e) {
      return e.key + '<' + (e.parent || '') + (visible(e) ? '+' : '-');
    }).join('|');
  }

  // ─── Браузер ───────────────────────────────────────────

  /** Двигать ли что-то вообще: «меньше движения» в системе или «лёгкая панель». */
  function calm() {
    var reduce = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    var doc = typeof document !== 'undefined' ? document : window.document;
    var light = !!(doc && doc.body && doc.body.classList.contains('dashboard-perf-light'));
    return reduce || light;
  }

  function quiet() {
    var doc = typeof document !== 'undefined' ? document : window.document;
    return calm() || !doc || doc.visibilityState === 'hidden';
  }

  function rectOf(el) {
    var r = el.getBoundingClientRect();
    return { x: r.left, y: r.top, w: r.width, h: r.height };
  }

  /** Все переставляемые части колонки с ключами «что это». */
  function keyed(root) {
    var out = [];
    var add = function (el, key) { if (el) out.push({ el: el, key: key }); };
    var pinnedSection = root.querySelector('#sbPinnedSection');
    var statuses = root.querySelector('#sbStatuses');
    add(pinnedSection, 's:pinned');
    add(root.querySelector('#sbPinnedTitle'), 'h:pinned');
    Array.prototype.forEach.call(root.querySelectorAll('#sbPinned > .sb-row'), function (li) {
      add(li, 'p:' + (li.getAttribute('data-status') || ''));
    });
    add(statuses && statuses.closest('.sb-section'), 's:statuses');
    if (statuses) {
      Array.prototype.forEach.call(statuses.querySelectorAll('.sb-folder, .sb-row'), function (li) {
        add(li, li.classList.contains('sb-folder')
          ? 'f:' + (li.getAttribute('data-folder') || '')
          : 'r:' + (li.getAttribute('data-status') || ''));
      });
    }
    return out;
  }

  /** Места частей колонки: {key: {x,y,w,h,parent,el}} и тот же список по порядку. */
  function measure(root) {
    var list = keyed(root);
    var byEl = new Map();
    list.forEach(function (it) { byEl.set(it.el, it.key); });
    var map = {};
    var order = [];
    list.forEach(function (it) {
      var parent = null;
      for (var p = it.el.parentElement; p && p !== root; p = p.parentElement) {
        if (byEl.has(p)) { parent = byEl.get(p); break; }
      }
      var e = rectOf(it.el);
      e.key = it.key;
      e.parent = parent;
      e.el = it.el;
      map[it.key] = e;
      order.push(e);
    });
    return { map: map, order: order };
  }

  /** Видимая часть колонки: окно прокрутки, обрезанное краями экрана. */
  function viewOf(root) {
    var sc = root.querySelector('#sbScroll') || root;
    var r = sc.getBoundingClientRect();
    var top = Math.max(r.top, 0);
    var left = Math.max(r.left, 0);
    var bottom = Math.min(r.bottom, window.innerHeight || r.bottom);
    var right = Math.min(r.right, window.innerWidth || r.right);
    return { x: left, y: top, w: Math.max(0, right - left), h: Math.max(0, bottom - top) };
  }

  function play(el, keyframes, opts) {
    if (!el || typeof el.animate !== 'function') return null;
    try {
      var a = el.animate(keyframes, opts);
      a.id = ANIM_ID;
      return a;
    } catch (e) { return null; }
  }

  /** Остановить свои незаконченные движения: следующий замер должен видеть чистую раскладку. */
  function cancelOwn(root) {
    if (typeof root.getAnimations !== 'function') return;
    root.getAnimations({ subtree: true }).forEach(function (a) {
      if (a.id === ANIM_ID) a.cancel();
    });
  }

  var ghostTimers = [];

  function clearGhosts(root) {
    ghostTimers.forEach(function (t) { window.clearTimeout(t); });
    ghostTimers = [];
    Array.prototype.forEach.call(root.querySelectorAll('.sb-ghost'), function (g) {
      if (g.parentNode) g.parentNode.removeChild(g);
    });
  }

  function stripIds(el) {
    if (el.removeAttribute) el.removeAttribute('id');
    Array.prototype.forEach.call(el.querySelectorAll('[id]'), function (n) { n.removeAttribute('id'); });
  }

  /**
   * Копия ушедшей части на её старом месте — чтобы было чему таять. Лежит в
   * окне прокрутки колонки (там position: relative), внутри .sb-list — так
   * на неё действуют те же правила оформления, что и на настоящую строку.
   */
  function ghost(root, was) {
    var sc = root.querySelector('#sbScroll');
    if (!sc) return null;
    var node = document.contains(was.el) ? was.el.cloneNode(true) : was.el;
    stripIds(node);
    node.removeAttribute('hidden');
    var wrap = document.createElement(node.tagName === 'LI' ? 'ul' : 'div');
    wrap.className = node.tagName === 'LI' ? 'sb-list sb-ghost' : 'sb-ghost';
    wrap.setAttribute('aria-hidden', 'true');
    wrap.inert = true;
    var box = sc.getBoundingClientRect();
    var s = wrap.style;
    s.position = 'absolute';
    s.margin = '0';
    s.zIndex = '3';
    s.pointerEvents = 'none';
    s.left = (was.x - box.left + sc.scrollLeft) + 'px';
    s.top = (was.y - box.top + sc.scrollTop) + 'px';
    s.width = was.w + 'px';
    wrap.appendChild(node);
    sc.appendChild(wrap);
    return wrap;
  }

  function translate(d) { return 'translate(' + d.dx + 'px, ' + d.dy + 'px)'; }

  /**
   * Вид «приподнятой карточки» для летящей строки: сплошной фон колонки и
   * мягкая тень. Без него прозрачная строка шла сквозь соседей, и текст
   * наезжал на текст (снимок стенда 06.12.2026). Цвета — из токенов темы в
   * момент полёта, поэтому в тёмной теме карточка тёмная.
   */
  function liftLook(root) {
    var cs = window.getComputedStyle(root);
    var surface = (cs.getPropertyValue('--mac-surface') || '').trim() || '#fff';
    var sh = (cs.getPropertyValue('--mac-sh') || '').trim() || 'rgba(0, 0, 0, .17)';
    return { bg: surface, shadow: '0 10px 22px -12px ' + sh + ', 0 1px 3px ' + sh };
  }

  /**
   * Путь «из точки from в своё место» карточкой: фон и тень держатся почти
   * весь путь и уходят у самой посадки. Свойства с ключевыми кадрами у
   * браузера считаются каждое по своим кадрам, поэтому сдвиг идёт плавно от
   * начала до конца, а фон — по своим трём точкам.
   */
  function liftFrames(look, from, to) {
    return [
      { offset: 0, transform: from, backgroundColor: look.bg, boxShadow: look.shadow, borderRadius: '10px', zIndex: 3 },
      { offset: 0.88, backgroundColor: look.bg, boxShadow: look.shadow },
      { offset: 1, transform: to, backgroundColor: 'transparent', boxShadow: 'none', borderRadius: '10px', zIndex: 3 }
    ];
  }

  /** Наклон булавки у строки, чьё закрепление поменялось. */
  function tiltPins(root, before, after) {
    var was = {};
    var is = {};
    Object.keys(before).forEach(function (k) { if (k.indexOf('p:') === 0) was[k.slice(2)] = true; });
    Object.keys(after).forEach(function (k) { if (k.indexOf('p:') === 0) is[k.slice(2)] = true; });
    var changed = Object.keys(was).filter(function (s) { return !is[s]; }).map(function (s) { return [s, false]; })
      .concat(Object.keys(is).filter(function (s) { return !was[s]; }).map(function (s) { return [s, true]; }));
    changed.slice(0, 4).forEach(function (pair) {
      var row = after['r:' + pair[0]];
      var icon = row && row.el ? row.el.querySelector('.sb-pin .sb-i') : null;
      play(icon, pair[1]
        ? [{ transform: 'rotate(-40deg) scale(1.25)' }, { transform: 'none' }]
        : [{ transform: 'rotate(28deg)' }, { transform: 'none' }],
      { duration: pair[1] ? 320 : 240, easing: EASE, fill: 'backwards' });
    });
  }

  function animate(root, before, after) {
    var acts = plan(before.map, after.order, viewOf(root));
    var look = null;
    var lift = function () { return look || (look = liftLook(root)); };
    acts.forEach(function (act) {
      if (act.type === 'move') {
        play(after.map[act.key].el, act.lift
          ? liftFrames(lift(), translate(act), 'none')
          : [{ transform: translate(act) }, { transform: 'none' }],
        { duration: act.lift ? FLY_MS : MOVE_MS, easing: EASE, fill: 'backwards' });
        return;
      }
      if (act.type === 'enter') {
        var el = after.map[act.key].el;
        // У папки проявляется её строка-заголовок; тело с детьми — своими движениями
        if (act.key.indexOf('f:') === 0) el = el.querySelector('.sb-fold') || el;
        if (act.from) {
          play(el, liftFrames(lift(), translate(act.from), 'none'),
            { duration: FLY_MS, easing: EASE, fill: 'backwards' });
        } else {
          play(el, [{ transform: 'translateY(-4px)', opacity: 0 }, { transform: 'none', opacity: 1 }],
            { duration: ENTER_MS, delay: act.delay || 0, easing: EASE, fill: 'backwards' });
        }
        return;
      }
      var g = ghost(root, before.map[act.key]);
      if (!g) return;
      // Тает на месте и быстро с самого начала: на его место уже едут
      // соседи. Медленное угасание или полёт обратно в список наезжали на
      // них текстом (кадры стенда 06.12.2026). Копия временная — держит
      // последний кадр до таймера, иначе мигнула бы.
      play(g, [{ transform: 'none', opacity: 1 }, { transform: 'scale(.97)', opacity: 0 }],
        { duration: LEAVE_MS, easing: EASE, fill: 'forwards' });
      ghostTimers.push(window.setTimeout(function () {
        if (g.parentNode) g.parentNode.removeChild(g);
      }, LEAVE_MS + 80));
    });
    tiltPins(root, before.map, after.map);
  }

  var depth = 0;

  /**
   * Перерисовать колонку с движением.
   * @param {Element} root колонка (#macSidebar)
   * @param {function(): *} fn перерисовка; выполняется ровно один раз и
   *        синхронно, её ошибка не глотается
   * @return {*} то, что вернула fn
   */
  function around(root, fn) {
    if (depth > 0 || !root || quiet() || typeof root.getAnimations !== 'function') return fn();
    var before;
    try {
      // С учётом незаконченных движений — продолжим с того места, где строка видна.
      // Останавливать их будем, только если раскладка правда поменялась (settle).
      before = measure(root);
    } catch (e) {
      before = null;
    }
    var out;
    depth++;
    try {
      out = fn();
    } finally {
      depth--;
    }
    if (before) {
      try { settle(root, before); } catch (e) { /* движение — украшение, колонка уже верна */ }
    }
    return out;
  }

  /**
   * После перерисовки. Если раскладка та же (те же части, те же папки, то же
   * видно/скрыто) — идущее движение не трогаем: так бывает, когда после
   * правки папок приходит ответ сервера и колонка перерисовывается второй
   * раз точно так же. Раньше это обрывало полёт строки на середине (кадры
   * стенда 06.12.2026: строка в папку долетала без «карточки», текстом по
   * соседям). Доигрывается только то, что перерисовка заменила новыми
   * узлами (копии закреплённых): с того места, где была видна старая.
   */
  function settle(root, before) {
    var mid = measure(root);
    if (signature(before.order) === signature(mid.order)) {
      animate(root, before, mid);
      return;
    }
    clearGhosts(root);
    cancelOwn(root);
    animate(root, before, measure(root));
  }

  window.DashboardSidebarMotion = {
    around: around,
    calm: calm,
    logic: {
      plan: plan,
      signature: signature,
      MAX_ACTIONS: MAX_ACTIONS,
      ENTER_STEP_MS: ENTER_STEP_MS,
      ENTER_MAX_STEPS: ENTER_MAX_STEPS
    }
  };
})();
