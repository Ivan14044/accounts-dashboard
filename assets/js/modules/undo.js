/**
 * Undo — просмотр и отмена последнего действия пользователя.
 *
 * Кнопка «↩ Отменить…» в тулбаре показывает последнее отменяемое действие
 * текущего пользователя (undo.php GET) и откатывает его (undo.php POST).
 * После AJAX-обновления данных (refreshDashboardData) состояние кнопки
 * обновляется; если появилось новое действие — предлагаем отмену в тосте.
 *
 * Отменяются: правки полей/статусов (в т.ч. массовые), удаление в корзину,
 * массовый перенос. Строки, изменённые после действия, при откате не трогаются.
 *
 * Одно действие — одно сообщение (с 07.12.2026). Раньше после смены статуса,
 * переноса или удаления всплывали ДВА сообщения: своё от окна («Статус «sold»:
 * изменено 3») и следом это («Можно отменить: …» с кнопкой) — модуль видел
 * новое действие и не знал, что о нём уже сказали. Жалоба владельца «два вида
 * всплывающих окна, непонятно зачем». Теперь:
 *   - notify(текст, вид) — окно говорит о своём действии ОДНИМ сообщением, и
 *     кнопка «Отменить» стоит в нём же;
 *   - claim() — окно сказало о действии у себя (строкой внутри окна), журнал
 *     отмен о нём молчит.
 * Оба предупреждают только о СЛЕДУЮЩЕМ новом действии и не дольше CLAIM_TTL:
 * правку из другой вкладки или внешней программы модуль по-прежнему
 * предлагает отменить сам. Стережёт tests/one-message-per-action.test.cjs.
 *
 * Тосты зовутся строго как `window.Toast.*`, а не `Toast.*`. Голое имя `Toast`
 * резолвится в КЛАСС из assets/js/toast.js (top-level `class Toast` — лексическая
 * привязка, она приоритетнее свойства window), а у класса нет методов
 * success/error/warning/info. Из-за этого после успешной отмены модуль падал на
 * `Toast.success(...)`, улетал в catch, падал там ещё раз на `Toast.error(...)`
 * и не доходил до refreshDashboardData(): в БД откат происходил, а пользователь
 * не видел ни тоста, ни обновлённой таблицы. Стережёт
 * tests/test_toast_global_shadowing.php. (Найдено и починено 2026-08-09.)
 */
