/**
 * Движение в окне «Проверка на валидность»: кольцо хода, лента последних
 * проверенных аккаунтов с рисованной галочкой/крестиком и итоговая галочка
 * с искрами (06.12.2026, по просьбе владельца). Ход — тёплым акцентом панели,
 * всё «валидное» (галочки, итог, искры, плитка группы) — зелёным --mac-ok:
 * вторая просьба владельца того же дня.
 *
 * Чего здесь сознательно НЕТ:
 *   - бизнес-логики проверки. Что проверять, как считать и куда переносить —
 *     dashboard-validate.js; сюда приходят уже готовые итоги сервера;
 *   - сторонних библиотек. Всё — SVG (pathLength + stroke-dashoffset) и
 *     встроенная анимация браузера (element.animate), canvas для искр;
 *   - состояния, которое зависит от кадров. Конечный вид (дуга, галочка,
 *     строка ленты) ставится сразу, анимация только «доигрывает» к нему из
 *     начального вида (fill: 'backwards'). Не пришёл кадр — скрытая вкладка,
 *     встроенная панель проверки (см. CLAUDE.md, «браузерная панель не рисует
 *     кадры») — человек всё равно видит итог. Конца анимации никто не ждёт:
 *     финал снимается таймером в dashboard-validate.js.
 *
 * «Меньше движения». Правило из core-base.css гасит только CSS-анимации и
 * переходы; element.animate() его не слушается. Поэтому calm() проверяет
 * настройку системы сама — плюс режим «лёгкая панель» (body.dashboard-perf-light).
 *
 * Результаты проверки приходят пачками до 1000 аккаунтов за раз
 * (BATCH_SIZE в dashboard-validate.js), а не по одному. Лента «проигрывает»
 * пришедшую пачку каскадом и держит только последние FEED_CAP строк — иначе
 * окно с проверкой 5 000 аккаунтов растянулось бы без конца.
 *
 * Та же зелёная галочка празднует и итог загрузки файла с аккаунтами
 * (marks.cheer, с 08.12.2026 по просьбе владельца: «такая же зелёная
 * галочка красивая с анимацией»; зовёт dashboard-upload.js). Движение одно
 * на оба окна — поэтому здесь, а не копией.
 *
 * Наружу: window.DashboardValidateMotion = { logic, calm, ring, feed, marks }.
 * Чистая логика (logic) гоняется tests/validate-motion.test.cjs без браузера,
 * разметку и связь с окном стережёт tests/test_validate_motion_markup.php.
 */
