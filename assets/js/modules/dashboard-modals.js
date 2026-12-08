/**
 * Модуль управления модальными окнами дашборда
 * Отвечает за инициализацию модальных окон, обработчики открытия/закрытия, валидацию форм
 */

// Вспомогательная функция для безопасного получения элемента через dom-cache
function getElementById(id) {
  if (typeof domCache !== 'undefined' && domCache.getById) {
    return domCache.getById(id);
  }
  return document.getElementById(id);
}

/**
 * Поставить общее поле статуса (modules/status-picker.js) в окно «Изменить
 * статус» или «Массовый перенос». Список и числа — из атрибутов самого поля.
 * Оба окна ведут ОДНУ запись недавних статусов (scope 'change'): это ручной
 * перенос «куда я недавно переносил». Не запись окна проверки (без scope) —
 * та подставляется в поле невалидных сама, и туда приехал бы статус из
 * обычной смены.
 *
 * @param {HTMLInputElement|null} input
 * @param {HTMLElement|null} hint куда писать, что будет со статусом
 * @param {function(Object)} [onChange] результат resolve() при каждом изменении
 * @return {Object|null} управление полем; null — нет поля или модуль не загружен
 *   (тогда поле остаётся обычной строкой ввода)
 */
function attachStatusPicker(input, hint, onChange) {
  const SP = window.DashboardStatusPicker;
  if (!input || !SP || typeof SP.attach !== 'function') return null;
  const data = SP.readData(input);
  return SP.attach(input, {
    statuses: data.statuses,
    counts: data.counts,
    table: (window.DashboardConfig && window.DashboardConfig.currentTable) || 'accounts',
    scope: 'change',
    wide: true,
    hint: hint,
    onChange: onChange
  });
}

/**
 * Какой статус уйдёт на сервер. Отличие только в регистре — существующее
 * написание (второй статус «PERECHEK_NEW» рядом с «perechek_new» не
 * создаётся). Имя, которое сервер не примет, — пустое значение и текст
 * ошибки. Поля нет — обычная строка ввода.
 *
 * @return {{value: string, error: (string|null)}}
 */
function pickedStatus(picker, input) {
  if (picker) {
    const res = picker.getResolution();
    if (res.kind === 'invalid') return { value: '', error: res.error };
    return { value: res.kind === 'empty' ? '' : res.value, error: null };
  }
  return { value: ((input && input.value) || '').trim(), error: null };
}

/**
 * Сказать об итоге действия ОДНИМ сообщением. Если действие можно отменить,
 * кнопка «Отменить» стоит в этом же сообщении (UndoManager.notify), и журнал
 * отмен второе сообщение «Можно отменить: …» после обновления таблицы не
 * показывает. Раньше их было два (жалоба владельца 07.12.2026).
 *
 * @param {string} message текст итога
 * @param {boolean} undoable действие дошло до базы и попало в журнал
 * @param {string} [type] вид сообщения, по умолчанию success
 */
function announceDone(message, undoable, type) {
  const kind = type || 'success';
  if (undoable && window.UndoManager && typeof window.UndoManager.notify === 'function') {
    window.UndoManager.notify(message, kind);
    return;
  }
  if (typeof showToast === 'function') showToast(message, kind);
}