(function () {
  'use strict';

  let lastKnownActionId = null; // null = ещё не загружали
  let undoInProgress = false;
  let lastCheckAt = 0;
  // Когда окно последний раз сказало о своём действии само (claim/notify).
  // 0 — никто ничего не говорил. Срок нужен, чтобы предупреждение о действии,
  // которое так и не дошло до базы, не съело сообщение о чужом через час.
  let claimedAt = 0;
  const CLAIM_TTL = 2 * 60 * 1000;

  function getCsrf() {
    return (window.DashboardConfig && window.DashboardConfig.csrfToken) || '';
  }

  function undoUrl() {
    return typeof window.getTableAwareUrl === 'function'
      ? window.getTableAwareUrl('undo.php')
      : 'undo.php';
  }

  async function fetchLastAction() {
    const res = await fetch(undoUrl(), {
      headers: { 'X-Requested-With': 'XMLHttpRequest' }
    });
    if (!res.ok) return null;
    const json = await res.json().catch(function () { return null; });
    return json && json.success ? json.action : null;
  }

  function updateButton(action) {
    const btn = document.getElementById('undoLastActionBtn');
    if (!btn) return;
    if (!action) {
      btn.style.display = 'none';
      btn.disabled = true;
      btn.removeAttribute('data-action-id');
      return;
    }
    btn.style.display = '';
    btn.disabled = undoInProgress;
    btn.setAttribute('data-action-id', String(action.id));
    btn.title = 'Отменить: ' + action.description + ' — ' + action.created_at;
  }

  /**
   * Действие новее прежнего последнего? Номера действий растут, поэтому
   * «другой номер» ≠ «новое действие»: после отмены последним отменяемым
   * становится ПРЕЖНЕЕ действие (номер меньше), и до 07.12.2026 модуль
   * предлагал «Можно отменить: …» про него — сразу после «Отменено
   * изменений». Номер не число — сравниваем как раньше, на неравенство.
   */
  function isNewer(id, prev) {
    const a = Number(id);
    const b = Number(prev);
    if (isFinite(a) && isFinite(b)) return a > b;
    return id !== prev;
  }

  /**
   * Обновить состояние кнопки. offerToast=true — если с прошлой проверки
   * появилось новое действие, предложить отмену в тосте.
   */
  async function refresh(opts) {
    opts = opts || {};
    let action = null;
    try {
      action = await fetchLastAction();
      lastCheckAt = Date.now();
    } catch (e) {
      return; // сеть/сервер недоступны — кнопку не трогаем
    }
    const prevId = lastKnownActionId;
    lastKnownActionId = action ? action.id : null;
    updateButton(action);

    const isNew = !!(action && prevId !== null && isNewer(action.id, prevId));
    // О новом действии окно уже сказало само — предупреждение тратится здесь,
    // при ЛЮБОЙ проверке, а не только при той, что предлагает тост: иначе
    // проверка без тоста (после отмены) оставила бы его висеть и оно съело
    // бы сообщение о следующем, чужом действии.
    let announced = false;
    if (isNew && claimedAt) {
      announced = Date.now() - claimedAt < CLAIM_TTL;
      claimedAt = 0;
    }

    // Журнал действий открыт — новая операция и так видна в нём сверху, а
    // тост встал бы поверх самой панели (тот же правый верхний угол)
    const journal = document.getElementById('actionJournal');
    const journalOpen = !!(journal && journal.classList.contains('show'));
    if (opts.offerToast && !journalOpen && isNew && !announced && window.Toast) {
      window.Toast.info('Можно отменить: ' + action.description, {
        duration: 8000,
        action: { label: 'Отменить', onClick: performUndo }
      });
    }
  }

  /**
   * Окно сказало о своём действии само (строкой внутри себя) — следующее новое
   * действие журнал отмен в отдельном сообщении не предлагает.
   * Звать ПОСЛЕ успешного ответа сервера и ДО обновления таблицы.
   */
  function claim() {
    claimedAt = Date.now();
  }

  /**
   * Одно сообщение о своём действии — с кнопкой «Отменить» в нём же.
   * Второго сообщения («Можно отменить: …») после обновления таблицы не будет.
   *
   * @param {string} message Текст итога, например «Статус «sold»: изменено 3».
   * @param {string} [type]  Вид сообщения: success (по умолчанию), warning…
   */
  function notify(message, type) {
    claim();
    const kind = type || 'success';
    if (window.Toast && typeof window.Toast.show === 'function') {
      window.Toast.show(message, {
        type: kind,
        duration: 8000,
        action: { label: 'Отменить', onClick: performUndo }
      });
    } else if (typeof window.showToast === 'function') {
      window.showToast(message, kind);
    }
  }

  function formatReport(json) {
    let msg = 'Отменено изменений: ' + json.reverted;
    const parts = [];
    if (json.skipped_conflict) parts.push('пропущено ' + json.skipped_conflict + ' (изменены позже)');
    if (json.skipped_sensitive) parts.push('пропущено ' + json.skipped_sensitive + ' (скрытые поля)');
    if (json.unsupported) parts.push(json.unsupported + ' отменить невозможно');
    if (parts.length) msg += '. ' + parts.join(', ');
    return { msg: msg, hasSkips: parts.length > 0 };
  }

  async function performUndo() {
    if (undoInProgress) return;

    let action = null;
    try {
      action = await fetchLastAction();
      lastCheckAt = Date.now(); // всегда свежее состояние
    } catch (e) { /* обработается ниже */ }
    if (!action) {
      if (window.Toast) window.Toast.info('Нечего отменять');
      await refresh();
      return;
    }

    // Вопрос — в своём окне (modules/dialogs.js). Описание действия приходит
    // из базы и вставляется туда только как текст. Кнопка отказа — «Не
    // отменять»: обычное «Отмена» рядом с «Отменить действие» читалось бы
    // двусмысленно.
    const agreed = await window.DashboardDialogs.confirm({
      title: 'Отменить последнее действие?',
      message: action.description + '\nЗатронуто записей: ' + action.affected_count +
        (action.table_name ? '\nТаблица: ' + action.table_name : ''),
      confirmText: 'Отменить действие',
      cancelText: 'Не отменять'
    });
    if (!agreed) return;

    undoInProgress = true;
    const btn = document.getElementById('undoLastActionBtn');
    if (btn) btn.disabled = true;

    try {
      const res = await fetch(undoUrl(), {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-Requested-With': 'XMLHttpRequest'
        },
        body: JSON.stringify({ action_id: action.id, csrf: getCsrf() })
      });
      const json = await res.json().catch(function () { return null; });
      if (!res.ok || !json || !json.success) {
        throw new Error((json && json.error) || ('HTTP ' + res.status));
      }

      const report = formatReport(json);
      if (window.Toast) {
        window.Toast[report.hasSkips ? 'warning' : 'success'](report.msg, { duration: 6000 });
      }

      // Обновляем таблицу и карточки; если AJAX-обновления нет — полная перезагрузка
      if (typeof window.refreshDashboardData === 'function') {
        await window.refreshDashboardData().catch(function () { window.location.reload(); });
      } else {
        window.location.reload();
        return;
      }
    } catch (e) {
      if (window.Toast) window.Toast.error('Ошибка отмены: ' + e.message);
    } finally {
      undoInProgress = false;
      await refresh();
    }
  }

  function init() {
    const btn = document.getElementById('undoLastActionBtn');
    if (!btn) return; // не дашборд — модуль неактивен

    btn.addEventListener('click', performUndo);

    // Фильтрация и листание не создают действия. При навигации достаточно
    // сверяться с другими вкладками раз в 10 секунд. После записи, ручного
    // обновления или автообновления проверяем журнал сразу.
    // Подписка, а не обёртка над window.refreshDashboardData: обёртки от разных
    // модулей выстраивались в цепочку, зависящую от порядка загрузки скриптов.
    if (window.DashboardRefresh && typeof window.DashboardRefresh.onAfterRefresh === 'function') {
      window.DashboardRefresh.onAfterRefresh(function (info) {
        if (info && info.navigation && !claimedAt && Date.now() - lastCheckAt < 10000) return;
        refresh({ offerToast: true });
      });
    }

    refresh();
  }

  window.UndoManager = { refresh: refresh, performUndo: performUndo, claim: claim, notify: notify };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