(function () {
  'use strict';

  var FEED_CAP = 24;          // строк в ленте (на телефоне CSS показывает последние 8)
  var CASCADE_MS = 600;       // за сколько «доигрывается» пачка целиком
  var STEP_MAX_MS = 45;       // шаг каскада на маленькой пачке
  var FINALE_MS = 1050;       // от начала финала до показа результатов

  // Пути значков. Рисуются штрихом: pathLength="1", dasharray 1, offset 1 → 0.
  var MARK_PATH = {
    valid: 'M3.5 8.5l3 3 6-7',
    invalid: 'M4.5 4.5l7 7M11.5 4.5l-7 7',
    errored: 'M4.5 8h7'
  };
  // Те же значки крупно — для центра кольца (viewBox 0 0 120 120)
  var RING_MARK_PATH = {
    valid: 'M38 62l15 15 30-33',
    invalid: 'M45 45l30 30M75 45l-30 30'
  };
  var SVG_NS = 'http://www.w3.org/2000/svg';

  // ─── Чистая логика ─────────────────────────────────────

  /**
   * Сколько дуги спрятать при длине дуги 100 (pathLength="100").
   *
   * @param {number} pct 0…100, мусор — 0
   * @return {number} 100 — пустое кольцо, 0 — полное
   */
  function ringOffset(pct) {
    var p = Number(pct);
    if (!isFinite(p)) p = 0;
    p = Math.max(0, Math.min(100, p));
    return Math.round((100 - p) * 10) / 10;
  }

  /**
   * Строки ленты для одной пачки: в порядке отправки на проверку, с итогом
   * сервера, только последние cap штук.
   *
   * Сервер отдаёт группы по отдельности, порядок внутри пачки теряется —
   * восстанавливаем его по отправленным items. Аккаунт без ответа сервера в
   * ленту не попадает: рисовать нечего. Противоречивый ответ (id в двух
   * группах) никогда не даёт галочку: «не проверен» сильнее «невалидного»,
   * «невалидный» сильнее «валидного» — сбой нельзя показать хорошим итогом.
   *
   * @param {Array<{id:number, login:string}>} batch что отправили
   * @param {{valid?:Array, invalid?:Array, errored?:Array}} res ответ /check
   * @param {number} [cap=24]
   * @return {Array<{id:number, name:string, kind:'valid'|'invalid'|'errored'}>}
   */
  function feedEntries(batch, res, cap) {
    var limit = cap === undefined ? FEED_CAP : Math.max(0, Math.floor(Number(cap) || 0));
    if (!Array.isArray(batch) || !res || typeof res !== 'object' || limit === 0) return [];
    var kindById = Object.create(null);
    var rank = { valid: 1, invalid: 2, errored: 3 };
    ['valid', 'invalid', 'errored'].forEach(function (kind) {
      (Array.isArray(res[kind]) ? res[kind] : []).forEach(function (r) {
        if (!r || r.id === undefined || r.id === null) return;
        var key = String(r.id);
        if (!kindById[key] || rank[kind] > rank[kindById[key]]) kindById[key] = kind;
      });
    });
    var out = [];
    batch.forEach(function (it) {
      if (!it || it.id === undefined || it.id === null) return;
      var kind = kindById[String(it.id)];
      if (!kind) return;
      var login = String(it.login == null ? '' : it.login).trim();
      out.push({ id: it.id, name: login !== '' ? login : '#' + it.id, kind: kind });
    });
    return out.slice(-limit);
  }

  /**
   * Что нарисовать в кольце в конце.
   *
   * @return {'valid'|'invalid'|'none'} 'none' — никого не проверили
   *   (только сбой сервиса или пропуски): финала нет, сразу итог
   */
  function finaleKind(valid, invalid) {
    var v = Math.floor(Number(valid)) || 0;
    var i = Math.floor(Number(invalid)) || 0;
    if (v > 0) return 'valid';
    if (i > 0) return 'invalid';
    return 'none';
  }

  /**
   * Задержка i-й строки каскада: вся пачка укладывается в CASCADE_MS, на
   * маленькой пачке шаг не больше STEP_MAX_MS.
   */
  function staggerDelay(i, n) {
    var count = Math.max(1, Math.floor(Number(n)) || 1);
    var step = Math.min(STEP_MAX_MS, CASCADE_MS / count);
    return Math.round(Math.max(0, Math.floor(Number(i)) || 0) * step);
  }

  var logic = {
    ringOffset: ringOffset,
    feedEntries: feedEntries,
    finaleKind: finaleKind,
    staggerDelay: staggerDelay,
    FEED_CAP: FEED_CAP
  };

  // ─── Браузер ───────────────────────────────────────────

  /** Двигать ли что-то вообще: «меньше движения» в системе или «лёгкая панель». */
  function calm() {
    var reduce = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    var light = !!(document.body && document.body.classList.contains('dashboard-perf-light'));
    return reduce || light;
  }

  /**
   * Анимация «к уже стоящему конечному виду». Конечный вид элемент обязан
   * иметь сам; здесь только путь к нему. Тихо ничего не делает, если двигать
   * нельзя или браузер не умеет element.animate.
   */
  function play(el, keyframes, opts) {
    if (!el || typeof el.animate !== 'function' || calm()) return null;
    try { return el.animate(keyframes, opts); } catch (e) { return null; }
  }

  /** Нарисовать штрих значка (path с pathLength="1") с задержкой. */
  function drawStroke(path, delay, duration) {
    return play(path, [{ strokeDashoffset: 1 }, { strokeDashoffset: 0 }], {
      duration: duration || 360, delay: delay || 0, easing: 'cubic-bezier(.65,0,.35,1)', fill: 'backwards'
    });
  }

  /**
   * SVG-значок итога: галочка, крестик или чёрточка «не проверен».
   *
   * @param {'valid'|'invalid'|'errored'} kind
   * @return {SVGSVGElement}
   */
  function markSvg(kind) {
    var k = MARK_PATH[kind] ? kind : 'errored';
    var svg = document.createElementNS(SVG_NS, 'svg');
    svg.setAttribute('class', 'vld-mark vld-mark--' + k);
    svg.setAttribute('viewBox', '0 0 16 16');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    var path = document.createElementNS(SVG_NS, 'path');
    path.setAttribute('pathLength', '1');
    path.setAttribute('d', MARK_PATH[k]);
    svg.appendChild(path);
    return svg;
  }

  // ── Кольцо ──

  var ring = {
    /**
     * Ход в процентах. Дуга — CSS-переход по stroke-dashoffset, его «меньше
     * движения» гасит само правило из core-base.css.
     */
    set: function (root, pct) {
      if (!root) return;
      var p = Math.round(Math.max(0, Math.min(100, Number(pct) || 0)));
      var arc = document.getElementById('vldRingArc');
      var label = document.getElementById('vldRingPct');
      root.classList.remove('is-busy');
      root.classList.toggle('is-empty', p === 0);
      if (arc) arc.style.strokeDashoffset = String(ringOffset(p));
      if (label) label.textContent = p + '%';
      root.setAttribute('aria-valuenow', String(p));
    },

    /** Неизвестно, сколько всего (идёт подсчёт): кольцо крутится без процента. */
    busy: function (root) {
      if (!root) return;
      var arc = document.getElementById('vldRingArc');
      var label = document.getElementById('vldRingPct');
      root.classList.add('is-busy');
      root.classList.remove('is-empty');
      if (arc) arc.style.strokeDashoffset = '72';
      if (label) label.textContent = '';
      root.removeAttribute('aria-valuenow');
    },

    /**
     * Финал: процент гаснет, в кольце рисуется галочка (или крестик, если
     * валидных нет), кольцо чуть «вздыхает», у галочки — искры.
     *
     * @param {HTMLElement} root #vldRing
     * @param {'valid'|'invalid'|'none'} kind
     * @return {number} через сколько мс показывать результаты (0 — сразу)
     */
    finale: function (root, kind) {
      if (!root || !RING_MARK_PATH[kind]) return 0;
      var mark = document.getElementById('vldRingMark');
      if (mark) mark.setAttribute('d', RING_MARK_PATH[kind]);
      ring.set(root, 100);
      root.classList.add('is-done', 'is-done--' + kind);
      if (calm()) return 0;
      var pct = document.getElementById('vldRingPct');
      play(pct, [{ opacity: 1, transform: 'scale(1)' }, { opacity: 0, transform: 'scale(.8)' }],
        { duration: 220, easing: 'ease-in', fill: 'backwards' });
      drawStroke(mark, 160, 520);
      // Плавный «вдох» без отскока: пружинящая кривая выглядела дёшево
      play(root, [{ transform: 'scale(1)' }, { transform: 'scale(1.05)' }, { transform: 'scale(1)' }],
        { duration: 480, delay: 560, easing: 'cubic-bezier(.45,0,.55,1)' });
      if (kind === 'valid') {
        var canvas = document.getElementById('vldSparks');
        sparkTimer = setTimeout(function () { sparkTimer = 0; sparks(canvas, root); }, 600);
      }
      return FINALE_MS;
    },

    /** Вернуть к началу: пустое кольцо, без значка и искр. */
    reset: function (root) {
      if (!root) return;
      root.classList.remove('is-done', 'is-done--valid', 'is-done--invalid', 'is-busy');
      if (root.getAnimations) root.getAnimations({ subtree: true }).forEach(function (a) { a.cancel(); });
      stopSparks();
      ring.set(root, 0);
    }
  };

  // ── Искры ──

  var sparkRaf = 0;
  var sparkTimer = 0;   // отложенный запуск из finale()/cheer(): окно могли закрыть раньше
  var sparkCanvas = null; // где искры сейчас летят: кольцо проверки или итог загрузки

  function clearCanvas(canvas) {
    if (!canvas || !canvas.getContext) return;
    var c = canvas.getContext('2d');
    if (c) c.clearRect(0, 0, canvas.width, canvas.height);
  }

  function stopSparks() {
    if (sparkTimer) { clearTimeout(sparkTimer); sparkTimer = 0; }
    if (sparkRaf) { cancelAnimationFrame(sparkRaf); sparkRaf = 0; }
    clearCanvas(sparkCanvas);
    clearCanvas(document.getElementById('vldSparks'));
    sparkCanvas = null;
  }

  /**
   * Короткий разлёт зелёных искр («валидный», --mac-ok) вокруг кольца (~0,9 с). Чистое
   * украшение: не дорисовалось — ничего не потеряно.
   *
   * @param {HTMLCanvasElement} canvas холст с центром там же, где root
   * @param {HTMLElement} root откуда разлетаются (и откуда берётся цвет)
   * @param {number} [radius] где рождаются искры, px от центра; без него — за
   *   краем дуги кольца проверки
   */
  function sparks(canvas, root, radius) {
    if (!canvas || !canvas.getContext || calm()) return;
    var dpr = Math.min(2, window.devicePixelRatio || 1);
    var w = canvas.clientWidth, h = canvas.clientHeight;
    if (!w || !h) return;
    canvas.width = Math.round(w * dpr);
    canvas.height = Math.round(h * dpr);
    var ctx = canvas.getContext('2d');
    if (!ctx) return;
    var css = getComputedStyle(root || canvas);
    var accent = (css.getPropertyValue('--mac-ok') || '').trim() ||
      (css.getPropertyValue('--mac-accent') || '').trim() || 'currentColor';
    // Рождаются сразу за краем кольца (радиус дуги — 50 из 120 его ширины):
    // искры прямо на дуге выглядели бусинами на кольце (стенд, 390px).
    var ringR = radius > 0 ? radius : (root ? root.clientWidth : w / 1.9) * 50 / 120 + 7;
    var cx = w / 2, cy = h / 2, ps = [];
    for (var i = 0; i < 42; i++) {
      var a = Math.random() * Math.PI * 2;
      // Скорость подобрана так, чтобы искры гасли в ~25px за краем кольца:
      // дальше их обрезает край окна (кольцо стоит у левого края).
      var sp = 1.2 + Math.random() * 1.4;
      ps.push({ x: cx + Math.cos(a) * ringR, y: cy + Math.sin(a) * ringR, vx: Math.cos(a) * sp, vy: Math.sin(a) * sp,
        r: 1.1 + Math.random() * 2, c: accent, life: 0.7 + Math.random() * 0.3 });
    }
    if (sparkRaf) { cancelAnimationFrame(sparkRaf); sparkRaf = 0; }
    if (sparkCanvas && sparkCanvas !== canvas) clearCanvas(sparkCanvas);
    sparkCanvas = canvas;
    function frame() {
      ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
      ctx.clearRect(0, 0, w, h);
      var alive = 0;
      ps.forEach(function (p) {
        p.x += p.vx; p.y += p.vy; p.vx *= 0.93; p.vy = p.vy * 0.93 + 0.05; p.life -= 0.022;
        if (p.life <= 0) return;
        alive++;
        ctx.globalAlpha = p.life;
        ctx.fillStyle = p.c;
        ctx.beginPath();
        ctx.arc(p.x, p.y, p.r, 0, Math.PI * 2);
        ctx.fill();
      });
      ctx.globalAlpha = 1;
      sparkRaf = alive ? requestAnimationFrame(frame) : 0;
      if (!alive) ctx.clearRect(0, 0, w, h);
    }
    sparkRaf = requestAnimationFrame(frame);
  }

  // ── Лента ──

  var feed = {
    /**
     * Добавить строки пачки каскадом и оставить только последние FEED_CAP.
     *
     * @param {HTMLElement} list #vldFeed
     * @param {Array} entries из logic.feedEntries
     * @return {number} через сколько мс каскад доиграет (0 — без движения)
     */
    push: function (list, entries) {
      if (!list || !Array.isArray(entries) || !entries.length) return 0;
      var n = entries.length;
      // Окно стоит по центру экрана: выросшая лента сдвигала бы его рывком.
      // Высота плавно доезжает от прежней до новой (конечная — обычная, auto).
      var before = list.offsetHeight;
      entries.forEach(function (e, i) {
        var li = document.createElement('li');
        li.className = 'vld-feed__item is-' + e.kind;
        var svg = markSvg(e.kind);
        var name = document.createElement('span');
        name.className = 'vld-feed__name';
        name.textContent = e.name;
        li.appendChild(svg);
        li.appendChild(name);
        list.appendChild(li);
        var d = staggerDelay(i, n);
        play(li, [{ opacity: 0, transform: 'translateY(6px) scale(.94)' }, { opacity: 1, transform: 'none' }],
          { duration: 320, delay: d, easing: 'cubic-bezier(.25,1,.5,1)', fill: 'backwards' });
        drawStroke(svg.firstChild, d + 110, 320);
      });
      while (list.children.length > FEED_CAP) list.removeChild(list.firstChild);
      var after = list.offsetHeight;
      if (after !== before) {
        play(list, [{ height: before + 'px' }, { height: after + 'px' }],
          { duration: 280, easing: 'cubic-bezier(.4,0,.2,1)' });
      }
      // последняя строка: задержка + появление значка (110 + 320 мс)
      return calm() ? 0 : staggerDelay(n - 1, n) + 430;
    },

    clear: function (list) {
      if (list) list.textContent = '';
    }
  };

  // ── Значки групп в итоге ──

  var marks = {
    /** Дорисовать значки групп итога (они уже стоят в разметке целиком). */
    drawIn: function (container, delay) {
      if (!container) return;
      Array.prototype.forEach.call(container.querySelectorAll('.vld-icon .vld-mark path'), function (p, i) {
        drawStroke(p, (delay || 0) + i * 120, 480);
      });
    },

    /**
     * Появление плитки «Валидные»: плитка мягко вырастает, от неё расходятся
     * две зелёные волны. Галочку внутри рисует drawIn() — его зовут рядом, с
     * той же задержкой, поэтому штрих идёт поверх растущей плитки.
     * Конечный вид плитка имеет сама; здесь только путь к нему.
     *
     * @param {HTMLElement} group #vldGroupValid
     * @param {number} [delay] мс, как у drawIn()
     */
    celebrate: function (group, delay) {
      if (!group || calm()) return;
      var d = delay || 0;
      var icon = group.querySelector('.vld-icon');
      play(icon, [{ transform: 'scale(.55)', opacity: 0 }, { transform: 'scale(1)', opacity: 1 }],
        { duration: 420, delay: Math.max(0, d - 120), easing: 'cubic-bezier(.2,.8,.2,1)', fill: 'backwards' });
      var ripple = group.querySelector('.vld-ripple');
      [0, 220].forEach(function (lag) {
        play(ripple, [{ transform: 'scale(1)', opacity: 0.9 }, { transform: 'scale(1.9)', opacity: 0 }],
          { duration: 760, delay: d + 300 + lag, easing: 'cubic-bezier(.2,.8,.2,1)' });
      });
    },

    /**
     * «Всё прошло хорошо» вне окна проверки — итог загрузки файла
     * (dashboard-upload.js, с 08.12.2026). Те же движения, что у плитки
     * «Валидные» и финала кольца: круг мягко вырастает, по нему рисуется
     * зелёная галочка, расходятся две волны и разлетаются искры.
     * Конечный вид круг и галочка имеют сами (разметка); здесь только путь к
     * нему, поэтому без кадров итог всё равно виден.
     *
     * @param {HTMLElement} badge круг: внутри .vld-mark path, .vld-ripple и
     *   canvas для искр (всё необязательно)
     * @param {number} [delay] мс до начала — окно ещё проявляется
     */
    cheer: function (badge, delay) {
      if (!badge || calm()) return;
      var d = delay || 0;
      // Без отскока, как «вдох» кольца: пружина выглядела дёшево
      play(badge, [{ transform: 'scale(.4)', opacity: 0 }, { transform: 'scale(1)', opacity: 1 }],
        { duration: 520, delay: d, easing: 'cubic-bezier(.2,.8,.2,1)', fill: 'backwards' });
      drawStroke(badge.querySelector('.vld-mark path'), d + 260, 560);
      var ripple = badge.querySelector('.vld-ripple');
      [0, 240].forEach(function (lag) {
        play(ripple, [{ transform: 'scale(1)', opacity: 0.9 }, { transform: 'scale(2.1)', opacity: 0 }],
          { duration: 820, delay: d + 520 + lag, easing: 'cubic-bezier(.2,.8,.2,1)' });
      });
      var canvas = badge.querySelector('canvas');
      if (canvas) {
        if (sparkTimer) clearTimeout(sparkTimer);
        sparkTimer = setTimeout(function () {
          sparkTimer = 0;
          sparks(canvas, badge, badge.clientWidth / 2 + 6);
        }, d + 640);
      }
    }
  };

  window.DashboardValidateMotion = {
    logic: logic,
    calm: calm,
    ring: ring,
    feed: feed,
    marks: marks
  };
})();