// Инициализация модального окна изменения статуса.
//
// Окно сначала СЧИТАЕТ, потом меняет. Как только выбран или вписан статус,
// уходит запрос с preview:true. Пока менять есть что, окно о расчёте молчит
// (с 07.12.2026): строки «Изменится 3 → «sold»» и «Сейчас: «ban» — 3»
// владелец попросил убрать, а их появление и смена на каждый набранный знак
// дёргали окно. Под полем строка появляется только когда нажимать нечего
// («Менять нечего — …»), при ошибке и при «набор изменился». «Применить»
// шлёт отпечаток этого расчёта (expect): если за это время набор строк
// изменился, сервер ничего не меняет, отвечает 409 со свежим расчётом, и
// окно показывает «было N, стало M».
//
// Итог — ОДНО сообщение с кнопкой «Отменить» (UndoManager.notify). Раньше
// следом всплывало второе, «Можно отменить: …», от журнала отмен.
//
// Весь выбор уходит ОДНИМ запросом — значит, одна операция в журнале и одна
// отмена. Раньше выбор больше 1000 резался на запросы по 1000, неудачные
// части молча пропускались, а тост всё равно был зелёным.
//
// Статус — одно поле (с 07.12.2026), то же, что в окне проверки на
// валидность (modules/status-picker.js): подсказки с числом аккаунтов,
// «Создать статус», регистр как у существующего. Раньше было два поля через
// «или»: список и строка «Новый статус», и набранное молча побеждало
// выбранное в списке.
function initStatusModal() {
  const changeStatusSelected = getElementById('changeStatusSelected');
  const applyStatusBtn = getElementById('applyStatusBtn');
  const statusModalEl = getElementById('statusModal');

  if (!changeStatusSelected || !applyStatusBtn || !statusModalEl) return;

  const statusInput = getElementById('statusInput');
  let statusPicker = null; // ставится ниже, когда объявлено всё, что зовёт его onChange
  let modalOpen = false;
  // Идёт «Применить». applied() поля зовёт onChange, а выбор строк к этому
  // времени уже снят: расчёт отсюда уходил с пустым списком и получал 400.
  let applying = false;
  const scopeLine = getElementById('statusScopeLine');
  const offPageBox = getElementById('statusOffPage');
  const offPageText = getElementById('statusOffPageText');
  const offPageDrop = getElementById('statusOffPageDrop');
  const previewBox = getElementById('statusPreview');
  const previewAlert = getElementById('statusPreviewAlert');
  const previewHead = getElementById('statusPreviewHead');
  const applyLabel = applyStatusBtn.innerHTML;

  // Последний расчёт: для какого статуса, его сводка и обещание ответа
  let preview = { status: '', summary: null, pending: null, pendingStatus: '', seq: 0 };
  let previewTimer = null;

  const fmt = (n) => Number(n || 0).toLocaleString('ru-RU');
  const statusName = (s) => (s === '' ? 'пустой статус' : '«' + s + '»');

  /** Статус, который уйдёт на сервер; '' — не выбран или имя не пройдёт сервер. */
  function currentStatus() {
    return pickedStatus(statusPicker, statusInput).value;
  }

  /** Тело запроса для текущего выбора (без статуса и CSRF). */
  function selectionBody() {
    const DS = window.DashboardSelection;
    if (DS && DS.getSelectedAllFiltered()) {
      return { ids: [], select: 'all', query: new URLSearchParams(window.location.search).toString() };
    }
    return { ids: Array.from(DS ? DS.getSelectedIds() : []) };
  }

  async function postStatus(body) {
    const csrfToken = (window.DashboardConfig && window.DashboardConfig.csrfToken) || '';
    const res = await fetch(window.getTableAwareUrl('status_update.php'), {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      body: JSON.stringify(Object.assign({}, body, { csrf: csrfToken }))
    });
    let json = null;
    try { json = await res.json(); } catch (e) { json = null; }
    return { status: res.status, ok: res.ok, json: json };
  }

  function humanError(json, httpStatus) {
    let msg = (json && json.error) || ('Ошибка сервера (код ' + httpStatus + ')');
    if (msg.includes('invalid characters') || msg.includes('Status contains')) {
      msg = 'Статус содержит недопустимые символы. Разрешены буквы (в том числе кириллица), цифры, подчёркивания, дефисы и пробелы.';
    }
    return msg;
  }

  /** Блок под полем виден, только когда в нём есть что прочитать. */
  function syncPreviewBox() {
    if (!previewBox) return;
    const hasHead = !!(previewHead && previewHead.textContent);
    const hasAlert = !!(previewAlert && !previewAlert.hidden);
    previewBox.hidden = !(hasHead || hasAlert);
  }

  function setAlert(text, kind) {
    if (!previewAlert) return;
    previewAlert.textContent = text || '';
    previewAlert.hidden = !text;
    previewAlert.className = 'status-preview__alert' + (kind ? ' is-' + kind : '');
    syncPreviewBox();
  }

  function renderScope() {
    const DS = window.DashboardSelection;
    if (scopeLine) {
      scopeLine.textContent = DS && DS.getSelectedAllFiltered()
        ? 'Все строки по текущему фильтру'
        : 'Выбрано строк: ' + fmt(DS ? DS.getSelectedIds().size : 0);
    }
    renderOffPage();
  }

  /**
   * Сколько выбранных строк не на этой странице (с 08.12.2026). Отметки
   * живут в браузере и переживают перезагрузку и смену фильтра: на проде у
   * владельца висели 100 отметок с прошлого раза, на странице их не было
   * видно, а окно писало только «Выбрано строк: 103» — «Применить» сменил
   * бы статус и им. Молча не снимаем: отметка вне страницы бывает нужной
   * («Найти по списку», выбор на нескольких страницах подряд).
   */
  function renderOffPage() {
    if (!offPageBox) return;
    const DS = window.DashboardSelection;
    const off = DS && typeof DS.getOffPageIds === 'function' ? DS.getOffPageIds().length : 0;
    offPageBox.hidden = off === 0;
    if (!off) return;
    const all = DS.getSelectedIds().size;
    const why = ' — отмечены раньше или найдены по списку.';
    if (offPageText) {
      offPageText.textContent = off < all
        ? fmt(off) + ' из них не на этой странице' + why + ' Статус сменится и у них.'
        : 'Ни одной из них нет на этой странице' + why;
    }
    // Все выбранные вне страницы — снимать «лишние» значит снять всё; это
    // скорее «Найти по списку», и кнопка только мешала бы
    if (offPageDrop) offPageDrop.hidden = off >= all;
  }

  // «Снять с них отметку»: остаются только строки этой страницы, расчёт
  // заново — прежний был на весь выбор. Кнопка исчезает вместе с
  // предупреждением, поэтому фокус возвращаем в окно сами: упавший на
  // страницу фокус выключает закрытие окна по Esc.
  if (offPageDrop) {
    offPageDrop.addEventListener('click', function () {
      const DS = window.DashboardSelection;
      if (!DS || typeof DS.dropOffPage !== 'function') return;
      DS.dropOffPage();
      renderScope();
      clearTimeout(previewTimer);
      resetPreview();
      if (currentStatus()) schedulePreview(0);
      const fine = window.matchMedia && window.matchMedia('(hover: hover) and (pointer: fine)').matches;
      if (fine && statusInput) statusInput.focus();
      else statusModalEl.focus();
    });
  }

  /**
   * Показать расчёт. Возвращает true, если есть что менять.
   * Есть что менять — под полем ничего (итог скажет сообщение после
   * «Применить»); нечего — одна строка «Менять нечего — …».
   */
  function renderSummary(status, s) {
    if (previewHead) {
      previewHead.textContent = s.change > 0
        ? ''
        : 'Менять нечего — ' + (s.already > 0 ? 'все найденные уже в ' + statusName(status) : 'ни одной строки не найдено');
    }
    syncPreviewBox();
    return s.change > 0;
  }

  function resetPreview() {
    preview = { status: '', summary: null, pending: null, pendingStatus: '', seq: preview.seq + 1 };
    if (previewHead) previewHead.textContent = '';
    setAlert('');
    applyStatusBtn.disabled = false;
  }

  /** Запросить расчёт для текущего статуса. Последний запрос побеждает. */
  function requestPreview() {
    const status = currentStatus();
    setAlert('');
    if (!status) { resetPreview(); return null; }
    const seq = ++preview.seq;
    // Пока считается — прежняя строка «Менять нечего» к новому статусу
    // не относится; сам расчёт ничего не пишет, чтобы окно не дёргалось
    if (previewHead) previewHead.textContent = '';
    syncPreviewBox();
    const p = postStatus(Object.assign(selectionBody(), { status: status, preview: true }))
      .then((r) => {
        if (seq !== preview.seq) return null; // устарел: статус успели поменять
        if (!r.ok || !r.json || !r.json.success) {
          preview.summary = null;
          setAlert('Не удалось посчитать: ' + humanError(r.json, r.status), 'error');
          return null;
        }
        preview.status = status;
        preview.summary = r.json.summary;
        applyStatusBtn.disabled = !renderSummary(status, r.json.summary);
        return r.json.summary;
      })
      .catch((err) => {
        if (seq !== preview.seq) return null;
        preview.summary = null;
        setAlert('Не удалось посчитать: нет связи с сервером', 'error');
        if (typeof logger !== 'undefined') logger.warn('status preview failed', err);
        return null;
      });
    preview.pending = p;
    preview.pendingStatus = status;
    return p;
  }

  function schedulePreview(delay) {
    clearTimeout(previewTimer);
    applyStatusBtn.disabled = false;
    previewTimer = setTimeout(requestPreview, delay);
  }

  /**
   * Поле поменялось (набор или выбор из списка). Имя, которое сервер не
   * примет, не считаем и не применяем: под полем уже красная подсказка.
   * Пока окно закрыто, не считаем вовсе: attach() зовёт это сразу, а
   * открытие окна посчитает само.
   */
  function onPickerChange(res) {
    if (!modalOpen || applying) return;
    clearTimeout(previewTimer);
    if (res.kind === 'invalid') {
      resetPreview();
      applyStatusBtn.disabled = true;
      return;
    }
    if (res.kind === 'empty') { resetPreview(); return; }
    schedulePreview(350);
  }
  statusPicker = attachStatusPicker(statusInput, getElementById('statusInputHint'), onPickerChange);
  if (!statusPicker && statusInput) statusInput.addEventListener('input', () => schedulePreview(400));
  // Мышь и клавиатура — сразу в поле: окно ради него и открыли. На телефоне
  // нет: фокус поднял бы экранную клавиатуру поверх окна.
  statusModalEl.addEventListener('shown.bs.modal', () => {
    if (!statusInput || !window.matchMedia || !window.matchMedia('(hover: hover) and (pointer: fine)').matches) return;
    statusInput.focus();
    statusInput.select();
  });

  // Открытие модального окна смены статуса
  changeStatusSelected.addEventListener('click', function() {
    const DS = window.DashboardSelection;
    if (!DS || (!DS.getSelectedAllFiltered() && DS.getSelectedIds().size === 0)) return;
    modalOpen = true;
    resetPreview();
    renderScope();
    // Статус мог остаться в поле с прошлого раза — посчитаем сразу
    const res = statusPicker ? statusPicker.getResolution() : null;
    if (res && res.kind === 'invalid') applyStatusBtn.disabled = true;
    else if (currentStatus()) schedulePreview(0);
    bootstrap.Modal.getOrCreateInstance(statusModalEl).show();
  });
  statusModalEl.addEventListener('hidden.bs.modal', () => { modalOpen = false; clearTimeout(previewTimer); resetPreview(); });

  // Применение нового статуса
  applyStatusBtn.addEventListener('click', async function() {
    if (applyStatusBtn.disabled) return;
    const picked = pickedStatus(statusPicker, statusInput);
    const newStatus = picked.value;
    if (!newStatus) {
      setAlert(picked.error || 'Укажите статус', 'error');
      return;
    }

    applyStatusBtn.disabled = true;
    applyStatusBtn.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i>Меняю…';
    applying = true;
    try {
      // Расчёт ещё в пути (или не запускался) — дождаться: применять вслепую не будем
      clearTimeout(previewTimer);
      if (preview.status !== newStatus || !preview.summary) {
        await (preview.pending && preview.pendingStatus === newStatus ? preview.pending : requestPreview());
      }
      const planned = preview.status === newStatus ? preview.summary : null;
      if (planned && planned.change === 0) return; // окно уже сказало «менять нечего»

      const body = Object.assign(selectionBody(), { status: newStatus });
      if (planned && planned.fingerprint) body.expect = planned.fingerprint;
      if (typeof logger !== 'undefined') logger.debug('📝 Смена статуса', { status: newStatus, planned: planned && planned.change });

      const r = await postStatus(body);

      if (r.status === 409 && r.json && r.json.code === 'plan_changed') {
        // Набор строк изменился, пока окно было открыто: ничего не меняли
        const fresh = r.json.summary;
        const was = planned ? planned.change : null;
        preview.status = newStatus;
        preview.summary = fresh;
        const canApply = renderSummary(newStatus, fresh);
        setAlert('Пока окно было открыто, число изменилось' +
          (was !== null ? ': было ' + fmt(was) + ', стало ' + fmt(fresh.change) : '') +
          '. Ничего не менялось — проверьте и нажмите «Применить» ещё раз.', 'warning');
        applyStatusBtn.innerHTML = applyLabel;
        applyStatusBtn.disabled = !canApply;
        return;
      }
      if (!r.ok || !r.json || !r.json.success) {
        throw new Error(humanError(r.json, r.status));
      }

      const s = r.json.summary || {};
      const changed = typeof r.json.affected === 'number' ? r.json.affected : 0;
      const tail = [];
      if (s.already > 0) tail.push('уже были в нём: ' + fmt(s.already));
      if (s.missing > 0) tail.push('не найдено: ' + fmt(s.missing));
      if (typeof s.change === 'number' && s.change > changed) tail.push('успели измениться без нас: ' + fmt(s.change - changed));
      announceDone('Статус ' + statusName(newStatus) + ': изменено ' + fmt(changed) + (tail.length ? '. ' + tail.join(', ') : ''), changed > 0);
      // В недавние этого окна; новый статус сразу узнают поля других окон
      if (statusPicker && changed > 0) statusPicker.applied(newStatus);

      if (typeof refreshDashboardData === 'function') {
        await refreshDashboardData();
      }
      // После смены статуса сбрасываем выбор: аккаунт мог уйти из текущего фильтра,
      // показ «Выбраны 1» при отсутствии выбранных на странице вводит в заблуждение
      if (window.DashboardSelection && typeof window.DashboardSelection.clearSelection === 'function') {
        window.DashboardSelection.clearSelection();
      }
      const modalInstance = bootstrap.Modal.getInstance(statusModalEl);
      if (modalInstance) modalInstance.hide();
    } catch (error) {
      if (typeof logger !== 'undefined') logger.error('Ошибка изменения статуса:', error);
      // Окно остаётся открытым — ошибка видна в нём, второе сообщение поверх не нужно
      setAlert('Статус не изменён: ' + error.message, 'error');
    } finally {
      applying = false;
      if (applyStatusBtn.innerHTML !== applyLabel) applyStatusBtn.innerHTML = applyLabel;
      if (!(preview.summary && preview.summary.change === 0 && preview.status === currentStatus())) {
        applyStatusBtn.disabled = false;
      }
    }
  });
}

