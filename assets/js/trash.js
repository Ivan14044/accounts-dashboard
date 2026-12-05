/**
 * Управление корзиной (Trash)
 * Восстановление, окончательное удаление, retention/автоочистка,
 * массовые действия по фильтру, история изменений (аудит).
 */
let trashListeners;
// Фоновая автоочистка уже запускалась на этой странице (см. runAutoPurge)
let autoPurgeStarted = false;

/**
 * Число в тексте — по-русски, разряды через пробел («4 198»), как
 * format_count() на сервере и числа на главной. Только для показа: число,
 * которое человек вводит для подтверждения, остаётся цифрами.
 */
function formatCount(n) {
    const v = Math.floor(Number(n));
    return (isFinite(v) && v > 0 ? v : 0).toLocaleString('ru-RU');
}
function initializeTrash() {
    if (trashListeners) trashListeners.abort();
    trashListeners = new AbortController();
    const listen = (el, type, handler) => el.addEventListener(type, handler, { signal: trashListeners.signal });
    let operationBusy = false;
    async function runMutation(action) {
        if (operationBusy) return;
        operationBusy = true;
        document.getElementById('listRefreshRetry')?.remove();
        const main = document.querySelector('main[data-list-page="trash"]');
        if (main) { main.inert = true; main.setAttribute('aria-busy', 'true'); }
        try { await action(); } finally {
            await window.refreshAccountList('trash');
            operationBusy = false;
            if (main) { main.inert = false; main.removeAttribute('aria-busy'); }
        }
    }
    const selectedIds = new Set();
    const selectAllCheckbox = document.getElementById('selectAllTrash');
    const trashCheckboxes = document.querySelectorAll('.trash-checkbox');
    const restoreSelectedBtn = document.getElementById('restoreSelectedBtn');
    const deletePermanentlyBtn = document.getElementById('deletePermanentlyBtn');
    const emptyTrashBtn = document.getElementById('emptyTrashBtn');
    const selectedCountEl = document.getElementById('selectedCount');

    const cfg = window.TrashConfig || { filterParams: {}, filteredTotal: 0, pageRows: 0, retention: {} };

    // Режим "выбраны все N по фильтру" (через все страницы), не только видимые.
    let filterMode = false;

    const BATCH = 1000;

    function log(level, ...args) {
        if (typeof logger !== 'undefined' && logger[level]) logger[level](...args);
        else if (level === 'error') console.error(...args);
    }

    function notify(message, type) {
        // На странице корзины глобального showToast нет (он живёт в скриптах
        // дашборда), а toast.js кладёт экземпляр в window.Toast. Без этой ветки
        // все сообщения корзины, кроме ошибок, молча пропадали (проверено 15.09.2026).
        if (typeof showToast === 'function') showToast(message, type);
        else if (window.Toast && typeof window.Toast.show === 'function') window.Toast.show(message, { type: type });
        else if (type === 'error' && window.DashboardDialogs) window.DashboardDialogs.alert({ title: message });
    }

    /**
     * Вопрос «да / нет» в своём окне (modules/dialogs.js) вместо системного
     * confirm. Обработчики, которые спрашивают, стали async: сначала ответ,
     * потом действие. Пока окно открыто, страница под ним не принимает ни
     * щелчков, ни клавиш — как и при системном окошке.
     */
    function ask(opts) {
        return window.DashboardDialogs.confirm(opts);
    }

    /**
     * Необратимое удаление спрашиваем ДВАЖДЫ — как раньше шли два системных
     * вопроса подряд: второй шаг ловит машинальное «да» на первом. Оба окна
     * «опасные»: красная кнопка, а фокус стоит на «Отмена», чтобы случайный
     * Enter ничего не удалил.
     *
     * @returns {Promise<boolean>} true — только если подтверждены оба шага.
     */
    async function askTwice(first, second) {
        if (!(await ask(Object.assign({ danger: true, confirmText: 'Удалить навсегда' }, first)))) return false;
        return ask(Object.assign({ danger: true, confirmText: 'Да, удалить навсегда' }, second));
    }

    /**
     * Получение CSRF токена
     */
    function getCsrfToken() {
        const meta = document.querySelector('meta[name="csrf-token"]');
        if (meta) return meta.getAttribute('content');
        const cookies = document.cookie.split(';');
        for (let cookie of cookies) {
            const [name, value] = cookie.trim().split('=');
            if (name === 'csrf_token') return decodeURIComponent(value);
        }
        return (window.DashboardConfig && window.DashboardConfig.csrfToken) || '';
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Выбор строк
    // ─────────────────────────────────────────────────────────────────────────

    function updateSelectedCount() {
        const count = filterMode ? cfg.filteredTotal : selectedIds.size;
        if (selectedCountEl) selectedCountEl.textContent = formatCount(count);
        document.querySelectorAll('[data-selected-count]').forEach(el => { el.textContent = formatCount(count); });

        const hasSelection = count > 0;
        // Только для вида: на телефоне панель «Восстановить / Удалить навсегда»
        // выезжает снизу, когда что-то отмечено (core-touch.css, раздел 6).
        document.body.classList.toggle('has-selection', hasSelection);
        if (restoreSelectedBtn) restoreSelectedBtn.disabled = !hasSelection;
        if (deletePermanentlyBtn) deletePermanentlyBtn.disabled = !hasSelection;

        if (selectAllCheckbox && !filterMode) {
            const allChecked = trashCheckboxes.length > 0 &&
                Array.from(trashCheckboxes).every(cb => selectedIds.has(parseInt(cb.value, 10)));
            selectAllCheckbox.checked = allChecked;
        }
        updateSelectAllBanner();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Баннер "выбрать все по фильтру"
    // ─────────────────────────────────────────────────────────────────────────
    const banner = document.getElementById('selectAllBanner');
    const bannerText = document.getElementById('selectAllBannerText');
    const bannerBtn = document.getElementById('selectAllFilterBtn');

    function updateSelectAllBanner() {
        if (!banner) return;

        // Баннер появляется, когда на странице выбраны ВСЕ строки, а всего записей больше,
        // чем на одной странице.
        const allPageSelected = trashCheckboxes.length > 0 && selectedIds.size === trashCheckboxes.length;
        const moreThanPage = cfg.filteredTotal > cfg.pageRows;

        if (filterMode) {
            banner.classList.add('is-visible', 'is-active');
            bannerText.textContent = 'Выбраны все ' + formatCount(cfg.filteredTotal) + ' записей по текущему фильтру.';
            bannerBtn.textContent = 'Снять выделение';
        } else if (allPageSelected && moreThanPage) {
            banner.classList.add('is-visible');
            banner.classList.remove('is-active');
            bannerText.textContent = 'Выбрано ' + selectedIds.size + ' на этой странице.';
            bannerBtn.textContent = 'Выбрать все ' + formatCount(cfg.filteredTotal) + ' по фильтру';
        } else {
            banner.classList.remove('is-visible', 'is-active');
        }
    }

    if (bannerBtn) {
        listen(bannerBtn, 'click', function() {
            if (filterMode) {
                // Снять режим "по фильтру"
                filterMode = false;
                selectedIds.clear();
                trashCheckboxes.forEach(cb => { cb.checked = false; });
                if (selectAllCheckbox) selectAllCheckbox.checked = false;
            } else {
                // Включить режим "по фильтру"
                filterMode = true;
            }
            updateSelectedCount();
        });
    }

    trashCheckboxes.forEach(checkbox => {
        listen(checkbox, 'change', function() {
            // Любое ручное изменение чекбокса выходит из режима "по фильтру"
            filterMode = false;
            const id = parseInt(this.value, 10);
            if (this.checked) selectedIds.add(id);
            else selectedIds.delete(id);
            updateSelectedCount();
        });
    });

    if (selectAllCheckbox) {
        listen(selectAllCheckbox, 'change', function() {
            filterMode = false;
            trashCheckboxes.forEach(checkbox => {
                const id = parseInt(checkbox.value, 10);
                checkbox.checked = this.checked;
                if (this.checked) selectedIds.add(id);
                else selectedIds.delete(id);
            });
            updateSelectedCount();
        });
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Восстановление
    // ─────────────────────────────────────────────────────────────────────────

    if (restoreSelectedBtn) {
        listen(restoreSelectedBtn, 'click', async function() {
            if (restoreSelectedBtn.disabled) return;

            if (filterMode) {
                if (!(await ask({
                    title: 'Восстановить все ' + formatCount(cfg.filteredTotal) + ' аккаунт(ов) по текущему фильтру?',
                    confirmText: 'Восстановить'
                }))) return;
                restoreSelectedBtn.disabled = true;
                runMutation(() => restoreByFilter());
                return;
            }

            if (selectedIds.size === 0) return;
            // Список берём ДО вопроса: что человек подтвердил, то и восстановится.
            const ids = Array.from(selectedIds);
            if (!(await ask({ title: 'Восстановить ' + formatCount(ids.length) + ' аккаунт(ов)?', confirmText: 'Восстановить' }))) return;
            restoreSelectedBtn.disabled = true;
            runMutation(() => restoreAccounts(ids));
        });
    }

    document.querySelectorAll('.restore-btn').forEach(btn => {
        listen(btn, 'click', async function() {
            const id = parseInt(this.dataset.id, 10);
            if (!(await ask({ title: 'Восстановить этот аккаунт?', confirmText: 'Восстановить' }))) return;
            runMutation(() => restoreAccounts([id]));
        });
    });

    async function restoreAccounts(ids) {
        if (restoreAccounts.busy) return;
        restoreAccounts.busy = true;
        const originalLabel = restoreSelectedBtn ? restoreSelectedBtn.innerHTML : '';
        try {
            if (restoreSelectedBtn) restoreSelectedBtn.disabled = true;
            let totalRestored = 0;

            for (let i = 0; i < ids.length; i += BATCH) {
                if (restoreSelectedBtn) restoreSelectedBtn.textContent = 'Восстанавливаем: ' + i + ' / ' + ids.length;
                const batch = ids.slice(i, i + BATCH);
                const data = await postJson(window.getTableAwareUrl('restore.php'), {
                    ids: batch, csrf: getCsrfToken()
                });
                if (data.success) totalRestored += (data.restored_count || batch.length);
                else throw new Error(data.error || 'Ошибка восстановления');
            }

            notify('Восстановлено ' + formatCount(totalRestored) + ' аккаунт(ов)', 'success');
            ids.forEach(id => selectedIds.delete(id));
            removeRows(ids);
            updateSelectedCount();
        } catch (error) {
            log('error', 'Restore error:', error.message);
            notify('Ошибка при восстановлении: ' + error.message, 'error');
        } finally {
            restoreAccounts.busy = false;
            if (restoreSelectedBtn) restoreSelectedBtn.innerHTML = originalLabel;
            if (restoreSelectedBtn) restoreSelectedBtn.disabled = (filterMode ? false : selectedIds.size === 0);
        }
    }

    async function restoreByFilter() {
        const originalLabel = restoreSelectedBtn ? restoreSelectedBtn.innerHTML : '';
        if (restoreSelectedBtn) restoreSelectedBtn.textContent = 'Восстанавливаем…';
        try {
            const data = await postJson(window.getTableAwareUrl('restore.php'), {
                scope: 'filter', filter: cfg.filterParams, csrf: getCsrfToken()
            });
            if (!data.success) throw new Error(data.error || 'Ошибка восстановления');
            notify('Восстановлено ' + formatCount(data.restored_count) + ' аккаунт(ов)', 'success');
        } catch (error) {
            log('error', 'Restore by filter error:', error.message);
            notify('Ошибка при восстановлении: ' + error.message, 'error');
        } finally {
            if (restoreSelectedBtn) restoreSelectedBtn.innerHTML = originalLabel;
            if (restoreSelectedBtn) restoreSelectedBtn.disabled = false;
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Окончательное удаление
    // ─────────────────────────────────────────────────────────────────────────

    if (deletePermanentlyBtn) {
        listen(deletePermanentlyBtn, 'click', async function() {
            if (deletePermanentlyBtn.disabled) return;

            if (filterMode) {
                // Необратимо + массово → typed-confirm (ввести число).
                openTypedConfirm(
                    cfg.filteredTotal,
                    'Вы собираетесь НАВСЕГДА удалить все ' + formatCount(cfg.filteredTotal) + ' аккаунт(ов) по текущему фильтру. Это действие необратимо.',
                    function() { runMutation(() => deletePermanentlyByFilter()); }
                );
                return;
            }

            if (selectedIds.size === 0) return;
            // Список берём ДО вопросов: что человек подтвердил, то и удалится.
            const ids = Array.from(selectedIds);
            if (!(await askTwice(
                { title: 'Удалить навсегда ' + formatCount(ids.length) + ' аккаунт(ов)?', message: 'Это действие нельзя отменить.' },
                { title: 'Вы действительно уверены?', message: 'Вернуть удалённые аккаунты будет невозможно.' }
            ))) return;
            deletePermanentlyBtn.disabled = true;
            runMutation(() => deletePermanently(ids));
        });
    }

    document.querySelectorAll('.delete-permanent-btn').forEach(btn => {
        listen(btn, 'click', async function() {
            const id = parseInt(this.dataset.id, 10);
            if (!(await askTwice(
                { title: 'Удалить этот аккаунт навсегда?', message: 'Это действие нельзя отменить.' },
                { title: 'Вы действительно уверены?', message: 'Вернуть удалённый аккаунт будет невозможно.' }
            ))) return;
            runMutation(() => deletePermanently([id]));
        });
    });

    async function deletePermanently(ids) {
        try {
            if (deletePermanentlyBtn) deletePermanentlyBtn.disabled = true;
            let totalDeleted = 0;

            for (let i = 0; i < ids.length; i += BATCH) {
                const batch = ids.slice(i, i + BATCH);
                const data = await postJson(window.getTableAwareUrl('delete_permanent.php'), {
                    ids: batch, csrf: getCsrfToken()
                });
                if (data.success) totalDeleted += (data.deleted_count || batch.length);
                else throw new Error(data.error || 'Ошибка удаления');
            }

            notify('Окончательно удалено ' + formatCount(totalDeleted) + ' аккаунт(ов)', 'success');
            ids.forEach(id => selectedIds.delete(id));
            removeRows(ids, true);
            updateSelectedCount();
        } catch (error) {
            log('error', 'Delete permanent error:', error.message);
            notify('Ошибка при удалении: ' + error.message, 'error');
        } finally {
            if (deletePermanentlyBtn) deletePermanentlyBtn.disabled = (filterMode ? false : selectedIds.size === 0);
        }
    }

    /**
     * Удаление по фильтру — сервер режет чанками с кэпом за вызов, клиент повторяет,
     * пока remaining > 0 (как chunked-export).
     */
    async function deletePermanentlyByFilter() {
        let totalDeleted = 0;
        let guard = 0;
        try {
            while (true) {
                guard++;
                if (guard > 1000) throw new Error('Слишком много итераций удаления');
                const data = await postJson(window.getTableAwareUrl('delete_permanent.php'), {
                    scope: 'filter', filter: cfg.filterParams, csrf: getCsrfToken()
                });
                if (!data.success) throw new Error(data.error || 'Ошибка удаления');
                totalDeleted += (data.deleted_count || 0);
                if ((data.remaining || 0) <= 0 || (data.deleted_count || 0) === 0) break;
            }
            notify('Окончательно удалено ' + formatCount(totalDeleted) + ' аккаунт(ов)', 'success');
        } catch (error) {
            log('error', 'Delete by filter error:', error.message);
            notify('Ошибка при удалении: ' + error.message, 'error');
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Полная очистка корзины
    // ─────────────────────────────────────────────────────────────────────────

    if (emptyTrashBtn) {
        listen(emptyTrashBtn, 'click', async function() {
            if (emptyTrashBtn.disabled) return;
            if (!(await askTwice(
                { title: 'Удалить навсегда ВСЕ аккаунты из корзины?', message: 'Это действие нельзя отменить.', confirmText: 'Очистить корзину' },
                { title: 'Вы действительно уверены?', message: 'Корзина будет очищена целиком, вернуть аккаунты будет невозможно.', confirmText: 'Да, очистить корзину' }
            ))) return;
            emptyTrashBtn.disabled = true;
            runMutation(() => emptyTrash());
        });
    }

    async function emptyTrash() {
        try {
            emptyTrashBtn.disabled = true;
            if (restoreSelectedBtn) restoreSelectedBtn.disabled = true;
            if (deletePermanentlyBtn) deletePermanentlyBtn.disabled = true;

            const data = await postJson(window.getTableAwareUrl('empty_trash.php'), { csrf: getCsrfToken() });
            if (data.success) {
                notify('Корзина очищена. Удалено ' + formatCount(data.deleted_count) + ' аккаунт(ов)', 'success');
            } else {
                throw new Error(data.error || 'Ошибка очистки корзины');
            }
        } catch (error) {
            log('error', 'Empty trash error:', error.message);
            notify('Ошибка при очистке корзины: ' + (error.message || 'Неизвестная ошибка'), 'error');
        } finally {
            emptyTrashBtn.disabled = false;
            if (restoreSelectedBtn) restoreSelectedBtn.disabled = selectedIds.size === 0;
            if (deletePermanentlyBtn) deletePermanentlyBtn.disabled = selectedIds.size === 0;
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Retention: сохранение настроек + ручная очистка старых
    // ─────────────────────────────────────────────────────────────────────────
    const retentionEnabled = document.getElementById('retentionEnabled');
    const retentionDays = document.getElementById('retentionDays');
    const saveRetentionBtn = document.getElementById('saveRetentionBtn');
    const purgeOldBtn = document.getElementById('purgeOldBtn');

    if (saveRetentionBtn) {
        listen(saveRetentionBtn, 'click', async function() {
            const days = parseInt(retentionDays.value, 10);
            if (isNaN(days) || days < 1) { notify('Укажите корректное число дней (>= 1)', 'error'); return; }
            saveRetentionBtn.disabled = true;
            try {
                const data = await postJson(window.getTableAwareUrl('trash_settings.php'), {
                    enabled: !!retentionEnabled.checked,
                    days: days,
                    csrf: getCsrfToken()
                });
                if (!data.success) throw new Error(data.error || 'Ошибка сохранения');
                notify('Настройки автоочистки сохранены', 'success');
                cfg.retention = { enabled: data.enabled, days: data.days };
            } catch (error) {
                log('error', 'Save retention error:', error.message);
                notify('Ошибка сохранения: ' + error.message, 'error');
            } finally {
                saveRetentionBtn.disabled = false;
            }
        });
    }

    if (purgeOldBtn) {
        listen(purgeOldBtn, 'click', async function() {
            const days = parseInt(retentionDays.value, 10);
            if (isNaN(days) || days < 1) { notify('Укажите корректное число дней (>= 1)', 'error'); return; }
            if (!(await askTwice(
                { title: 'Удалить навсегда все записи корзины старше ' + days + ' дн.?', message: 'Это действие необратимо.' },
                { title: 'Подтвердите удаление', message: 'Записи старше ' + days + ' дн. будут удалены безвозвратно.' }
            ))) return;

            await runMutation(async () => {
                purgeOldBtn.disabled = true;
                const original = purgeOldBtn.innerHTML;
                purgeOldBtn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i> Очистка…';
                let totalDeleted = 0, guard = 0;
                try {
                    while (true) {
                        guard++;
                        if (guard > 1000) throw new Error('Слишком много итераций');
                        const data = await postJson(window.getTableAwareUrl('purge_old.php'), { days: days, csrf: getCsrfToken() });
                        if (!data.success) throw new Error(data.error || 'Ошибка очистки');
                        totalDeleted += (data.deleted_count || 0);
                        if ((data.remaining || 0) <= 0 || (data.deleted_count || 0) === 0) break;
                    }
                    notify('Удалено ' + formatCount(totalDeleted) + ' аккаунт(ов) старше ' + days + ' дн.', 'success');
                } catch (error) {
                    log('error', 'Purge old error:', error.message);
                    notify('Ошибка очистки: ' + error.message, 'error');
                } finally {
                    purgeOldBtn.disabled = false;
                    purgeOldBtn.innerHTML = original;
                }
            });
        });
    }

    // ─────────────────────────────────────────────────────────────────────────
    // История изменений (аудит)
    // ─────────────────────────────────────────────────────────────────────────
    const historyModalEl = document.getElementById('historyModal');
    const historyBody = document.getElementById('historyBody');
    const historyAccountId = document.getElementById('historyAccountId');
    let historyModal = null;
    if (historyModalEl && window.bootstrap) historyModal = bootstrap.Modal.getOrCreateInstance(historyModalEl);

    document.querySelectorAll('.history-btn').forEach(btn => {
        listen(btn, 'click', function() {
            const id = parseInt(this.dataset.id, 10);
            openHistory(id);
        });
    });

    async function openHistory(id) {
        if (historyAccountId) historyAccountId.textContent = '#' + id;
        if (historyBody) historyBody.innerHTML = '<div class="text-center text-muted py-4"><i class="fas fa-spinner fa-spin me-2"></i>Загрузка…</div>';
        if (historyModal) historyModal.show();

        try {
            const resp = await fetch('trash_history.php?id=' + encodeURIComponent(id), {
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            const data = await resp.json();
            if (!data.success) throw new Error(data.error || 'Ошибка загрузки истории');
            renderHistory(data);
        } catch (error) {
            log('error', 'History error:', error.message);
            if (historyBody) historyBody.innerHTML = '<div class="text-danger py-3"><i class="fas fa-exclamation-circle me-2"></i>' + escapeHtml(error.message) + '</div>';
        }
    }

    function renderHistory(data) {
        if (!historyBody) return;
        const rows = data.history || [];

        let head = '';
        if (data.deleted_by || data.deleted_at) {
            head = '<div class="alert alert-light border mb-3 mb-0">' +
                '<i class="fas fa-user-slash me-2 text-danger"></i>Удалил: <strong>' +
                escapeHtml(data.deleted_by || 'неизвестно') + '</strong>' +
                (data.deleted_at ? ' <span class="text-muted">(' + escapeHtml(data.deleted_at) + ')</span>' : '') +
                '</div>';
        }

        if (rows.length === 0) {
            historyBody.innerHTML = head + '<div class="text-muted text-center py-3">Записи истории не найдены. Возможно, аккаунт удалён до включения аудита.</div>';
            return;
        }

        const items = rows.map(function(r) {
            const field = escapeHtml(r.field_name || '');
            const oldV = escapeHtml(r.old_value || '');
            const newV = escapeHtml(r.new_value || '');
            const by = escapeHtml(r.changed_by || 'system');
            const at = escapeHtml(r.changed_at || '');
            const ip = r.ip_address ? ' · ' + escapeHtml(r.ip_address) : '';

            let change;
            if (field === 'deleted_at') {
                change = newV ? 'Удалён' : 'Восстановлен';
            } else if (field === 'delete_note') {
                change = 'Причина: ' + (newV || '—');
            } else {
                change = '<span class="text-muted">' + (oldV || '∅') + '</span> → <span class="fw-medium">' + (newV || '∅') + '</span>';
            }

            return '<div class="history-item">' +
                '<div class="history-field">' + field + '</div>' +
                '<div class="history-change">' + change + '</div>' +
                '<div class="history-meta">' + at + ' · ' + by + ip + '</div>' +
                '</div>';
        }).join('');

        historyBody.innerHTML = head + items;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Typed-confirm модалка (необратимое массовое удаление по фильтру)
    // ─────────────────────────────────────────────────────────────────────────
    const confirmModalEl = document.getElementById('confirmDeleteModal');
    const confirmInput = document.getElementById('confirmDeleteInput');
    const confirmOk = document.getElementById('confirmDeleteOk');
    const confirmText = document.getElementById('confirmDeleteText');
    const confirmNumber = document.getElementById('confirmDeleteNumber');
    let confirmModal = null;
    let confirmExpected = 0;
    let confirmCallback = null;
    if (confirmModalEl && window.bootstrap) confirmModal = bootstrap.Modal.getOrCreateInstance(confirmModalEl);

    function openTypedConfirm(expectedNumber, text, onConfirm) {
        confirmExpected = expectedNumber;
        confirmCallback = onConfirm;
        if (confirmText) confirmText.textContent = text;
        if (confirmNumber) confirmNumber.textContent = String(expectedNumber);
        if (confirmInput) confirmInput.value = '';
        if (confirmOk) confirmOk.disabled = true;
        if (confirmModal) confirmModal.show();
    }

    if (confirmInput) {
        listen(confirmInput, 'input', function() {
            confirmOk.disabled = (parseInt(this.value, 10) !== confirmExpected);
        });
    }
    if (confirmOk) {
        listen(confirmOk, 'click', function() {
            if (parseInt(confirmInput.value, 10) !== confirmExpected) return;
            if (confirmModal) confirmModal.hide();
            const cb = confirmCallback;
            confirmCallback = null;
            if (typeof cb === 'function') cb();
        });
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Утилиты
    // ─────────────────────────────────────────────────────────────────────────

    async function postJson(url, body) {
        const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(body)
        });
        const contentType = response.headers.get('content-type') || '';
        if (!contentType.includes('application/json')) {
            const text = await response.text().catch(() => '');
            throw new Error('Сервер вернул некорректный ответ (HTTP ' + response.status + '): ' + text.substring(0, 200));
        }
        const data = await response.json();
        if (!response.ok && !data.error) {
            throw new Error('HTTP ' + response.status);
        }
        return data;
    }

    function removeRows(ids, fade) {
        const motion = fade && !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        const positions = motion ? Array.from(document.querySelectorAll('tr[data-id]')).map(row => [row, row.getBoundingClientRect().top]) : [];
        ids.forEach(function(id) {
            const row = document.querySelector('tr[data-id="' + id + '"]');
            if (!row) return;
            row.remove();
        });
        const moves = positions.filter(([row]) => row.isConnected).map(([row, top]) => [row, top - row.getBoundingClientRect().top]);
        moves.forEach(([row, dy]) => {
            if (dy && row.animate) row.animate([{ transform: `translateY(${dy}px)` }, { transform: 'none' }], { duration: 360, easing: 'cubic-bezier(.16,1,.3,1)' });
        });
    }

    function escapeHtml(s) {
        return String(s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    /**
     * Суточная автоочистка — фоновым запросом, уже после открытия страницы.
     *
     * Раньше сервер удалял записи внутри запроса самой страницы, и на хостинге
     * это держало переход в корзину, пока шло удаление (15.09.2026 — 2 606 записей,
     * страница открывалась очень долго). Теперь страница открывается сразу.
     * Сервер сам перепроверяет, пора ли; флаг autoPurgeDue — только подсказка.
     * Запускается один раз за жизнь страницы: initializeTrash() зовётся заново
     * после каждого обновления списка.
     */
    async function runAutoPurge() {
        if (!cfg.autoPurgeDue || autoPurgeStarted) return;
        autoPurgeStarted = true;
        try {
            const data = await postJson(window.getTableAwareUrl('purge_old.php'), { auto: true, csrf: getCsrfToken() });
            if (!data.success) throw new Error(data.error || 'Ошибка автоочистки');
            const deleted = data.deleted_count || 0;
            if (data.skipped || deleted === 0) return;
            const n10 = deleted % 10, n100 = deleted % 100;
            const word = n10 === 1 && n100 !== 11 ? 'запись' : (n10 >= 2 && n10 <= 4 && (n100 < 12 || n100 > 14) ? 'записи' : 'записей');
            notify('Автоочистка удалила навсегда ' + deleted.toLocaleString('ru-RU') + ' ' + word + ' старше ' + data.days + ' дн.', 'info');
            // Список и предупреждение устарели. Не трогаем, если человек уже
            // что-то выбрал или выполняет действие, — перерисовка сбросила бы выбор.
            if (!operationBusy && selectedIds.size === 0 && !filterMode) {
                await window.refreshAccountList('trash');
            }
        } catch (error) {
            // Страница уже открыта и работает; попытка повторится при следующем заходе.
            log('warn', 'Auto purge error:', error.message);
        }
    }

    // init
    updateSelectedCount();
    runAutoPurge();
}
document.addEventListener('DOMContentLoaded', initializeTrash);
window.addEventListener('account-list:updated', event => {
    if (event.detail.kind === 'trash') initializeTrash();
});
