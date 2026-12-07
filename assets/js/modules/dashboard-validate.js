/**
 * dashboard-validate.js
 * Модуль проверки аккаунтов на валидность через check.fb.tools
 *
 * ВАЖНО: параллельные запросы к нашему API блокируются nginx rate limiter'ом (429).
 * Поэтому отправляем СТРОГО ОДИН запрос за раз (CONCURRENCY=1),
 * а параллельность обеспечивает бэкенд: AccountValidationService раскидывает
 * суб-батчи к check.fb.tools через curl_multi.
 *
 * BATCH_SIZE=1000 (= VALIDATE_CHECK_MAX_ITEMS) → бэкенд кладёт их в 1-2 суб-батча
 * по FB_TOOLS_BATCH_SIZE=1000 и обращается к check.fb.tools. Укрупнено после
 * живых замеров: API принимает крупные партии и не троттлит ⇒ меньше round-trip'ов.
 * Streaming прогресс: после каждого sub-batch сервер пишет в JobProgress,
 * фронт читает через polling /progress — UI движется внутри батча.
 *
 * После проверки (с 06.12.2026) переносить можно и валидные, и невалидные:
 * у каждой группы своё поле статуса и своя кнопка с числом и названием
 * группы. Перенос — всегда «сначала расчёт, потом применение» (status_update.php
 * с preview и expect), как в окне «Изменить статус»: проверка идёт долго, и
 * внешняя программа за это время успевает двигать аккаунты. «Не проверены»
 * не трогаются никогда. Чистая логика переноса — window.DashboardValidate.logic,
 * её гоняет tests/validate-move.test.cjs.
 *
 * Ход проверки (с 06.12.2026) — кольцо с процентом, два числа и лента
 * последних проверенных с галочкой/крестиком, в конце в кольце рисуется
 * итоговая галочка. Вид и движение — modules/validate-motion.js (подключён
 * раньше этого файла); здесь только «что показать», итог от анимации не
 * зависит. Разметку стережёт tests/test_validate_motion_markup.php.
 */