// Инициализация модального окна массового редактирования
function initBulkEditModal() {
  const bulkEditBtn = getElementById('bulkEditFieldBtn');
  const bulkEditModalEl = getElementById('bulkFieldModal');
  const bulkFieldSelect = getElementById('bulkFieldSelect');
  const bulkGlobalWarning = getElementById('bulkGlobalWarning');
  const bulkGlobalFieldLabel = bulkGlobalWarning ? bulkGlobalWarning.querySelector('.bulk-global-field') : null;
  const bulkGlobalCountLabel = bulkGlobalWarning ? bulkGlobalWarning.querySelector('.bulk-global-count') : null;
  const bulkGlobalConfirm = getElementById('bulkGlobalConfirm');
  const applyBulkFieldBtn = getElementById('applyBulkFieldBtn');
  
  if (!bulkEditBtn || !bulkEditModalEl) return;
  
  const DS = window.DashboardSelection;
  
  function shouldWarnGlobalBulk() {
    return DS && DS.getSelectedAllFiltered() && typeof ACTIVE_FILTERS_COUNT !== 'undefined' && ACTIVE_FILTERS_COUNT === 0;
  }
  
  function updateBulkWarningState() {
    if (!bulkGlobalWarning) return;
    const needWarning = shouldWarnGlobalBulk();
    if (!needWarning) {
      bulkGlobalWarning.style.display = 'none';
      if (bulkGlobalConfirm) bulkGlobalConfirm.checked = false;
      if (applyBulkFieldBtn) applyBulkFieldBtn.disabled = false;
      return;
    }
    bulkGlobalWarning.style.display = '';
    if (bulkGlobalFieldLabel && bulkFieldSelect) {
      const optionText = bulkFieldSelect.options[bulkFieldSelect.selectedIndex]?.textContent?.trim() || 'поле';
      bulkGlobalFieldLabel.textContent = optionText;
    }
    if (bulkGlobalCountLabel && DS && typeof DS.getFilteredTotalLive === 'function') {
      bulkGlobalCountLabel.textContent = DS.getFilteredTotalLive().toLocaleString('ru-RU');
    }
    if (bulkGlobalConfirm) bulkGlobalConfirm.checked = false;
    if (applyBulkFieldBtn) applyBulkFieldBtn.disabled = true;
  }
  
  // Открытие модального окна
  bulkEditBtn.addEventListener('click', function() {
    if (!DS || (!DS.getSelectedAllFiltered() && DS.getSelectedIds().size === 0)) return;
    const modal = bootstrap.Modal.getOrCreateInstance(bulkEditModalEl);
    const input = getElementById('bulkFieldValue');
    if (input) input.value = '';
    updateBulkWarningState();
    modal.show();
  });
  
  // Переключение чекбокса подтверждения глобального изменения
  if (bulkGlobalConfirm && applyBulkFieldBtn) {
    bulkGlobalConfirm.addEventListener('change', () => {
      if (!shouldWarnGlobalBulk()) {
        applyBulkFieldBtn.disabled = false;
        return;
      }
      applyBulkFieldBtn.disabled = !bulkGlobalConfirm.checked;
    });
  }
  
  // Сброс предупреждения при закрытии модалки
  if (bulkEditModalEl && bulkGlobalConfirm && applyBulkFieldBtn) {
    bulkEditModalEl.addEventListener('hidden.bs.modal', () => {
      bulkGlobalConfirm.checked = false;
      applyBulkFieldBtn.disabled = false;
    });
  }
  
  // Обновление текста предупреждения при смене поля
  if (bulkFieldSelect) {
    bulkFieldSelect.addEventListener('change', () => {
      if (shouldWarnGlobalBulk()) {
        updateBulkWarningState();
      }
    });
  }
  
  // Применение массового изменения поля
  if (applyBulkFieldBtn) {
    applyBulkFieldBtn.addEventListener('click', async function() {
      if (applyBulkFieldBtn.dataset.submitting === 'true') return;
      applyBulkFieldBtn.dataset.submitting = 'true';
      const originalBulkText = applyBulkFieldBtn.innerHTML;

      const field = (getElementById('bulkFieldSelect')?.value || '').trim();
      const value = (getElementById('bulkFieldValue')?.value || '').trim();
      if (!field) {
        applyBulkFieldBtn.dataset.submitting = 'false';
        if (typeof showToast === 'function') {
          showToast('Выберите поле', 'error');
        }
        return;
      }
      if (!DS) return;
      
      const scope = DS.getSelectedAllFiltered()
        ? (typeof ACTIVE_FILTERS_COUNT !== 'undefined' && ACTIVE_FILTERS_COUNT === 0 ? 'all' : 'filtered')
        : 'selected';
      
      if (scope === 'all' && bulkGlobalConfirm && !bulkGlobalConfirm.checked) {
        if (typeof showToast === 'function') {
          showToast('Подтвердите глобальное изменение всех записей', 'error');
        }
        return;
      }
      
      try {
        const csrfToken = (window.DashboardConfig && window.DashboardConfig.csrfToken) || '';

        if (DS.getSelectedAllFiltered()) {
          const params = new URLSearchParams(window.location.search);
          const body = { field, value, ids: [], select: 'all', query: params.toString(), csrf: csrfToken, scope };

          const res = await fetch(window.getTableAwareUrl('bulk_update_field.php'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(body)
          });

          if (!res.ok) {
            const text = await res.text();
            throw new Error(text || 'HTTP error');
          }

          const json = await res.json();
          if (!json.success) {
            throw new Error(json.error || 'Ошибка массового обновления поля');
          }

          announceDone(`Поле "${field}" обновлено для ${json.affected || 0} записей`, (json.affected || 0) > 0);
        } else {
          // Весь выбор одним запросом: одна операция в журнале и одна отмена.
          // Раньше части по 1000 шли отдельными действиями, а при сбое на
          // середине окно писало «ошибка», молча оставив первые части
          // применёнными. Сервер сам идёт частями по 500 в одной транзакции.
          const allIds = Array.from(DS.getSelectedIds());
          const res = await fetch(window.getTableAwareUrl('bulk_update_field.php'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ field, value, ids: allIds, csrf: csrfToken, scope })
          });
          let json = null;
          try { json = await res.json(); } catch (e) { json = null; }
          if (!res.ok || !json || !json.success) {
            throw new Error((json && json.error) || ('ошибка сервера, код ' + res.status) + '. Ничего не изменено');
          }

          const done = json.affected || 0;
          const fmt = (n) => Number(n).toLocaleString('ru-RU');
          announceDone(`Поле "${field}": изменено ${fmt(done)}` +
            (done < allIds.length ? ` из ${fmt(allIds.length)} (остальные в корзине, удалены или уже с таким значением)` : ''),
            done > 0);
        }
        
        if (typeof refreshDashboardData === 'function') {
          await refreshDashboardData();
        }

        // После массового редактирования сбрасываем выбор по той же логике, что и при смене статуса
        if (window.DashboardSelection && typeof window.DashboardSelection.clearSelection === 'function') {
          window.DashboardSelection.clearSelection();
        }
        
        const modalInstance = bootstrap.Modal.getInstance(bulkEditModalEl);
        if (modalInstance) {
          modalInstance.hide();
        }
      } catch (error) {
        if (typeof logger !== 'undefined') {
          logger.error('Ошибка массового изменения поля:', error);
        }
        if (typeof showToast === 'function') {
          showToast('Ошибка массового изменения поля: ' + error.message, 'error');
        }
      } finally {
        applyBulkFieldBtn.dataset.submitting = 'false';
        applyBulkFieldBtn.innerHTML = originalBulkText;
      }
    });
  }
}

