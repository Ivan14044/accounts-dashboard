/**
 * Журнал действий — боковая панель со списком последних операций над текущей
 * таблицей; отменить можно ЛЮБУЮ, а не только последнюю.
 *
 * Данные: GET undo.php?list=1 (UndoService::listActions), отмена — тот же
 * POST undo.php, что у кнопки «Отменить последнее» (modules/undo.js).
 * Сервер возвращает только строки, которые с момента операции никто не
 * менял; остальные приходят в skipped_conflict, и это число показывается
 * человеку, а не прячется.
 *
 * Чего здесь осознанно нет:
 *   - window.confirm: подтверждение — прямо в строке журнала, без
 *     системного окна, которое блокирует страницу;
 *   - опроса по таймеру: список перечитывается при открытии панели и после
 *     обновления таблицы, если панель открыта;
 *   - имени входа в базу: сервер его в список не кладёт (половина строки
 *     подключения).
 *
 * Время: created_at записан часами базы. «N мин назад» считается от
 * server_now из того же ответа, а часы («сегодня в 11:27») переводятся в
 * пояс браузера — см. formatWhen().
 *
 * Тостов модуль не показывает: итог отмены — плашкой в самой панели (тосты
 * встают в тот же угол и закрывали бы её). Пока панель открыта, undo.js тоже
 * не предлагает тостом «Можно отменить» — журнал и так перед глазами.
 */