(function () {
  'use strict';

  // ─── Константы ─────────────────────────────────────────
  var BATCH_SIZE  = 1000;  // элементов за один /check запрос (= VALIDATE_CHECK_MAX_ITEMS)
  var CONCURRENCY = 1;     // СТРОГО 1 — иначе НАШ nginx отдаёт 429 (не внешний API)
  var PREP_LIMIT  = 2000;  // лимит prepare за одну страницу
  // Лимит id за один запрос действия = потолок сервера (Validator::validateIds).
  // Был 1000: перенос 3000 невалидных становился тремя действиями в журнале,
  // и «Отменить последнее» возвращало только последнюю тысячу. Сервер сам
  // идёт частями по 500 в одной транзакции.
  var ACTION_BATCH = 50000;

  // ─── DOM ───────────────────────────────────────────────
  var $ = function (id) { return document.getElementById(id); };

  // Перенос групп «Валидные» и «Невалидные»; создаются в init(), см. createMover().
  var movers = { valid: null, invalid: null };

  // ─── Состояние ─────────────────────────────────────────
  var state = {
    cancelled  : false,
    running    : false,
    abortCtrl  : null,
    items      : [],
    skipped    : [],
    valid      : [],
    invalid    : [],
    errors     : [],
    total      : 0,
    totalAll   : 0,
    checked    : 0,         // подтверждённый счётчик (из ответов /check)
    checkedLive: 0,         // live-счётчик из polling /progress (отстаёт на 1.5с)
    startTime  : 0,
    jobId      : '',
    pollTimer  : null,
    finaleTimer: null,      // пауза на итоговую галочку в кольце перед результатами
    feedUntil  : 0          // когда доиграет каскад ленты (Date.now()), финал — после
  };

  /** Кольцо, лента и галочки (modules/validate-motion.js); нет модуля — окно работает без них. */
  function motion() { return window.DashboardValidateMotion || null; }

  /** Два числа под подписью хода: показать/спрятать. */
  function showTally(on) {
    var el = $('vldTally');
    if (el) el.hidden = !on;
  }

  // ─── Job ID ────────────────────────────────────────────
  // Идентификатор текущей проверки. Используется для streaming прогресса:
  // /check пишет инкрементальные апдейты в server-side файл, фронт читает
  // через polling /progress — UI движется ВНУТРИ батча, а не только между.
  function newJobId() {
    if (window.crypto && typeof crypto.randomUUID === 'function') {
      return crypto.randomUUID();
    }
    // Fallback: timestamp + случайная компонента, формат [a-zA-Z0-9-]
    return 'job-' + Date.now().toString(36) + '-' +
      Math.random().toString(36).slice(2, 10);
  }

  // ─── Анимация: плавные счётчики ────────────────────────
  /**
   * Число счётчика на кадре: от start к target с замедлением к концу.
   * Прошедшее время зажато в [0, duration]: метка кадра браузера бывает
   * РАНЬШЕ момента запуска (performance.now() внутри setTimeout), и без
   * зажима первый кадр давал отрицательный ход — «-7» вместо 0 у сотни
   * валидных (снимок стенда, 06.12.2026).
   *
   * @param {number} start    исходное число
   * @param {number} target   конечное число
   * @param {number} elapsed  мс с запуска (может быть < 0 и > duration)
   * @param {number} duration длительность, мс; 0 и меньше — сразу target
   * @return {number} целое между start и target включительно
   */
  function countFrame(start, target, elapsed, duration) {
    if (!(duration > 0)) return target;
    var progress = Math.max(0, Math.min(elapsed / duration, 1));
    var ease = 1 - Math.pow(1 - progress, 3); // easeOutCubic
    return Math.round(start + (target - start) * ease);
  }

  var anim = {
    _tweens: [],

    /**
     * Плавно меняет число внутри элемента от текущего к target за duration ms
     * и пишет его по-русски («4 198», как остальные числа главной).
     * Конечное число ставится таймером, даже если браузер не нарисовал ни
     * одного кадра (скрытая вкладка, «лёгкая панель»): ход проверки длится
     * минутами, и человек часто уходит в другую вкладку — итог не должен
     * застрять на нуле до возвращения.
     */
    countTo: function (id, target, duration) {
      var el = $(id);
      if (!el) return;
      duration = duration || 400;
      target = Math.round(target);
      // Число на экране — «4 198» (fmt): цифры собираем, разделители выкидываем
      var start = parseInt(String(el.textContent).replace(/\D/g, ''), 10) || 0;
      if (start === target) return;
      var t0 = performance.now();

      // Отменяем предыдущий tween на этот элемент
      this._tweens = this._tweens.filter(function (tw) {
        if (tw.id !== id) return true;
        if (tw.raf) cancelAnimationFrame(tw.raf);
        if (tw.timer) clearTimeout(tw.timer);
        return false;
      });
      var tween = { id: id, raf: 0, timer: 0 };
      this._tweens.push(tween);

      function tick(now) {
        el.textContent = fmt(countFrame(start, target, now - t0, duration));
        tween.raf = (now - t0 < duration) ? requestAnimationFrame(tick) : 0;
      }
      tween.raf = requestAnimationFrame(tick);
      tween.timer = setTimeout(function () {
        if (tween.raf) cancelAnimationFrame(tween.raf);
        tween.raf = 0;
        el.textContent = fmt(target);
      }, duration + 50);
    },

    /** Сброс — отменяем все активные анимации */
    cancelAll: function () {
      this._tweens.forEach(function (tw) {
        if (tw.raf) cancelAnimationFrame(tw.raf);
        if (tw.timer) clearTimeout(tw.timer);
      });
      this._tweens = [];
    }
  };

  function resetState() {
    if (state.abortCtrl) { state.abortCtrl.abort(); state.abortCtrl = null; }
    if (state.pollTimer) { clearTimeout(state.pollTimer); state.pollTimer = null; }
    // Окно закрыли посреди финала (галочка в кольце) — результаты уже не
    // показываем: иначе через секунду они всплыли бы в закрытом окне.
    if (state.finaleTimer) { clearTimeout(state.finaleTimer); state.finaleTimer = null; }
    state.feedUntil = 0;
    anim.cancelAll();
    state.cancelled   = false;
    state.running     = false;
    state.abortCtrl   = null;
    state.items       = [];
    state.skipped     = [];
    state.valid       = [];
    state.invalid     = [];
    state.errors      = [];
    state.total       = 0;
    state.totalAll    = 0;
    state.checked     = 0;
    state.checkedLive = 0;
    state.startTime   = 0;
    state.jobId       = '';
  }

  /** Полный сброс всех DOM-элементов */
  function resetDOM() {
    setText('vldProgressLabel', '');
    addClass('vldEta', 'd-none');
    var M = motion();
    if (M) { M.ring.reset($('vldRing')); M.feed.clear($('vldFeed')); }
    showTally(false);
    var cancelBtn = $('vldCancelBtn');
    if (cancelBtn) cancelBtn.hidden = false;

    setText('vldResValidNum', '0');
    setText('vldResInvalidNum', '0');
    setText('vldResSkippedNum', '0');
    setText('vldResValidPct', '');
    setText('vldResInvalidPct', '');
    setWidth('vldResRatioValid', '0%');
    setWidth('vldResRatioInvalid', '0%');
    addClass('vldResSkippedCard', 'd-none');
    addClass('vldActionsBlock', 'd-none');
    addClass('vldValidActions', 'd-none');
    if (movers.valid) movers.valid.reset();
    if (movers.invalid) movers.invalid.reset();
    // Кнопка «В корзину»: если удаление ещё идёт, её вернёт сама цепочка удаления
    if (!deleting) btnLoading($('vldActionDeleteBtn'), false, DELETE_BTN_HTML);

    // Reset stepper
    setStep('count');

    var startBtn = $('vldStartBtn');
    if (startBtn) { startBtn.disabled = false; startBtn.innerHTML = '<i class="fas fa-play me-2"></i>Запустить проверку'; }
  }

  // ─── Утилиты DOM ───────────────────────────────────────
  function setText(id, t)    { var el = $(id); if (el) el.textContent = t; }
  function setWidth(id, w)   { var el = $(id); if (el) el.style.width = w; }
  function addClass(id, c)   { var el = $(id); if (el) el.classList.add(c); }
  function removeClass(id, c){ var el = $(id); if (el) el.classList.remove(c); }
  function toggle(id, c, f)  { var el = $(id); if (el) el.classList.toggle(c, f); }

  // ─── Панели с fade-эффектом ────────────────────────────
  /**
   * Не терять фокус клавиатуры внутри окна.
   *
   * Кнопка, которая на время работы стала disabled или ушла вместе со своим
   * шагом («Начать проверку» прячется вместе с первым шагом), роняет фокус на
   * <body>. Bootstrap слушает Esc на самом окне, поэтому окно после проверки
   * переставало закрываться по Esc, а Tab начинал путь заново. Так было и до
   * 06.12.2026 — проверено на прежней версии рядом на том же стенде.
   * Возвращаем фокус: на preferred, если он видим и доступен, иначе на само
   * окно (его Bootstrap и сам фокусирует при открытии). Если фокус и так в
   * окне на живом элементе — ничего не трогаем: человек может печатать в поле.
   *
   * @param {HTMLElement} [preferred]
   */
  function keepFocusInModal(preferred) {
    var modal = $('validateAccountsModal');
    if (!modal || !modal.classList.contains('show')) return;
    var a = document.activeElement;
    if (a && a !== document.body && a !== modal && modal.contains(a) && a.offsetParent !== null && !a.disabled) return;
    if (a === modal && !preferred) return;
    var target = (preferred && preferred.offsetParent !== null && !preferred.disabled) ? preferred : modal;
    try { target.focus({ preventScroll: true }); } catch (e) { target.focus(); }
  }

  function showPane(id) {
    ['vldScopePane', 'vldProgressPane', 'vldResultPane'].forEach(function (p) {
      var el = $(p);
      if (!el) return;
      if (p === id) {
        el.classList.remove('d-none');
        el.style.opacity = '0';
        el.style.transform = 'translateY(8px)';
        // Trigger reflow before transition
        void el.offsetWidth;
        el.style.transition = 'opacity .3s ease, transform .3s ease';
        el.style.opacity = '1';
        el.style.transform = 'translateY(0)';
      } else {
        el.classList.add('d-none');
        el.style.opacity = '';
        el.style.transform = '';
        el.style.transition = '';
      }
    });
    keepFocusInModal();
  }

  // ─── CSRF ──────────────────────────────────────────────
  function csrf() {
    return (window.DashboardConfig && window.DashboardConfig.csrfToken) || '';
  }

  // ─── Scope ─────────────────────────────────────────────
  function getScopeData(scope) {
    var DS = window.DashboardSelection;

    if (scope === 'selected') {
      if (DS && DS.getSelectedAllFiltered && DS.getSelectedAllFiltered()) {
        return { scope: 'filter', ids: [], query: location.search.replace(/^\?/, '') };
      }
      return { scope: 'selected', ids: DS ? Array.from(DS.getSelectedIds()) : [], query: '' };
    }
    if (scope === 'page') {
      var ids = [];
      document.querySelectorAll('.row-checkbox').forEach(function (cb) {
        var v = parseInt(cb.value, 10);
        if (Number.isFinite(v)) ids.push(v);
      });
      return { scope: 'selected', ids: ids, query: '' };
    }
    return { scope: 'filter', ids: [], query: location.search.replace(/^\?/, '') };
  }

  // ─── API ───────────────────────────────────────────────
  function apiPreview(scope, ids, query) {
    var opts = {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      body: JSON.stringify({ scope: scope, ids: ids, query: query, csrf: csrf() })
    };
    if (state.abortCtrl) opts.signal = state.abortCtrl.signal;
    return fetch(window.getTableAwareUrl('/api/accounts/validate/preview'), opts)
      .then(function (r) { return r.json(); });
  }

  function apiPrepare(scope, ids, query, offset) {
    var opts = {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      body: JSON.stringify({ scope: scope, ids: ids, query: query, limit: PREP_LIMIT, offset: offset || 0, csrf: csrf() })
    };
    if (state.abortCtrl) opts.signal = state.abortCtrl.signal;
    return fetch(window.getTableAwareUrl('/api/accounts/validate/prepare'), opts)
      .then(function (r) { return r.json(); });
  }

  function apiCheck(items, jobId) {
    var opts = {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      body: JSON.stringify({ items: items, csrf: csrf(), job_id: jobId || '' })
    };
    if (state.abortCtrl) opts.signal = state.abortCtrl.signal;
    return fetch(window.getTableAwareUrl('/api/accounts/validate/check'), opts)
      .then(function (r) { return r.json(); });
  }

  function apiProgress(jobId) {
    // Без abort signal — мы хотим чтобы polling пережил cancel и спокойно завершился
    return fetch(window.getTableAwareUrl('/api/accounts/validate/progress?job_id=' + encodeURIComponent(jobId)), {
      method: 'GET',
      headers: { 'X-Requested-With': 'XMLHttpRequest' }
    }).then(function (r) { return r.json(); });
  }

  // ─── ETA ───────────────────────────────────────────────
  function formatEta(sec) {
    if (sec < 1)  return '< 1 сек';
    if (sec < 60) return '≈ ' + Math.round(sec) + ' сек';
    var m = Math.floor(sec / 60);
    var s = Math.round(sec % 60);
    return s > 0 ? ('≈ ' + m + ' мин ' + s + ' сек') : ('≈ ' + m + ' мин');
  }

  // ─── Плавное обновление прогресса ─────────────────────
  function refreshProgress() {
    // Берём максимум из двух источников: подтверждённый счётчик (state.checked,
    // обновляется по ответу /check) и live-счётчик из polling (state.checkedLive,
    // приходит с сервера во время выполнения /check).
    // Polling никогда не покажет больше реального — мы инкрементируем счётчик
    // на каждый sub-batch только после его реального завершения.
    var done    = Math.max(state.checked, state.checkedLive);
    var total   = state.total;
    var vCount  = state.valid.length;
    var iCount  = state.invalid.length;
    var solved  = vCount + iCount;
    var pct     = total > 0 ? Math.round((done / total) * 100) : 0;

    // Процент — в центре кольца (validate-motion.js), в подписи — сколько из скольких
    // До первого счётчика кольцо крутится (setChecking): «0 %» на старте
    // выглядел бы как зависание, пока сервер проверяет первую пачку.
    var M = motion();
    if (M && done > 0) M.ring.set($('vldRing'), pct);
    // Пока не пришёл первый ответ, «Проверено 0 из 175» читалось как «стоит»
    var progressText = done > 0
      ? 'Проверено ' + fmt(done) + ' из ' + fmt(total)
      : 'Проверяю ' + fmt(total) + ' ' + accountsWord(total) + '…';
    if (state.skipped.length > 0) {
      progressText += ' (пропущено ' + fmt(state.skipped.length) + ' — нет FB ID)';
    }
    setText('vldProgressLabel', progressText);

    // Два числа — как только пришёл первый итог
    if (solved > 0) {
      showTally(true);
      setText('vldTallyValid', fmt(vCount));
      setText('vldTallyInvalid', fmt(iCount));
    }

    // ETA — начинаем показывать после 3 проверенных
    if (done >= 3 && done < total) {
      var elapsed   = (Date.now() - state.startTime) / 1000;
      var rate      = done / elapsed;
      var remaining = (total - done) / rate;
      setText('vldEta', formatEta(remaining));
      removeClass('vldEta', 'd-none');
    } else if (done >= total) {
      addClass('vldEta', 'd-none');
    }
  }

  // ─── Streaming progress polling ────────────────────────
  // Пока /check выполняется на сервере (5–15 сек на батч), без polling
  // кольцо хода стоит на месте. Сервер пишет инкрементальные апдейты в
  // JobProgress после каждого sub-batch check.fb.tools, мы их подтягиваем сюда.
  function startPolling() {
    if (state.pollTimer || !state.jobId) return;

    function tick() {
      if (!state.running || state.cancelled) {
        state.pollTimer = null;
        return;
      }
      apiProgress(state.jobId)
        .then(function (res) {
          if (!state.running || state.cancelled) return;
          if (res && res.success && typeof res.checked === 'number') {
            // Никогда не откатываемся назад — берём максимум
            if (res.checked > state.checkedLive) {
              state.checkedLive = res.checked;
              refreshProgress();
            }
          }
        })
        .catch(function () { /* polling errors не фатальны */ })
        .then(function () {
          // Reschedule только если всё ещё бежим
          if (state.running && !state.cancelled) {
            state.pollTimer = setTimeout(tick, 1500);
          } else {
            state.pollTimer = null;
          }
        });
    }

    // Первый тик через 700ms — сервер успеет начать писать прогресс
    state.pollTimer = setTimeout(tick, 700);
  }

  function stopPolling() {
    if (state.pollTimer) { clearTimeout(state.pollTimer); state.pollTimer = null; }
  }

  // ─── Worker Pool ──────────────────────────────────────
  function workerPool(items, batchSize, concurrency, taskFn) {
    var cursor = 0;

    function next() {
      if (state.cancelled || cursor >= items.length) return Promise.resolve();
      var batch = items.slice(cursor, cursor + batchSize);
      cursor += batch.length;
      return taskFn(batch).then(next);
    }

    var workers = [];
    var n = Math.min(concurrency, Math.ceil(items.length / batchSize));
    for (var i = 0; i < n; i++) workers.push(next());
    return Promise.all(workers);
  }

  // ─── Главный процесс ──────────────────────────────────
  function run() {
    var scopeEl = $('vldScopeSelect');
    var scope   = scopeEl ? scopeEl.value : 'selected';
    var data    = getScopeData(scope);

    resetState();
    resetDOM();
    state.running = true;
    state.abortCtrl = new AbortController();

    var startBtn = $('vldStartBtn');
    if (startBtn) { startBtn.disabled = true; startBtn.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i>Подготовка…'; }

    showPane('vldProgressPane');
    setPreflight();

    // ── Шаг 0: Preview (быстрый COUNT) ──
    // Сразу даёт пользователю масштаб ("Будет проверено: N аккаунтов") до тяжёлого prepare.
    // Если упадёт — flow продолжается без него (fallback на prepare).
    apiPreview(data.scope, data.ids, data.query)
      .then(function (res) {
        if (state.cancelled) return;
        if (res && res.success && typeof res.total === 'number') {
          state.totalAll = res.total;
          state.total    = res.total;
          if (res.total === 0) {
            toast('Нет записей для проверки', 'info');
            finish();
            throw new Error('__empty__');
          }
          setPreflightCount(res.total);
        }
      })
      .catch(function (err) {
        if (err && err.message === '__empty__') throw err;
        // Преview не критичен — игнорируем ошибку и идём в prepare
      })
      .then(function () {
        if (state.cancelled) { finish(); return; }
        return fetchAllPrepare(data, 0);
      })
      .then(function () {
        if (state.cancelled) { finish(); return; }

        if (state.items.length === 0) {
          var msg = state.skipped.length > 0
            ? 'Нет записей с FB ID (все ' + state.skipped.length + ' без FB ID)'
            : 'Нет записей с FB ID для проверки';
          toast(msg, 'info');
          finish();
          return;
        }

        setChecking();
        state.total     = state.items.length;
        state.startTime = Date.now();
        state.jobId     = newJobId();
        refreshProgress();
        startPolling();

        // ── Шаг 2: Check через worker pool ──
        return workerPool(state.items, BATCH_SIZE, CONCURRENCY, function (batch) {
          if (state.cancelled) return Promise.resolve();

          return apiCheck(batch, state.jobId)
            .then(function (res) {
              if (!res.success) {
                console.warn('Validate batch error:', res.error);
                batch.forEach(function (it) { state.errors.push(it); });
                state.checked += batch.length;
                refreshProgress();
                showInFeed(batch, { errored: batch });
                return;
              }

              (res.valid   || []).forEach(function (r) { state.valid.push(r); });
              (res.invalid || []).forEach(function (r) { state.invalid.push(r); });
              (res.skipped || []).forEach(function (r) { state.skipped.push(r); });
              // «errored» — аккаунты, которые сервер не смог проверить (сбой/таймаут/
              // rate-limit внешнего API). НЕ помечаем их invalid: кладём в errors,
              // чтобы показать «не проверено» и НЕ перезаписать им статус.
              (res.errored || []).forEach(function (r) { state.errors.push(r); });

              state.checked += batch.length;
              refreshProgress();
              showInFeed(batch, res);
            })
            .catch(function (err) {
              if (err.name === 'AbortError') return;
              console.warn('Validate batch fetch error:', err.message);
              batch.forEach(function (it) { state.errors.push(it); });
              state.checked += batch.length;
              refreshProgress();
              showInFeed(batch, { errored: batch });
            });
        });
      })
      .then(function () {
        if (state.running) finaleThenResult();
      })
      .catch(function (err) {
        if (err && err.message === '__empty__') return;
        if (err && err.name === 'AbortError') {
          // Cancel во время активного запроса: если что-то уже проверили —
          // показываем частичный результат; иначе возвращаемся к выбору scope.
          if (state.checked > 0) showResult();
          else finish();
          return;
        }
        toast((err && err.message) || 'Ошибка', 'error');
        finish();
      });
  }

  // Многостраничный prepare — отдельная функция, чтобы run() читался линейно
  function fetchAllPrepare(data, offset) {
    if (state.cancelled) return Promise.resolve();
    return apiPrepare(data.scope, data.ids, data.query, offset).then(function (res) {
      if (!res.success) throw new Error(res.error || 'Ошибка подготовки');

      (res.items || []).forEach(function (it) { state.items.push(it); });
      (res.skipped || []).forEach(function (s) { state.skipped.push(s); });

      // Если preview не отработал — узнаём total из первого ответа prepare
      if (state.totalAll === 0 && res.total != null) {
        state.totalAll = res.total;
        state.total    = res.total;
      }

      var loaded   = state.items.length + state.skipped.length;
      var totalAll = state.totalAll || loaded;
      var pct      = totalAll > 0 ? Math.min(99, Math.round((loaded / totalAll) * 100)) : 0;
      setPreparingProgress(loaded, totalAll, pct);

      if (res.has_more && res.next_offset != null) {
        return fetchAllPrepare(data, res.next_offset);
      }
    });
  }

  // ─── UI фазы ───────────────────────────────────────────
  // Stepper: визуально показывает на каком шаге pipeline сейчас находимся.
  // current — какой шаг сейчас активен ('count'|'load'|'check'|null=все done)
  function setStep(current) {
    var order = ['count', 'load', 'check'];
    var currentIdx = current === null ? order.length : order.indexOf(current);

    order.forEach(function (name, idx) {
      var el = document.querySelector('#vldProgressPane .vld-step[data-step="' + name + '"]');
      if (!el) return;
      var num = el.querySelector('.vld-step-num');
      el.classList.remove('active', 'done');
      if (idx < currentIdx) {
        el.classList.add('done');
        if (num) num.textContent = '✓';
      } else if (idx === currentIdx) {
        el.classList.add('active');
        if (num) num.textContent = String(idx + 1);
      } else {
        if (num) num.textContent = String(idx + 1);
      }
    });
  }

  // Phase 0: preflight — быстрый COUNT, очень короткий шаг (200-500мс)
  function setPreflight() {
    setStep('count');
    var M = motion();
    if (M) M.ring.busy($('vldRing'));
    showTally(false);
    addClass('vldEta', 'd-none');
    setText('vldProgressLabel', 'Считаем количество записей…');
  }

  // После preview мы знаем total — показываем масштаб пользователю и
  // переходим в шаг "Загрузка списка"
  function setPreflightCount(total) {
    setStep('load');
    setText('vldProgressLabel', 'Найдено ' + fmt(total) + ' аккаунтов · загружаю список…');
  }

  // Phase 1: prepare — реальный progress по загрузке items постранично
  function setPreparingProgress(loaded, totalAll, pct) {
    setStep('load');
    var M = motion();
    if (M) M.ring.set($('vldRing'), pct);
    var label = 'Загружаю список: ' + fmt(loaded) + ' из ' + fmt(totalAll);
    if (state.skipped.length > 0) {
      label += ' (без FB ID: ' + fmt(state.skipped.length) + ')';
    }
    setText('vldProgressLabel', label);
  }

  // Phase 2: check — старт фактической проверки. Пока не пришёл первый
  // ответ (сервер проверяет пачку 5–15 с), кольцо крутится: «процесс идёт».
  // Первый же счётчик из polling или ответ /check переводит его на проценты.
  function setChecking() {
    setStep('check');
    var M = motion();
    if (M) { M.ring.busy($('vldRing')); M.feed.clear($('vldFeed')); }
    setText('vldProgressLabel', 'Проверяю аккаунты…');
  }

  // ─── Результат с анимированными счётчиками ─────────────
  /**
   * Показать в ленте последние аккаунты пришедшей пачки с итогом сервера.
   * Сбой пачки (ответ с ошибкой, обрыв сети) — «не проверен», серой чёрточкой.
   */
  function showInFeed(batch, res) {
    var M = motion();
    if (!M || state.cancelled) return;
    var ms = M.feed.push($('vldFeed'), M.logic.feedEntries(batch, res, M.logic.FEED_CAP));
    state.feedUntil = ms ? Date.now() + ms : 0;
  }

  /**
   * Проверка дошла до конца: в кольце рисуется итоговая галочка (крестик,
   * если валидных нет), и через ~1 с — результаты. Остановленная проверка,
   * «меньше движения» или нечего рисовать (никого не проверили) — результаты
   * сразу. Ждём таймером, а не концом анимации: без кадров (скрытая вкладка)
   * анимация может не закончиться никогда, а результаты нужны всегда.
   */
  function finaleThenResult() {
    var M = motion();
    var kind = M ? M.logic.finaleKind(state.valid.length, state.invalid.length) : 'none';
    if (!M || state.cancelled || kind === 'none' || M.calm()) { showResult(); return; }
    // «Остановить» во время финала уже нечего — проверка закончена
    var cancelBtn = $('vldCancelBtn');
    if (cancelBtn) cancelBtn.hidden = true;
    keepFocusInModal();
    stopPolling();
    // Сначала доигрывает лента (последняя пачка только что пришла), потом галочка
    var lead = Math.max(0, Math.min(1200, state.feedUntil - Date.now()));
    state.finaleTimer = setTimeout(function () {
      state.finaleTimer = null;
      if (!state.running) return;
      var wait = M.ring.finale($('vldRing'), kind);
      state.finaleTimer = setTimeout(function () {
        state.finaleTimer = null;
        if (state.running) showResult();
      }, wait);
    }, lead);
  }

  function showResult() {
    state.running = false;
    stopPolling();
    setStep(null); // все шаги done
    showPane('vldResultPane');

    var v     = state.valid.length;
    var inv   = state.invalid.length;
    var skip  = state.skipped.length;
    var errs  = state.errors.length;
    var total = v + inv;
    var pv    = total ? Math.round((v / total) * 100) : 0;
    var pi    = total ? (100 - pv) : 0;

    // Сбрасываем числа в 0 перед анимацией
    setText('vldResValidNum', '0');
    setText('vldResInvalidNum', '0');
    setText('vldResSkippedNum', '0');

    // Запускаем countUp после небольшой задержки (пусть fade-in пройдёт)
    setTimeout(function () {
      anim.countTo('vldResValidNum', v, 600);
      anim.countTo('vldResInvalidNum', inv, 600);
      if (skip > 0 || errs > 0) {
        anim.countTo('vldResSkippedNum', skip + errs, 600);
      }
    }, 150);

    setText('vldResValidPct', pv + '%');
    setText('vldResInvalidPct', pi + '%');
    toggle('vldResSkippedCard', 'd-none', skip === 0 && errs === 0);

    // Ratio bar — задержка для синхронизации с fade-in
    setTimeout(function () {
      setWidth('vldResRatioValid', pv + '%');
      setWidth('vldResRatioInvalid', pi + '%');
    }, 100);

    // Значки групп уже стоят целиком; если можно двигаться — дорисовываются
    var M = motion();
    if (M) M.marks.drawIn($('vldResultPane'), 180);
    // Есть валидные — плитка группы «вырастает» с зелёной волной (просьба
    // владельца 06.12.2026); при нуле валидных праздновать нечего
    if (M && v > 0 && M.marks.celebrate) M.marks.celebrate($('vldGroupValid'), 180);

    toggle('vldValidActions', 'd-none', v === 0);
    toggle('vldActionsBlock', 'd-none', inv === 0);
    // Пустая группа — без цвета: галочка у «0 валидных» читалась бы как «всё хорошо»
    toggle('vldGroupValid', 'is-zero', v === 0);
    toggle('vldGroupInvalid', 'is-zero', inv === 0);

    var skipLabel = $('vldResSkippedLabel');
    if (skipLabel) {
      if (errs > 0 && skip > 0) {
        skipLabel.textContent = 'Не тронуты: ' + skip + ' без номера профиля, ' + errs + ' не проверено (ошибка сервиса)';
      } else if (errs > 0) {
        skipLabel.textContent = 'Не проверено: сервис проверки не ответил';
      } else if (skip > 0) {
        skipLabel.textContent = 'Пропущено: нет номера профиля';
      }
    }

    var idsOf = function (list) { return list.map(function (r) { return r.id; }); };
    window.__validateInvalidIds = idsOf(state.invalid);
    // Статус каждого невалидного в момент проверки — для сверки перед «В корзину»
    window.__validateInvalidStatus = statusAtCheck();
    if (movers.valid) movers.valid.setIds(idsOf(state.valid));
    if (movers.invalid) movers.invalid.setIds(idsOf(state.invalid));
  }

  function finish() {
    state.running = false;
    stopPolling();
    showPane('vldScopePane');
    var btn = $('vldStartBtn');
    if (btn) { btn.disabled = false; btn.innerHTML = '<i class="fas fa-play me-2"></i>Запустить проверку'; }
  }

  // ─── Перенос групп: чистая логика ──────────────────────
  // Без DOM и сети — её гоняет tests/validate-move.test.cjs.

  /** Число по-русски: «1 234» (неразрывный пробел), мусор — «0». */
  function fmt(n) {
    var v = Math.floor(Number(n));
    if (!isFinite(v) || v < 0) v = 0;
    return String(v).replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
  }

  /**
   * Разрезать список id на части не больше size: сервер принимает за раз
   * ACTION_BATCH id (Validator::validateIds). Обычно часть одна.
   *
   * @param {Array} ids
   * @param {number} size
   * @return {Array<Array>} пустой список — пустой массив частей
   */
  function chunkIds(ids, size) {
    var list = Array.isArray(ids) ? ids : [];
    var step = Math.floor(Number(size));
    if (!isFinite(step) || step < 1) step = list.length || 1;
    var out = [];
    for (var i = 0; i < list.length; i += step) out.push(list.slice(i, i + step));
    return out;
  }

  /**
   * Сложить расчёты частей в один. Откуда уходят (from) — по статусам, по
   * убыванию числа; одинаковые статусы из разных частей складываются.
   *
   * @param {Array<Object>} list ответы status_update.php (summary) по частям
   * @return {{requested: number, found: number, missing: number, already: number, change: number, from: Array}}
   */
  function mergeSummaries(list) {
    var out = { requested: 0, found: 0, missing: 0, already: 0, change: 0, from: [] };
    var byStatus = Object.create(null);
    var order = [];
    (Array.isArray(list) ? list : []).forEach(function (s) {
      if (!s || typeof s !== 'object') return;
      ['requested', 'found', 'missing', 'already', 'change'].forEach(function (k) {
        out[k] += Math.max(0, Math.floor(Number(s[k]) || 0));
      });
      (Array.isArray(s.from) ? s.from : []).forEach(function (f) {
        if (!f) return;
        var key = f.status == null ? '' : String(f.status);
        if (!(key in byStatus)) { byStatus[key] = 0; order.push(key); }
        byStatus[key] += Math.max(0, Math.floor(Number(f.count) || 0));
      });
    });
    out.from = order
      .map(function (k, i) { return { status: k, count: byStatus[k], i: i }; })
      .sort(function (a, b) { return b.count - a.count || a.i - b.i; })
      .map(function (f) { return { status: f.status, count: f.count }; });
    return out;
  }

  var GROUP_WORDS = { valid: ['валидный', 'валидных'], invalid: ['невалидный', 'невалидных'] };

  /** «1 валидный», «2 валидных», «21 невалидный», «11 невалидных». */
  function groupWord(group, n) {
    var w = GROUP_WORDS[group] || GROUP_WORDS.invalid;
    var v = Math.abs(Math.floor(Number(n) || 0));
    return v % 10 === 1 && v % 100 !== 11 ? w[0] : w[1];
  }

  /**
   * Надпись на кнопке: группа и число всегда на виду — так нельзя перенести
   * не ту группу. n = сколько изменится по расчёту (или сколько в группе,
   * пока расчёта нет).
   */
  function moveLabel(group, n) {
    return 'Перенести ' + fmt(n) + ' ' + groupWord(group, n);
  }

  /** «1 аккаунт», «3 аккаунта», «175 аккаунтов». */
  function accountsWord(n) {
    var v = Math.abs(Math.floor(Number(n) || 0));
    if (v % 10 === 1 && v % 100 !== 11) return 'аккаунт';
    if (v % 10 >= 2 && v % 10 <= 4 && (v % 100 < 12 || v % 100 > 14)) return 'аккаунта';
    return 'аккаунтов';
  }

  function statusName(st) { return st === '' ? '«без статуса»' : '«' + st + '»'; }

  /**
   * Что показать под полем после расчёта.
   *
   * Пока переносить есть кого — НИЧЕГО (с 07.12.2026): число и так на
   * кнопке («Перенести 26 невалидных»), а строки «Переедут 26 → «X»» и
   * «Сейчас: «Y» — 26» владелец попросил убрать — появляясь и меняясь на
   * каждый выбор статуса, они дёргали окно. Строка остаётся, только когда
   * нажимать нечего: тогда кнопка выключена, и надо сказать почему.
   *
   * @param {Object} summary сложенный расчёт (mergeSummaries)
   * @param {string} status куда переносим
   * @return {{head: string, from: string, meta: string, canApply: boolean}}
   *   canApply = false, когда менять нечего (все уже там или никого не нашли);
   *   from и meta всегда пустые — оставлены, чтобы не менять форму ответа
   */
  function planText(summary, status) {
    var s = summary || {};
    var change = Math.max(0, Number(s.change) || 0);
    var already = Math.max(0, Number(s.already) || 0);
    var head = '';
    if (change === 0) {
      head = already > 0
        ? 'Менять нечего — все найденные уже в ' + statusName(status)
        : 'Менять нечего — ни одного аккаунта не нашлось (удалены или в корзине)';
    }
    return { head: head, from: '', meta: '', canApply: change > 0 };
  }

  /**
   * Статусы невалидных «на момент проверки» после СВОЕГО переноса в окне.
   *
   * «В корзину» сверяет статус каждого аккаунта с тем, что был при проверке,
   * чтобы не удалить того, кого после проверки перевела дальше внешняя
   * программа (DeletePlanner, moved). Свой перенос окно раньше не учитывало:
   * проверка → «Перенести в X» → «В корзину» давало «Ничего не удалено. Не
   * тронуты 17 — после проверки им сменили статус» — жалоба владельца
   * 07.12.2026 «в корзину не работает». Перенос части подтверждён сервером
   * по отпечатку набора, поэтому все найденные из этой части теперь в
   * status — их сверочный статус и меняем. Чужие правки по-прежнему ловятся.
   *
   * @param {Object|null} statusById id → статус при проверке (не меняется)
   * @param {Array<Array<number>>} appliedParts части, которые сервер применил
   * @param {string} status куда перенесли
   * @return {Object} новая карта; трогает только id, которые в ней уже были
   */
  function afterOwnMove(statusById, appliedParts, status) {
    var out = {};
    var src = statusById || {};
    Object.keys(src).forEach(function (k) { out[k] = src[k]; });
    (Array.isArray(appliedParts) ? appliedParts : []).forEach(function (part) {
      (Array.isArray(part) ? part : []).forEach(function (id) {
        if (Object.prototype.hasOwnProperty.call(out, id)) out[id] = status;
      });
    });
    return out;
  }

  /**
   * Итог переноса одной строкой — она остаётся в окне, когда сообщение в
   * углу уже исчезло.
   *
   * @param {string} group 'valid' | 'invalid'
   * @param {string} status
   * @param {number} changed сколько изменил сервер
   * @param {Object} summary расчёт, по которому применяли
   * @param {boolean} created статус новый — появился этим переносом
   */
  function resultText(group, status, changed, summary, created) {
    var s = summary || {};
    var tail = [];
    if (s.already > 0) tail.push('уже были там: ' + fmt(s.already));
    if (s.missing > 0) tail.push('не найдено: ' + fmt(s.missing));
    if (typeof s.change === 'number' && s.change > changed) tail.push('успели измениться без нас: ' + fmt(s.change - changed));
    return (created ? 'Создан статус ' + statusName(status) + ', перенесено ' : 'Перенесено в ' + statusName(status) + ': ') +
      fmt(changed) + ' ' + groupWord(group, changed) +
      (tail.length ? ' (' + tail.join(', ') + ')' : '') +
      '. Отменить можно в «Журнале» над таблицей.';
  }

  /** Вопрос перед удалением: группа и число всегда на виду. */
  function deleteQuestion(n) {
    return 'Отправить в корзину ' + fmt(n) + ' ' + groupWord('invalid', n) + ' ' + accountsWord(n) + '?';
  }

  /**
   * Сверка для сервера: статус каждого аккаунта в момент проверки,
   * сгруппированный по статусу — так тело запроса не растёт вдвое
   * (см. DeletePlanner::normalizeExpect). Аккаунты без известного статуса
   * не попадают — сервер их не сверяет.
   *
   * @param {Array<number>} ids
   * @param {Object} statusById id → статус из prepare
   * @return {Array<{status: string, ids: Array<number>}>}
   */
  function expectGroups(ids, statusById) {
    var map = statusById || {};
    var byStatus = Object.create(null);
    var order = [];
    (Array.isArray(ids) ? ids : []).forEach(function (id) {
      if (!Object.prototype.hasOwnProperty.call(map, id)) return;
      var st = map[id];
      if (typeof st !== 'string') return;
      if (!(st in byStatus)) { byStatus[st] = []; order.push(st); }
      byStatus[st].push(id);
    });
    return order.map(function (st) { return { status: st, ids: byStatus[st] }; });
  }

  /**
   * Сложить расчёты удаления по частям (ответы delete.php с preview).
   *
   * @param {Array<Object>} list summary частей
   * @return {{requested: number, found: number, missing: number, moved: number, change: number, from: Array, moved_to: Array}}
   */
  function mergeDeleteSummaries(list) {
    var out = { requested: 0, found: 0, missing: 0, moved: 0, change: 0, from: [], moved_to: [] };
    var sums = { from: Object.create(null), moved_to: Object.create(null) };
    var orders = { from: [], moved_to: [] };
    (Array.isArray(list) ? list : []).forEach(function (s) {
      if (!s || typeof s !== 'object') return;
      ['requested', 'found', 'missing', 'moved', 'change'].forEach(function (k) {
        out[k] += Math.max(0, Math.floor(Number(s[k]) || 0));
      });
      ['from', 'moved_to'].forEach(function (key) {
        (Array.isArray(s[key]) ? s[key] : []).forEach(function (f) {
          if (!f) return;
          var st = f.status == null ? '' : String(f.status);
          if (!(st in sums[key])) { sums[key][st] = 0; orders[key].push(st); }
          sums[key][st] += Math.max(0, Math.floor(Number(f.count) || 0));
        });
      });
    });
    ['from', 'moved_to'].forEach(function (key) {
      out[key] = orders[key]
        .map(function (st, i) { return { status: st, count: sums[key][st], i: i }; })
        .sort(function (a, b) { return b.count - a.count || a.i - b.i; })
        .map(function (f) { return { status: f.status, count: f.count }; });
    });
    return out;
  }

  /** «из «locked_no_way» 3, «used» 1 и ещё 2 стат.» — первые три статуса. */
  function statusList(list) {
    var top = (list || []).slice(0, 3).map(function (f) { return statusName(f.status) + ' ' + fmt(f.count); });
    var rest = (list || []).length - top.length;
    return top.join(', ') + (rest > 0 ? ' и ещё ' + rest + ' стат.' : '');
  }

  /**
   * Пояснение в вопросе «Отправить в корзину?»: откуда уходят, кого не
   * тронем и почему.
   *
   * @param {Object} s сложенный расчёт (mergeDeleteSummaries)
   * @return {string} строки через \n (окно вопроса их сохраняет)
   */
  function deletePlanText(s) {
    var lines = [];
    if (s.change > 0 && s.from.length) lines.push('Из ' + statusList(s.from) + '.');
    if (s.moved > 0) {
      lines.push('Не тронем ' + fmt(s.moved) + ' ' + accountsWord(s.moved) +
        ': после проверки им сменили статус (сейчас ' + statusList(s.moved_to) + ').');
    }
    if (s.missing > 0) lines.push('Уже в корзине или стёрты: ' + fmt(s.missing) + '.');
    if (s.change > 0) lines.push('Вернуть можно в «Журнале» над таблицей.');
    return lines.join('\n');
  }

  /**
   * Итог удаления невалидных в корзину.
   *
   * @param {Object} s сложенный расчёт (mergeDeleteSummaries) — moved и missing
   * @param {number} deleted сколько сервер перенёс в корзину
   * @return {{text: string, kind: string}} kind: success | warning
   */
  function deleteResultText(s, deleted) {
    var d = Math.max(0, Math.floor(Number(deleted) || 0));
    var moved = Math.max(0, Math.floor(Number(s && s.moved) || 0));
    var missing = Math.max(0, Math.floor(Number(s && s.missing) || 0));
    var tail = [];
    if (moved > 0) tail.push('Не тронуты ' + fmt(moved) + ' — после проверки им сменили статус.');
    if (missing > 0) tail.push('Уже в корзине или стёрты: ' + fmt(missing) + '.');
    if (d === 0) {
      return { text: 'Ничего не удалено. ' + (tail.join(' ') || 'Удалять некого.'), kind: 'warning' };
    }
    return {
      text: 'В корзину отправлено ' + fmt(d) + ' ' + accountsWord(d) + '.' +
        (tail.length ? ' ' + tail.join(' ') : '') +
        ' Вернуть можно в «Журнале» над таблицей.',
      kind: moved > 0 ? 'warning' : 'success'
    };
  }

  /**
   * Фраза об ошибке удаления: «<начало>: <причина>.» и, если ничего не ушло,
   * «Ничего не удалено.» — но только когда причина сама этого не говорит.
   * Сервер присылает готовые предложения с точкой на конце («…Попробуйте ещё
   * раз.»), и без этого выходило «ещё раз.. Ничего не удалено.» (стенд,
   * 07.12.2026).
   *
   * @param {string} lead начало фразы без двоеточия
   * @param {string} reason причина — текст ошибки сервера или сети
   * @param {number} deleted сколько успело уйти до ошибки
   * @return {string}
   */
  function deleteFailText(lead, reason, deleted) {
    var why = String(reason == null ? '' : reason).replace(/[\s.]+$/, '') || 'нет связи с сервером';
    var d = Math.max(0, Math.floor(Number(deleted) || 0));
    var text = lead + ': ' + why + '.';
    if (d > 0) return text + ' До этого успели уйти ' + fmt(d) + ' ' + accountsWord(d) + ' — их можно вернуть в «Журнале».';
    return /ничего не удалено/i.test(why) ? text : text + ' Ничего не удалено.';
  }

  var logic = {
    fmt: fmt,
    chunkIds: chunkIds,
    mergeSummaries: mergeSummaries,
    groupWord: groupWord,
    accountsWord: accountsWord,
    countFrame: countFrame,
    moveLabel: moveLabel,
    planText: planText,
    afterOwnMove: afterOwnMove,
    resultText: resultText,
    deleteQuestion: deleteQuestion,
    deleteResultText: deleteResultText,
    deleteFailText: deleteFailText,
    deletePlanText: deletePlanText,
    expectGroups: expectGroups,
    mergeDeleteSummaries: mergeDeleteSummaries
  };
  window.DashboardValidate = { logic: logic };

  // ─── Перенос групп: окно ───────────────────────────────

  /**
   * POST в status_update.php. Сеть упала — бросает; ответ сервера с ошибкой —
   * возвращает {status, ok:false, json}.
   */
  function postStatus(body) {
    return fetch(window.getTableAwareUrl('status_update.php'), {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      body: JSON.stringify(Object.assign({}, body, { csrf: csrf() }))
    }).then(function (r) {
      return r.json().catch(function () { return null; }).then(function (json) {
        return { status: r.status, ok: r.ok, json: json };
      });
    });
  }

  function serverError(r) {
    return (r && r.json && r.json.error) || ('ошибка сервера (код ' + (r ? r.status : '?') + ')');
  }

  /**
   * Перенос одной группы: поле статуса, расчёт и кнопка.
   *
   * @param {Object} cfg
   * @param {string} cfg.group 'valid' | 'invalid'
   * @param {string} cfg.input id поля статуса
   * @param {string} cfg.button id кнопки «Перенести N …»
   * @param {string} cfg.hint id подсказки поля (что будет со статусом)
   * @param {string} cfg.plan id строки расчёта
   * @param {string} cfg.result id строки итога
   * @param {string} [cfg.scope] своя запись «недавних» у поля: у валидных и
   *   невалидных обычно разные статусы, и окно подставляет каждой группе
   *   её последний. У невалидных scope нет — их прежние недавние сохраняются.
   * @return {{setIds: function(Array), reset: function(), replan: function(), applyNow: function()}}
   */
  function createMover(cfg) {
    var ids = [];
    var picker = null;
    var plan = null;          // {status, summary, fingerprints, parts}
    var pending = null;       // промис текущего расчёта
    var pendingStatus = '';
    var seq = 0;
    var timer = null;
    var busy = false;
    // Объяснять ли «Менять нечего». Да — когда статус выбрал человек: кнопка
    // выключена, и надо сказать почему. Нет — при пересчёте после своего
    // переноса или удаления: итог уже написан строкой ниже, а «все уже в X»
    // сразу под ним повторяло бы его другими словами.
    var explainNothing = true;
    var btn = $(cfg.button);
    var planEl = $(cfg.plan);
    var resultEl = $(cfg.result);

    function setLabel(n) {
      if (!btn || busy) return;
      var span = btn.querySelector('span');
      if (span) span.textContent = moveLabel(cfg.group, n);
    }

    function showResult(text, kind) {
      if (!resultEl) return;
      resultEl.textContent = text || '';
      resultEl.className = 'vld-action-result' + (text ? ' is-' + kind : ' d-none');
    }

    /**
     * Строка под полем. Пусто — места под неё нет вовсе (hidden): окно не
     * растёт от каждого выбора статуса.
     */
    function renderPlan(p, alert) {
      if (!planEl) return;
      planEl.textContent = '';
      var head = p && explainNothing ? planText(p.summary, p.status).head : '';
      if (!head && !alert) { planEl.hidden = true; return; }
      planEl.hidden = false;
      if (head) {
        var d = document.createElement('div');
        d.className = 'vld-plan__head';
        d.textContent = head;
        planEl.appendChild(d);
      }
      if (alert) {
        var a = document.createElement('div');
        a.className = 'vld-plan__alert is-' + alert.kind;
        a.setAttribute('role', 'alert');
        a.textContent = alert.text;
        planEl.appendChild(a);
      }
    }

    function wantedStatus() {
      var res = picker ? picker.getResolution() : { kind: 'empty', value: '' };
      return res.kind === 'existing' || res.kind === 'case' || res.kind === 'new' ? res.value : '';
    }

    /** Посчитать перенос группы в status. Последний запрос побеждает. */
    function requestPlan(status) {
      var my = ++seq;
      var parts = chunkIds(ids, ACTION_BATCH);
      // Расчёт идёт молча: строка «Считаю…» появлялась и исчезала на каждый
      // выбор статуса и двигала всё под собой
      var summaries = [];
      var prints = [];
      var chain = Promise.resolve();
      parts.forEach(function (part) {
        chain = chain.then(function () {
          if (my !== seq) return;
          return postStatus({ ids: part, status: status, preview: true }).then(function (r) {
            if (!r.ok || !r.json || !r.json.success) throw new Error(serverError(r));
            summaries.push(r.json.summary || {});
            prints.push((r.json.summary && r.json.summary.fingerprint) || '');
          });
        });
      });
      var p = chain.then(function () {
        if (my !== seq) return null;
        plan = { status: status, summary: mergeSummaries(summaries), fingerprints: prints, parts: parts };
        renderPlan(plan);
        var can = planText(plan.summary, status).canApply;
        // Менять нечего — на кнопке остаётся размер группы («Перенести 0 …» читалось как поломка)
        setLabel(can ? plan.summary.change : ids.length);
        if (btn) btn.disabled = !can;
        keepFocusInModal(btn);
        return plan;
      }).catch(function (err) {
        if (my !== seq) return null;
        plan = null;
        renderPlan(null, { kind: 'error', text: 'Не удалось посчитать: ' + (err && err.message ? err.message : 'нет связи с сервером') });
        if (btn) btn.disabled = false;
        return null;
      });
      pending = p;
      pendingStatus = status;
      return p;
    }

    /**
     * @param {number} delay пауза перед расчётом, мс
     * @param {boolean} [quiet] пересчёт после своего действия — «Менять
     *   нечего» не объяснять (итог уже в строке ниже)
     */
    function schedulePlan(delay, quiet) {
      clearTimeout(timer);
      plan = null;
      seq++; // ответ прежнего расчёта уже не про это поле
      explainNothing = !quiet;
      if (btn && !busy) btn.disabled = false;
      setLabel(ids.length);
      // Прежняя строка была про прежний статус
      renderPlan(null);
      var status = wantedStatus();
      if (!status || !ids.length) return;
      timer = setTimeout(function () { requestPlan(status); }, delay);
    }

    /** Подсказка под полем вместо всплывающего сообщения. */
    function warnHere(text) {
      explainNothing = true;
      renderPlan(null, { kind: 'warning', text: text });
    }

    function apply() {
      if (busy) return;
      if (!ids.length) { warnHere('В этой группе нет аккаунтов'); return; }
      var res = picker ? picker.getResolution() : { kind: 'empty', value: '' };
      if (res.kind === 'empty') {
        warnHere('Выберите статус или впишите новый');
        if (picker) picker.focus();
        return;
      }
      if (res.kind === 'invalid') {
        // Причина уже написана красным под полем — второй раз не повторяем
        if (picker) picker.focus();
        return;
      }
      var status = res.value;
      var created = res.kind === 'new';
      busy = true;
      if (btn) {
        holdWidth(btn, true);
        btn.disabled = true;
        btn.setAttribute('aria-busy', 'true');
      }
      var span = btn ? btn.querySelector('span') : null;
      var label = span ? span.textContent : '';
      if (span) span.textContent = 'Переношу…';
      showResult('', null);
      clearTimeout(timer);

      // Расчёт ещё в пути или не делался — дождаться: вслепую не применяем
      var ready = plan && plan.status === status
        ? Promise.resolve(plan)
        : (pending && pendingStatus === status ? pending : requestPlan(status));

      ready.then(function (p) {
        if (!p || p.status !== status) return null; // ошибку расчёта уже показали
        if (!planText(p.summary, status).canApply) return null;
        var changed = 0;
        var stopped = null;
        var appliedParts = []; // части, которые сервер применил целиком
        var chain = Promise.resolve();
        p.parts.forEach(function (part, i) {
          chain = chain.then(function () {
            if (stopped) return;
            var body = { ids: part, status: status };
            if (p.fingerprints[i]) body.expect = p.fingerprints[i];
            return postStatus(body).then(function (r) {
              if (r.status === 409 && r.json && r.json.code === 'plan_changed') {
                stopped = { kind: 'changed', part: i, fresh: r.json.summary || {} };
                return;
              }
              if (!r.ok || !r.json || !r.json.success) {
                stopped = { kind: 'error', text: serverError(r) };
                return;
              }
              changed += typeof r.json.affected === 'number' ? r.json.affected : 0;
              appliedParts.push(part);
            });
          });
        });
        return chain.then(function () { return { p: p, changed: changed, stopped: stopped, appliedParts: appliedParts }; });
      }).then(function (out) {
        if (!out) return;
        var p = out.p;
        // Свой перенос — не «чужая правка после проверки» для «В корзину»
        if (out.appliedParts.length && window.__validateInvalidStatus) {
          window.__validateInvalidStatus = afterOwnMove(window.__validateInvalidStatus, out.appliedParts, status);
        }
        if (out.changed > 0) {
          // Итог — строкой в этом окне; журнал отмен не дублирует его
          // всплывающим «Можно отменить: …» (жалоба владельца 07.12.2026)
          if (window.UndoManager && typeof window.UndoManager.claim === 'function') window.UndoManager.claim();
          // Новый статус applied() сам раздаёт остальным полям и спискам страницы
          if (picker) picker.applied(status);
          if (typeof window.refreshDashboardData === 'function') window.refreshDashboardData();
          if (window.DashboardSelection && typeof window.DashboardSelection.clearSelection === 'function') {
            window.DashboardSelection.clearSelection();
          }
        }
        if (!out.stopped) {
          showResult(resultText(cfg.group, status, out.changed, p.summary, created), 'success');
          return 'replan';
        }
        if (out.stopped.kind === 'changed' && out.changed === 0 && p.parts.length === 1) {
          // Ничего не менялось: показать новый расчёт и дать нажать ещё раз
          var fresh = mergeSummaries([out.stopped.fresh]);
          plan = { status: status, summary: fresh, fingerprints: [out.stopped.fresh.fingerprint || ''], parts: p.parts };
          renderPlan(plan, {
            kind: 'warning',
            text: 'Пока шла проверка, аккаунты успели сдвинуть: было ' + fmt(p.summary.change) + ', стало ' +
              fmt(fresh.change) + '. Ничего не менялось — проверьте число и нажмите ещё раз.'
          });
          return 'keep';
        }
        var head = out.changed > 0 ? 'Перенесено ' + fmt(out.changed) + ' ' + groupWord(cfg.group, out.changed) + ' в ' + statusName(status) + '. ' : '';
        var why = out.stopped.kind === 'changed'
          ? 'Остальные не тронуты: пока окно было открыто, набор аккаунтов изменился. Нажмите ещё раз.'
          : 'Остальные не тронуты: ' + out.stopped.text + '.';
        showResult(head + why, out.changed > 0 ? 'warning' : 'error');
        return 'replan';
      }).catch(function (err) {
        showResult('Статус не изменён: ' + (err && err.message ? err.message : 'нет связи с сервером'), 'error');
        return 'replan';
      }).then(function (next) {
        busy = false;
        if (btn) btn.removeAttribute('aria-busy');
        if (span && span.textContent === 'Переношу…') span.textContent = label;
        if (btn) holdWidth(btn, false);
        if (next === 'keep') {
          var can = planText(plan.summary, status).canApply;
          if (btn) btn.disabled = !can;
          setLabel(can ? plan.summary.change : ids.length);
        } else if (next === 'replan') {
          // Свежий расчёт — чтобы кнопка знала, что переносить больше
          // некого. Молча: итог уже написан строкой ниже
          explainNothing = false;
          if (wantedStatus()) requestPlan(wantedStatus()); else if (btn) btn.disabled = false;
        } else if (btn) {
          // Нет расчёта (ошибка сети) — кнопка доступна, чтобы попробовать снова
          btn.disabled = plan ? !planText(plan.summary, plan.status).canApply : false;
        }
        keepFocusInModal(btn);
      });
    }

    var input = $(cfg.input);
    if (input && window.DashboardStatusPicker) {
      var data = window.DashboardStatusPicker.readData(input);
      picker = window.DashboardStatusPicker.attach(input, {
        statuses: data.statuses,
        counts: data.counts,
        table: (window.DashboardConfig && window.DashboardConfig.currentTable) || 'accounts',
        scope: cfg.scope || '',
        hint: $(cfg.hint),
        // Набор текста — расчёт с паузой, выбор из списка — сразу
        onChange: function () { if (!busy) schedulePlan(350); }
      });
    }
    if (btn) btn.addEventListener('click', apply);

    return {
      /** Новые итоги проверки: запомнить id и подставить последний статус группы. */
      setIds: function (list) {
        ids = Array.isArray(list) ? list.slice() : [];
        setLabel(ids.length);
        if (!ids.length || !picker) return;
        var last = picker.last();
        if (last && !picker.getResolution().value) picker.set(last); else schedulePlan(0);
      },
      /** Закрыли окно или запускают проверку заново. */
      reset: function () {
        clearTimeout(timer);
        seq++;
        ids = [];
        plan = null;
        pending = null;
        busy = false;
        if (picker) picker.clear();
        explainNothing = true;
        renderPlan(null);
        showResult('', null);
        if (btn) btn.disabled = false;
        setLabel(0);
      },
      /** Набор строк мог измениться (удалили в корзину) — посчитать заново, молча. */
      replan: function () { if (!busy) schedulePlan(0, true); }
    };
  }

  // ─── Невалидные в корзину ──────────────────────────────
  //
  // До 07.12.2026 кнопка звала общую функцию отправки sendInBatches, которую
  // 06.12.2026 убрали вместе со старым переносом. Нажатие давало
  // ReferenceError уже после «Удаляю…»: запрос не уходил, кнопка оставалась
  // заблокированной навсегда, сообщения не было. Теперь у удаления своя
  // отправка, а вся работа от нажатия до итога идёт внутри одной цепочки
  // обещаний: любая ошибка, даже синхронная, попадает в catch, и кнопка
  // возвращается.
  // С 07.12.2026 — как у переноса: сначала расчёт (preview), вопрос с
  // числами, потом удаление с отпечатком (expect) и сверкой статуса при
  // проверке (expect_status). См. шапку delete.php.
  // Стережёт tests/validate-delete.test.cjs — он нажимает кнопку.

  var DELETE_BTN_HTML = '<i class="fas fa-trash-alt me-1" aria-hidden="true"></i>В корзину';
  var deleting = false;

  /**
   * POST в delete.php. Сеть упала — бросает «нет связи с сервером»;
   * ответ сервера (в том числе ошибка) — {status, ok, json}.
   *
   * @param {Object} body ids, preview / expect / expect_status
   * @return {Promise<{status: number, ok: boolean, json: ?Object}>}
   */
  function postDelete(body) {
    return fetch(window.getTableAwareUrl('delete.php'), {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      body: JSON.stringify(Object.assign({}, body, { csrf: csrf() }))
    }).then(function (r) {
      return r.json().catch(function () { return null; }).then(function (json) {
        return { status: r.status, ok: r.ok && !!json && json.success === true, json: json };
      });
    }, function () {
      // Браузер пишет «Failed to fetch» — человеку нужно по-русски
      throw new Error('нет связи с сервером');
    });
  }

  /** Строка итога под кнопками невалидных. kind: success | warning | error. */
  function showDeleteResult(text, kind) {
    var el = $('vldActionResult');
    if (!el) return;
    el.textContent = text;
    el.className = 'vld-action-result is-' + kind;
  }

  /** id → статус в момент проверки (из prepare). */
  function statusAtCheck() {
    var map = {};
    state.items.forEach(function (it) {
      if (it && typeof it.status === 'string') map[it.id] = it.status;
    });
    return map;
  }

  /**
   * «В корзину»: расчёт → вопрос с числами → удаление со сверкой.
   *
   * Сверка двойная. (1) Статус при проверке: кого после проверки перевели
   * дальше, сервер не удаляет (DeletePlanner, moved). (2) Отпечаток набора:
   * если между вопросом и «да» набор изменился, сервер отвечает 409 и ничего
   * не удаляет. До 07.12.2026 удаление шло без расчёта и без сверки.
   */
  function deleteInvalid() {
    if (deleting) return;
    var ids = window.__validateInvalidIds;
    if (!ids || !ids.length) { showDeleteResult('Нет невалидных', 'warning'); return; }
    ids = ids.slice(); // список берётся ДО вопроса: пока окно ждёт ответа, страница живёт
    var byId = window.__validateInvalidStatus || {};
    var parts = chunkIds(ids, ACTION_BATCH).map(function (part) {
      return { ids: part, expect_status: expectGroups(part, byId) };
    });
    var btn = $('vldActionDeleteBtn');
    deleting = true;
    btnLoading(btn, true, '<i class="fas fa-spinner fa-spin me-1" aria-hidden="true"></i>Считаю…');

    Promise.resolve().then(function () {
      // Расчёт по частям (обычно часть одна): ничего не удаляет
      return parts.reduce(function (prev, part) {
        return prev.then(function (acc) {
          return postDelete({ ids: part.ids, expect_status: part.expect_status, preview: true }).then(function (r) {
            if (!r.ok || !r.json.summary) throw new Error(serverError(r));
            part.fingerprint = String(r.json.summary.fingerprint || '');
            acc.push(r.json.summary);
            return acc;
          });
        });
      }, Promise.resolve([]));
    }).then(function (summaries) {
      var plan = mergeDeleteSummaries(summaries);
      if (plan.change === 0) {
        var none = deleteResultText(plan, 0);
        showDeleteResult(none.text, none.kind);
        return null;
      }
      btnLoading(btn, true, DELETE_BTN_HTML);
      // Вопрос — в своём окне (modules/dialogs.js): оно встаёт поверх окна
      // проверки и не спорит с ним за фокус.
      return window.DashboardDialogs.confirm({
        title: deleteQuestion(plan.change),
        message: deletePlanText(plan),
        confirmText: 'Отправить в корзину',
        danger: true
      }).then(function (agreed) { return agreed ? runDeleteInvalid(parts, plan, btn) : null; });
    }).catch(function (err) {
      showDeleteResult(deleteFailText('Не удалось посчитать, кого удалять', err && err.message, 0), 'error');
    }).then(function () {
      deleting = false;
      btnLoading(btn, false, DELETE_BTN_HTML);
      keepFocusInModal(btn);
    });
  }

  /**
   * Удаление после «да»: части по очереди, каждая со своим отпечатком.
   * Первая ошибка или 409 останавливает остальные; итог честно говорит,
   * сколько успело уйти. Ошибки не бросает — пишет их в окно.
   *
   * @param {Array<{ids: Array, expect_status: Array, fingerprint: string}>} parts
   * @param {Object} plan сложенный расчёт (что показали в вопросе)
   * @param {HTMLElement} btn
   * @return {Promise}
   */
  function runDeleteInvalid(parts, plan, btn) {
    var deleted = 0;
    var stopped = null; // {kind: 'changed'|'error', text}
    btnLoading(btn, true, '<i class="fas fa-spinner fa-spin me-1" aria-hidden="true"></i>Удаляю…');

    return parts.reduce(function (prev, part) {
      return prev.then(function () {
        if (stopped) return;
        return postDelete({ ids: part.ids, expect_status: part.expect_status, expect: part.fingerprint }).then(function (r) {
          if (r.status === 409 && r.json && r.json.code === 'plan_changed') {
            stopped = { kind: 'changed', fresh: r.json.summary || {} };
            return;
          }
          if (!r.ok) { stopped = { kind: 'error', text: serverError(r) }; return; }
          var n = Math.floor(Number(r.json.deleted_count));
          deleted += isFinite(n) && n > 0 ? n : 0;
        }, function (err) {
          stopped = { kind: 'error', text: err && err.message ? err.message : 'нет связи с сервером' };
        });
      });
    }, Promise.resolve()).then(function () {
      var r;
      if (!stopped) {
        r = deleteResultText(plan, deleted);
      } else if (stopped.kind === 'changed' && deleted === 0) {
        r = {
          text: 'Пока окно было открыто, аккаунты успели измениться: собирались удалить ' + fmt(plan.change) +
            ', сейчас — ' + fmt(stopped.fresh.change) + '. Ничего не удалено — нажмите ещё раз.',
          kind: 'warning'
        };
      } else {
        r = {
          text: stopped.kind === 'changed'
            ? deleteFailText('Остановлено', 'пока окно было открыто, аккаунты успели измениться', deleted)
            : deleteFailText('Не удалось отправить в корзину', stopped.text, deleted),
          kind: 'error'
        };
      }
      // Итог — строкой в окне. Всплывающее сообщение повторяло его, а журнал
      // отмен следом всплывал третьим («Можно отменить: …») — claim() его глушит
      showDeleteResult(r.text, r.kind);
      if (deleted > 0) {
        try {
          if (window.UndoManager && typeof window.UndoManager.claim === 'function') window.UndoManager.claim();
          if (typeof window.refreshDashboardData === 'function') window.refreshDashboardData();
          if (window.DashboardSelection && typeof window.DashboardSelection.clearSelection === 'function') {
            window.DashboardSelection.clearSelection();
          }
        } catch (e) { /* обновление таблицы не должно держать кнопку */ }
      }
      // Ушедшие в корзину расчёт переноса теперь покажет как «не найдено»
      if (movers.invalid) movers.invalid.replan();
    });
  }

  function btnLoading(btn, on, html) {
    if (!btn) return;
    if (on) holdWidth(btn, true);
    btn.disabled  = on;
    btn.innerHTML = html;
    if (!on) holdWidth(btn, false);
  }

  /**
   * Не дать кнопке сжаться, пока на ней «Переношу…» / «Считаю…» /
   * «Удаляю…»: поле статуса рядом тянется на освободившееся место, и весь
   * ряд дёргался туда-обратно на каждое нажатие.
   *
   * @param {HTMLElement} btn
   * @param {boolean} on true — запомнить текущую ширину, false — отпустить
   */
  function holdWidth(btn, on) {
    if (!btn || !btn.style) return;
    if (!on) { btn.style.minWidth = ''; return; }
    if (btn.style.minWidth) return; // уже держим (Считаю… → Удаляю…)
    var w = btn.getBoundingClientRect ? btn.getBoundingClientRect().width : 0;
    if (w > 0) btn.style.minWidth = Math.ceil(w) + 'px';
  }

  function toast(msg, type) {
    if (typeof window.showToast === 'function') window.showToast(msg, type);
  }

  // ─── Init ──────────────────────────────────────────────
  function init() {
    var modal = $('validateAccountsModal');
    if (!modal) return;

    var trigger = $('validateAccountsBtn');
    if (trigger) {
      trigger.addEventListener('click', function () {
        resetState(); resetDOM(); showPane('vldScopePane');
        if (window.bootstrap && bootstrap.Modal) new bootstrap.Modal(modal).show();
      });
    }

    on('vldStartBtn',           'click', run);
    on('vldCancelBtn',          'click', function () {
      if (!state.running || state.cancelled) return;
      state.cancelled = true;
      if (state.abortCtrl) { state.abortCtrl.abort(); }
      // Если уже была хоть какая-то проверка — покажем частичный результат.
      // Если ещё на этапе preview/prepare — вернёмся к выбору scope.
      if (state.checked > 0) {
        toast('Проверка остановлена · показаны частичные результаты', 'info');
      } else {
        toast('Проверка отменена', 'info');
      }
    });
    movers.valid = createMover({
      group: 'valid', scope: 'valid',
      input: 'vldValidStatusInput', button: 'vldValidApplyBtn',
      hint: 'vldValidStatusHint', plan: 'vldValidPlan', result: 'vldValidResult'
    });
    movers.invalid = createMover({
      group: 'invalid',
      input: 'vldActionStatusInput', button: 'vldActionSetStatusBtn',
      hint: 'vldActionStatusHint', plan: 'vldInvalidPlan', result: 'vldActionResult'
    });
    on('vldActionDeleteBtn',    'click', deleteInvalid);

    modal.addEventListener('hidden.bs.modal', function () {
      resetState(); resetDOM(); showPane('vldScopePane');
    });
  }

  function on(id, ev, fn) { var el = $(id); if (el) el.addEventListener(ev, fn); }

  if (typeof document === 'undefined') return; // тест грузит только логику
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