// Инициализация модального окна настроек
function initSettingsModal() {
  const settingsModalEl = getElementById('settingsModal');
  if (!settingsModalEl) return;
  
  // Обработчики для настроек можно добавить здесь
  // Например, сохранение настроек видимости колонок, карточек и т.д.
}

// Инициализация модального окна массового переноса аккаунтов
function initTransferModal() {
  const transferBtn = getElementById('transferAccountsBtn');
  const applyTransferBtn = getElementById('applyTransferBtn');
  const transferModalEl = getElementById('transferAccountsModal');
  
  if (!transferBtn || !applyTransferBtn || !transferModalEl) return;

  // Статус — то же одно поле, что в «Изменить статус» (с 07.12.2026)
  const transferStatusInput = getElementById('transferStatusInput');
  const transferPicker = attachStatusPicker(transferStatusInput, getElementById('transferStatusHint'));
  
  // Открытие модального окна
  transferBtn.addEventListener('click', function() {
    const modal = new bootstrap.Modal(transferModalEl);
    modal.show();
  });
  
  // Применение переноса
  applyTransferBtn.addEventListener('click', async function() {
    const text = (getElementById('transferText')?.value || '').trim();
    const picked = pickedStatus(transferPicker, transferStatusInput);
    const status = picked.value;
    const enableLike = getElementById('transferEnableLike')?.checked ?? false;
    
    if (!text) {
      if (typeof showToast === 'function') {
        showToast('Вставьте текст с ID аккаунтов', 'error');
      }
      return;
    }
    
    if (!status) {
      if (typeof showToast === 'function') {
        showToast(picked.error || 'Укажите статус', 'error');
      }
      return;
    }
    
    const lines = text.split('\n').filter(l => l.trim() !== '');
    const sizeInBytes = new Blob([text]).size;
    const maxSize = 20 * 1024 * 1024; // 20MB
    const maxLines = 50000;
    const recommendedLines = 2000;
    
    if (sizeInBytes > maxSize) {
      if (typeof showToast === 'function') {
        showToast(`Слишком большой текст (${(sizeInBytes/1024/1024).toFixed(1)}MB). Максимум 20MB`, 'error');
      }
      return;
    }
    
    if (lines.length > maxLines) {
      if (typeof showToast === 'function') {
        showToast(`Слишком много строк (${lines.length.toLocaleString('ru-RU')}). Максимум ${maxLines.toLocaleString('ru-RU')}`, 'error');
      }
      return;
    }
    
    if (lines.length > recommendedLines) {
      // Вопрос — в своём окне (modules/dialogs.js), а не в системном окошке.
      const goOn = await window.DashboardDialogs.confirm({
        title: `Вы вставили ${lines.length.toLocaleString('ru-RU')} строк. Продолжить?`,
        message: `Рекомендуется обрабатывать не более ${recommendedLines.toLocaleString('ru-RU')} строк за раз.\n` +
          `При большом объёме обработка может занять 30-60 секунд.`,
        confirmText: 'Продолжить'
      });
      if (!goOn) {
        return;
      }
    }
    
    // timerInterval объявлен вне try/catch — const внутри try недоступен в catch (block scope)
    let timerInterval = null;

    try {
      if (typeof showPageLoader === 'function') {
        showPageLoader({ backdrop: true });
      }
      
      const loadingInfoEl = document.createElement('div');
      loadingInfoEl.id = 'massTransferLoadingInfo';
      // Цвета — через палитру главной (--mac-*) с запасным значением. До
      // 05.12.2026 плашка была белой с синим таймером и в тёмной теме, а
      // вместо значка стояли песочные часы-эмодзи.
      loadingInfoEl.style.cssText = 'position:fixed;top:50%;left:50%;transform:translate(-50%,-50%);z-index:10001;background:var(--mac-win,#fff);color:var(--mac-ink,#333);padding:30px;border-radius:18px;box-shadow:var(--mac-win-shadow,0 10px 40px rgba(0,0,0,0.3));text-align:center;min-width:350px;';
      loadingInfoEl.setAttribute('role', 'status');
      loadingInfoEl.innerHTML = `
        <div style="margin-bottom:16px;"><span class="ring-loader" aria-hidden="true"><i></i><i></i><i></i><i></i></span></div>
        <div style="font-size:18px;font-weight:600;margin-bottom:10px;">Обработка массового переноса</div>
        <div style="font-size:14px;color:var(--mac-ink-2,#666);margin-bottom:15px;">Обрабатывается ${lines.length.toLocaleString('ru-RU')} строк...</div>
        <div style="font-size:12px;color:var(--mac-ink-2,#666);">Пожалуйста, подождите. Это может занять некоторое время.</div>
        <div id="transferTimer" style="font-size:13px;margin-top:15px;font-weight:500;font-variant-numeric:tabular-nums;">Прошло: 0 сек</div>
      `;
      document.body.appendChild(loadingInfoEl);
      
      let secondsPassed = 0;
      const timerEl = document.getElementById('transferTimer');
      timerInterval = setInterval(() => {
        secondsPassed++;
        if (timerEl) {
          timerEl.textContent = `Прошло: ${secondsPassed} сек`;
        }
      }, 1000);
      
      const csrfToken = (window.DashboardConfig && window.DashboardConfig.csrfToken) || '';
      
      const body = {
        text,
        status,
        enable_like: enableLike ? 1 : 0,
        csrf: csrfToken
      };
      
      const res = await fetch(window.getTableAwareUrl('mass_transfer.php'), {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-Requested-With': 'XMLHttpRequest'
        },
        body: JSON.stringify(body)
      });
      
      if (!res.ok) {
        const textResp = await res.text();
        throw new Error(textResp || `HTTP ${res.status}`);
      }
      
      const json = await res.json();
      if (!json.success) {
        throw new Error(json.error || 'Ошибка массового переноса');
      }
      
      announceDone(`Перенос завершён. Обновлено записей: ${json.affected ?? 0}`, (json.affected ?? 0) > 0);
      if (transferPicker && (json.affected ?? 0) > 0) transferPicker.applied(status);
      
      if (typeof refreshDashboardData === 'function') {
        await refreshDashboardData();
      }
      
      const modalInstance = bootstrap.Modal.getInstance(transferModalEl);
      if (modalInstance) {
        modalInstance.hide();
      }
      
      if (typeof hidePageLoader === 'function') {
        hidePageLoader();
      }
      
      const loadingInfo = document.getElementById('massTransferLoadingInfo');
      if (loadingInfo) loadingInfo.remove();
      clearInterval(timerInterval);
    } catch (error) {
      // Очищаем таймер — без этого он продолжит тикать после ошибки (memory leak)
      clearInterval(timerInterval);
      const loadingInfo = document.getElementById('massTransferLoadingInfo');
      if (loadingInfo) loadingInfo.remove();
      if (typeof logger !== 'undefined') {
        logger.error('Ошибка массового переноса аккаунтов:', error);
      }
      if (typeof showToast === 'function') {
        showToast('Ошибка массового переноса: ' + error.message, 'error');
      }
      if (typeof hidePageLoader === 'function') {
        hidePageLoader();
      }
    }
  });
}