(function () {
  'use strict';

  var PAGE_SIZE = 30;

  var TYPE_ICONS = {
    update_status: 'fa-tag',
    update_field: 'fa-pen',
    bulk_update_field: 'fa-pen',
    delete: 'fa-trash-alt',
    mass_transfer: 'fa-exchange-alt',
    undo: 'fa-undo'
  };

  var panel = null;
  var listEl = null;
  var stateEl = null;
  var moreBtn = null;
  var noticeEl = null;
  var offcanvas = null;
  var isOpen = false;
  var loading = false;
  var busy = false;          // идёт отмена — вторую не начинаем
  var serverNow = null;      // время базы из последнего ответа
  var lastId = 0;            // id последней строки — для «Показать ещё»
  var loadSeq = 0;           // последний запрос списка побеждает

  function getCsrf() {
    return (window.DashboardConfig && window.DashboardConfig.csrfToken) || '';
  }

  function undoUrl(query) {
    var base = typeof window.getTableAwareUrl === 'function'
      ? window.getTableAwareUrl('undo.php')
      : 'undo.php';
    if (!query) return base;
    return base + (base.indexOf('?') === -1 ? '?' : '&') + query;
  }

  function formatNumber(n) {
    return Number(n || 0).toLocaleString('ru-RU');
  }

  /** «строка / строки / строк» */
  function plural(n, one, few, many) {
    var m10 = n % 10;
    var m100 = n % 100;
    if (m10 === 1 && m100 !== 11) return one;
    if (m10 >= 2 && m10 <= 4 && (m100 < 12 || m100 > 14)) return few;
    return many;
  }

  /** 'Y-m-d H:i:s' → { ms, y, mo, d, h, mi } по «настенному» времени базы. */
  function parseDbTime(s) {
    var m = /^(\d{4})-(\d\d)-(\d\d)[ T](\d\d):(\d\d)(?::(\d\d))?/.exec(String(s || ''));
    if (!m) return null;
    var y = +m[1], mo = +m[2], d = +m[3], h = +m[4], mi = +m[5], sec = +(m[6] || 0);
    return { ms: Date.UTC(y, mo - 1, d, h, mi, sec), y: y, mo: mo, d: d, h: h, mi: mi };
  }

  function pad(n) {
    return (n < 10 ? '0' : '') + n;
  }

  /** Настенные часы браузера как миллисекунды UTC (в той же «системе», что parseDbTime). */
  function localWallMs() {
    var d = new Date();
    return Date.UTC(d.getFullYear(), d.getMonth(), d.getDate(), d.getHours(), d.getMinutes(), d.getSeconds());
  }

  /**
   * «только что», «12 мин назад», «сегодня в 09:41», «вчера в 18:02»,
   * «03.12 в 14:15», «03.12.2025 в 14:15».
   *
   * created_at и server_now — часы базы, а у базы свой пояс (на рабочей
   * панели 05.12.2026: база UTC+2, браузер владельца UTC+7). Поэтому:
   *   - «N мин назад» — разница created_at и server_now, пояс не важен;
   *   - часы и «сегодня/вчера» — по часам человека: к времени базы
   *     прибавляется разница поясов (local − server_now), округлённая до
   *     15 минут, чтобы секундный разнобой часов не сдвигал минуты.
   * Без server_now — дата и время как записаны в базе.
   *
   * @param {string} createdAt   'Y-m-d H:i:s' по часам базы
   * @param {?string} serverNow  'Y-m-d H:i:s' по часам базы
   * @param {number} localNowMs  Часы браузера, см. localWallMs()
   */
  function formatWhen(createdAt, serverNow, localNowMs) {
    var t = parseDbTime(createdAt);
    if (!t) return String(createdAt || '');
    var now = parseDbTime(serverNow);
    if (!now) return pad(t.d) + '.' + pad(t.mo) + '.' + t.y + ' в ' + pad(t.h) + ':' + pad(t.mi);

    var diff = Math.round((now.ms - t.ms) / 1000);
    if (diff >= 0 && diff < 60) return 'только что';
    if (diff >= 0 && diff < 3600) return Math.floor(diff / 60) + ' мин назад';

    var step = 15 * 60 * 1000;
    var shift = Math.round((localNowMs - now.ms) / step) * step;
    var at = new Date(t.ms + shift);
    var today = new Date(localNowMs);
    var clock = pad(at.getUTCHours()) + ':' + pad(at.getUTCMinutes());
    var dayMs = 86400000;
    var atDay = Date.UTC(at.getUTCFullYear(), at.getUTCMonth(), at.getUTCDate());
    var todayDay = Date.UTC(today.getUTCFullYear(), today.getUTCMonth(), today.getUTCDate());
    var dm = pad(at.getUTCDate()) + '.' + pad(at.getUTCMonth() + 1);
    if (atDay === todayDay) return 'сегодня в ' + clock;
    if (atDay === todayDay - dayMs) return 'вчера в ' + clock;
    if (at.getUTCFullYear() === today.getUTCFullYear()) return dm + ' в ' + clock;
    return dm + '.' + at.getUTCFullYear() + ' в ' + clock;
  }

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = text;
    return node;
  }

  /** Сообщение сервера как законченное предложение — с точкой в конце. */
  function sentence(msg) {
    var t = String(msg || '').trim();
    if (!t) return '';
    return /[.!?…]$/.test(t) ? t : t + '.';
  }

  function setState(text, kind) {
    stateEl.textContent = text || '';
    stateEl.className = 'action-journal__state' + (kind ? ' is-' + kind : '');
  }

  function setNotice(text, kind) {
    if (!text) {
      noticeEl.hidden = true;
      noticeEl.textContent = '';
      return;
    }
    noticeEl.hidden = false;
    noticeEl.textContent = text;
    noticeEl.className = 'action-journal__notice is-' + (kind || 'success');
    // Отменяли строку из глубины списка — итог наверху должен попасть в глаза
    var body = noticeEl.parentNode;
    if (body && body.scrollTop > 0) body.scrollTop = 0;
  }

  /** Человеческий итог отмены — те же формулировки, что у undo.js. */
  function describeReport(json) {
    var parts = [];
    if (json.skipped_conflict) {
      parts.push(formatNumber(json.skipped_conflict) + ' ' +
        plural(json.skipped_conflict, 'строку', 'строки', 'строк') +
        ' не тронули — их поменяли уже после этой операции');
    }
    if (json.skipped_sensitive) {
      parts.push(formatNumber(json.skipped_sensitive) + ' — скрытые поля, их вернуть нельзя');
    }
    if (json.unsupported) {
      parts.push(formatNumber(json.unsupported) + ' вернуть невозможно');
    }
    var head = 'Вернули ' + formatNumber(json.reverted) + ' ' +
      plural(json.reverted, 'строку', 'строки', 'строк');
    return { text: head + (parts.length ? '. ' + parts.join('; ') + '.' : '.'), hasSkips: parts.length > 0 };
  }

  function renderItem(action) {
    var li = el('li', 'action-journal__item');
    li.dataset.id = String(action.id);
    if (action.undone) li.classList.add('is-undone');
    if (action.action_type === 'undo') li.classList.add('is-undo');

    var row = el('div', 'action-journal__row');
    var icon = el('span', 'action-journal__icon');
    icon.setAttribute('aria-hidden', 'true');
    icon.appendChild(el('i', 'fas ' + (TYPE_ICONS[action.action_type] || 'fa-circle')));
    row.appendChild(icon);

    var main = el('div', 'action-journal__main');
    main.appendChild(el('div', 'action-journal__desc', action.description || 'Операция'));
    var meta = el('div', 'action-journal__meta');
    meta.appendChild(el('span', null, formatWhen(action.created_at, serverNow, localWallMs())));
    if (action.affected_count > 0) {
      meta.appendChild(el('span', null, formatNumber(action.affected_count) + ' ' +
        plural(action.affected_count, 'строка', 'строки', 'строк')));
    }
    if (action.undone) {
      meta.appendChild(el('span', 'action-journal__badge', 'Отменено'));
    }
    main.appendChild(meta);
    row.appendChild(main);

    if (action.can_undo) {
      var undoBtn = el('button', 'btn btn-sm btn-outline-warning action-journal__undo', 'Отменить');
      undoBtn.type = 'button';
      undoBtn.dataset.journalAction = 'ask';
      undoBtn.setAttribute('aria-label', 'Отменить: ' + (action.description || 'операцию'));
      row.appendChild(undoBtn);
    } else if (action.reason && !action.undone && action.action_type !== 'undo') {
      // «Отменено» и «это отмена» и так видны по бейджу/значку — не повторяем
      meta.appendChild(el('span', 'action-journal__why', action.reason));
    }
    li.appendChild(row);

    if (action.can_undo) {
      var confirmBox = el('div', 'action-journal__confirm');
      confirmBox.hidden = true;
      var n = action.affected_count;
      confirmBox.appendChild(el('p', 'action-journal__confirm-text',
        'Вернуть ' + formatNumber(n) + ' ' + plural(n, 'строку', 'строки', 'строк') +
        ' как было до этой операции? Строки, которые с тех пор поменяли, останутся как есть.'));
      var btns = el('div', 'action-journal__confirm-btns');
      var yes = el('button', 'btn btn-sm btn-warning', 'Да, отменить');
      yes.type = 'button';
      yes.dataset.journalAction = 'confirm';
      var no = el('button', 'btn btn-sm btn-outline-secondary', 'Нет');
      no.type = 'button';
      no.dataset.journalAction = 'cancel';
      btns.appendChild(yes);
      btns.appendChild(no);
      confirmBox.appendChild(btns);
      li.appendChild(confirmBox);
    }

    return li;
  }

  async function fetchPage(beforeId) {
    var q = 'list=1&limit=' + PAGE_SIZE + (beforeId ? '&before=' + beforeId : '');
    var res = await fetch(undoUrl(q), { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    var json = await res.json().catch(function () { return null; });
    if (res.status === 401) {
      throw new Error('Сессия закончилась — войдите в панель заново.');
    }
    if (!res.ok || !json || !json.success) {
      throw new Error((json && json.error) || 'Сервер не ответил (код ' + res.status + ').');
    }
    return json;
  }

  /** Перечитать список. append=true — дописать следующую страницу. */
  async function load(append) {
    var seq = ++loadSeq;
    loading = true;
    moreBtn.disabled = true;
    if (!append) {
      setState(listEl.children.length ? '' : 'Загружаем…', 'loading');
      panel.setAttribute('aria-busy', 'true');
    }
    try {
      var json = await fetchPage(append ? lastId : 0);
      if (seq !== loadSeq) return; // пришёл ответ на устаревший запрос
      serverNow = json.server_now || serverNow;
      if (!append) listEl.textContent = '';
      var actions = Array.isArray(json.actions) ? json.actions : [];
      var frag = document.createDocumentFragment();
      actions.forEach(function (a) { frag.appendChild(renderItem(a)); });
      listEl.appendChild(frag);
      if (actions.length) lastId = actions[actions.length - 1].id;
      moreBtn.hidden = !json.has_more;
      if (!listEl.children.length) {
        setState('Пока пусто. Здесь появятся смены статуса, правки, удаления и переносы — и их можно будет отменить.', 'empty');
      } else {
        setState('');
      }
    } catch (e) {
      if (seq !== loadSeq) return;
      setState('Не удалось загрузить журнал. ' + e.message, 'error');
    } finally {
      if (seq === loadSeq) {
        loading = false;
        moreBtn.disabled = false;
        panel.removeAttribute('aria-busy');
      }
    }
  }

  function closeConfirms(exceptLi) {
    listEl.querySelectorAll('.action-journal__confirm').forEach(function (box) {
      var li = box.closest('.action-journal__item');
      if (li === exceptLi) return;
      box.hidden = true;
      var ask = li.querySelector('[data-journal-action="ask"]');
      if (ask) ask.hidden = false;
    });
  }

  async function undo(li) {
    if (busy) return;
    var id = parseInt(li.dataset.id, 10);
    if (!id) return;
    busy = true;
    panel.classList.add('is-busy');
    var buttons = li.querySelectorAll('button');
    buttons.forEach(function (b) { b.disabled = true; });
    var yes = li.querySelector('[data-journal-action="confirm"]');
    if (yes) yes.textContent = 'Отменяем…';
    var desc = (li.querySelector('.action-journal__desc') || {}).textContent || '';

    try {
      var res = await fetch(undoUrl(), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        body: JSON.stringify({ action_id: id, csrf: getCsrf() })
      });
      var json = await res.json().catch(function () { return null; });
      if (!res.ok || !json || !json.success) {
        throw new Error((json && json.error) || 'Сервер не ответил (код ' + res.status + ').');
      }

      var report = describeReport(json);
      // Итог — плашкой в самой панели, без тоста: тосты встают в тот же
      // правый верхний угол и закрывали бы журнал (видно на стенде 05.12.2026)
      setNotice('Отменено: ' + desc + '. ' + report.text, report.hasSkips ? 'warning' : 'success');

      // Таблица и счётчики — свежие; кнопка «Отменить последнее» — тоже
      if (typeof window.refreshDashboardData === 'function') {
        try { await window.refreshDashboardData(); } catch (_) { /* таблица догонит при следующем обновлении */ }
      }
      if (window.UndoManager && typeof window.UndoManager.refresh === 'function') {
        window.UndoManager.refresh();
      }
      await load(false);
    } catch (e) {
      // Ошибка — наверху панели, а список перечитываем: частая причина —
      // операцию уже отменили в другой вкладке, и строка должна это показать
      setNotice('Не получилось отменить — ' + sentence(desc) + ' ' + sentence(e.message) +
        ' Эта отмена ничего не изменила.', 'error');
      busy = false;
      await load(false);
    } finally {
      busy = false;
      panel.classList.remove('is-busy');
    }
  }

  function onListClick(e) {
    var btn = e.target.closest('[data-journal-action]');
    if (!btn || !listEl.contains(btn) || btn.disabled) return;
    var li = btn.closest('.action-journal__item');
    var kind = btn.dataset.journalAction;
    var confirmBox = li.querySelector('.action-journal__confirm');

    if (kind === 'ask') {
      closeConfirms(li);
      btn.hidden = true;
      confirmBox.hidden = false;
      var yes = confirmBox.querySelector('[data-journal-action="confirm"]');
      if (yes) yes.focus();
    } else if (kind === 'cancel') {
      confirmBox.hidden = true;
      var ask = li.querySelector('[data-journal-action="ask"]');
      if (ask) {
        ask.hidden = false;
        ask.focus();
      }
    } else if (kind === 'confirm') {
      undo(li);
    }
  }

  function open() {
    if (offcanvas) offcanvas.show();
  }

  function refresh() {
    if (isOpen && !busy) return load(false);
    return Promise.resolve();
  }

  function init() {
    var btn = document.getElementById('actionJournalBtn');
    panel = document.getElementById('actionJournal');
    if (!btn || !panel || panel.dataset.bound === '1') return;
    if (!window.bootstrap || !window.bootstrap.Offcanvas) {
      btn.hidden = true; // без Bootstrap панель не откроется — кнопку не показываем
      return;
    }
    panel.dataset.bound = '1';
    listEl = document.getElementById('actionJournalList');
    stateEl = document.getElementById('actionJournalState');
    moreBtn = document.getElementById('actionJournalMore');
    noticeEl = document.getElementById('actionJournalNotice');
    offcanvas = window.bootstrap.Offcanvas.getOrCreateInstance(panel);

    btn.addEventListener('click', open);
    listEl.addEventListener('click', onListClick);
    moreBtn.addEventListener('click', function () {
      if (!loading) load(true);
    });

    panel.addEventListener('show.bs.offcanvas', function () {
      isOpen = true;
      setNotice('');
      load(false);
    });
    panel.addEventListener('hidden.bs.offcanvas', function () {
      isOpen = false;
      closeConfirms(null);
      // Панель открыта не через data-bs-toggle, поэтому Bootstrap сам фокус
      // не вернёт — без этого после Esc фокус терялся в <body>
      var active = document.activeElement;
      if (!active || active === document.body || panel.contains(active)) {
        btn.focus({ preventScroll: true });
      }
    });

    // Таблицу обновили (своя операция, автообновление) — открытый журнал
    // перечитываем, чтобы новая операция появилась сверху.
    if (window.DashboardRefresh && typeof window.DashboardRefresh.onAfterRefresh === 'function') {
      window.DashboardRefresh.onAfterRefresh(function (info) {
        if (!info || info.applied !== false) refresh();
      });
    }
  }

  window.DashboardActionJournal = {
    init: init,
    open: open,
    refresh: refresh,
    // Чистая логика — для tests/action-journal.test.cjs
    logic: { formatWhen: formatWhen }
  };
})();