// Валидация формы в модальном окне
function validateModalForm(formElement) {
  if (!formElement) return false;
  
  const requiredFields = formElement.querySelectorAll('[required]');
  let isValid = true;
  
  requiredFields.forEach(field => {
    if (!field.value || !field.value.trim()) {
      isValid = false;
      field.classList.add('is-invalid');
    } else {
      field.classList.remove('is-invalid');
    }
  });
  
  return isValid;
}

// Инициализация всех модальных окон
function initModalsModule() {
  initStatusModal();
  initBulkEditModal();
  initSettingsModal();
  initTransferModal();
  
  // Общая валидация для всех форм в модальных окнах
  document.addEventListener('submit', function(e) {
    const form = e.target.closest('form');
    if (form && form.closest('.modal')) {
      if (!validateModalForm(form)) {
        e.preventDefault();
        if (typeof showToast === 'function') {
          showToast('Заполните все обязательные поля', 'error');
        }
      }
    }
  });
  
  if (typeof logger !== 'undefined') {
    logger.debug('✅ Модуль модальных окон инициализирован');
  }
}

// Экспорт функций для глобального использования
window.DashboardModals = {
  init: initModalsModule,
  initStatusModal: initStatusModal,
  initBulkEditModal: initBulkEditModal,
  initSettingsModal: initSettingsModal,
  initTransferModal: initTransferModal,
  validateModalForm: validateModalForm
};
