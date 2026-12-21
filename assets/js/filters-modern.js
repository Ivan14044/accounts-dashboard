/**
 * JavaScript для современных фильтров
 * Обработка interactions, animations, ripple effects
 */

/**
 * Экранирование для вывода в HTML — и в текст, и В АТРИБУТ.
 * Прежний вариант (textContent → innerHTML) не трогал кавычки, а значение
 * статуса из адреса встаёт в data-status-value="…": ссылка с кавычкой в
 * статусе подсовывала чипу свой обработчик (06.12.2026, стенд). Стережёт
 * tests/filters-escape.test.cjs.
 *
 * @param {*} str любое значение; null/undefined — пустая строка
 * @return {string}
 */
function escapeHtml(str) {
    if (str == null) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

// ========================================
// УНИВЕРСАЛЬНАЯ РАБОТА СО СТАТУСАМИ В URL
// ========================================
// PHP может отдавать статусы в трёх формах:
//   status=foo,bar           — CSV-строкой
//   status[]=foo&status[]=bar — массивом без индексов (HTML-форма, JS-код)
//   status[0]=foo&status[1]=bar — индексированным массивом (http_build_query, пагинация)
// JS-код раньше работал только с status[], из-за чего status[N] оставался
// в URL после удаления чипа / сброса / синхронизации формы и фильтр продолжал
// применяться на бэкенде.

/**
 * Вернуть массив выбранных статусов из URL, объединяя все формы передачи.
 * Дубликаты убираются.
 * @param {URL|URLSearchParams} src
 * @returns {string[]}
 */
function getStatusValuesFromUrl(src) {
    const params = src instanceof URL ? src.searchParams : src;
    if (!params) return [];
    const values = [];
    const seen = new Set();
    const push = function(v) {
        if (v == null) return;
        const s = String(v);
        if (s === '' || seen.has(s)) return;
        seen.add(s);
        values.push(s);
    };
    params.forEach(function(value, key) {
        if (key === 'status[]' || /^status\[\d+\]$/.test(key)) {
            push(value);
        } else if (key === 'status') {
            String(value).split(',').forEach(function(v) { push(v.trim()); });
        }
    });
    return values;
}

/**
 * Удалить из URL все ключи статуса (status, status[], status[0], status[1], ...).
 * Используется перед записью статусов в канонической форме status[].
 * @param {URL} url
 */
function deleteAllStatusKeys(url) {
    if (!url || !url.searchParams) return;
    const keys = new Set();
    url.searchParams.forEach(function(_value, key) {
        if (key === 'status' || key === 'status[]' || /^status\[\d+\]$/.test(key)) {
            keys.add(key);
        }
    });
    keys.forEach(function(k) { url.searchParams.delete(k); });
}

window.getStatusValuesFromUrl = getStatusValuesFromUrl;
window.deleteAllStatusKeys = deleteAllStatusKeys;

// ========================================
// УПРАВЛЕНИЕ CHIPS (Активные фильтры)
// ========================================

/**
 * Построить HTML чипов активных фильтров по текущему URL.
 * Вызывается после refreshDashboardData(), чтобы блок «Активные фильтры» соответствовал URL.
 */
function reconcileFilterChips(listEl, markup) {
    Array.from(listEl.childNodes).forEach(node => {
        if (node.nodeType === 3 && !node.textContent.trim()) node.remove();
    });
    const template = document.createElement('template');
    template.innerHTML = markup;
    const key = el => [el.dataset.filter, el.dataset.statusValue || '', el.textContent.trim()].join('|');
    const current = new Map(Array.from(listEl.children).filter(el => !el.hasAttribute('data-exiting')).map(el => [key(el), el]));
    // После ответа сервера набор часто уже отрисован при нажатии.
    // Не перемещаем те же узлы (это теряло фокус и заставляло считать layout).
    const existingChips = Array.from(current.values());
    const nextChips = Array.from(template.content.children);
    if (nextChips.length === existingChips.length &&
        nextChips.every((el, i) => key(el) === key(existingChips[i]))) return;
    const positions = new Map(existingChips.map(el => [el, el.getBoundingClientRect()]));
    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const animate = (el, frames, duration) => {
        if (!el.animate || reduced) return null;
        el.getAnimations().forEach(animation => animation.cancel());
        return el.animate(frames, { duration, easing: 'cubic-bezier(0.16, 1, 0.3, 1)' });
    };
    const added = [];
    const retained = [];
    nextChips.forEach(next => {
        const id = key(next);
        const existing = current.get(id);
        const el = existing || next;
        current.delete(id);
        listEl.appendChild(el);
        (existing ? retained : added).push(el);
    });
    current.forEach(el => {
        const rect = positions.get(el);
        const parent = listEl.getBoundingClientRect();
        el.setAttribute('data-exiting', '');
        el.setAttribute('aria-hidden', 'true');
        el.inert = true;
        Object.assign(el.style, { position: 'absolute', left: (rect.left - parent.left + listEl.scrollLeft) + 'px', top: (rect.top - parent.top) + 'px', width: rect.width + 'px', pointerEvents: 'none' });
        const animation = animate(el, [
            { opacity: 1, transform: 'translateY(0) scale(1)', clipPath: 'inset(0 0 round 999px)' },
            { opacity: 0, transform: 'translateY(2px) scale(.92)', clipPath: 'inset(12% 42% round 999px)' }
        ], 140);
        if (animation) animation.finished.then(() => el.remove(), () => el.remove());
        else el.remove();
    });
    retained.forEach(el => {
        const before = positions.get(el);
        const after = el.getBoundingClientRect();
        const dx = before.left - after.left;
        if (Math.abs(dx) > 1) animate(el, [{ transform: 'translateX(' + dx + 'px)' }, { transform: 'translateX(0)' }], 170);
    });
    added.forEach(el => {
        // A rounded seed opens into the pill; its text stays undistorted.
        animate(el, [
            { opacity: 0, transform: 'translateY(5px) scale(.94)', clipPath: 'inset(18% 43% round 999px)', offset: 0 },
            { opacity: 1, transform: 'translateY(1px) scale(.99)', clipPath: 'inset(2% 13% round 999px)', offset: .45 },
            { opacity: 1, transform: 'translateY(0) scale(1)', clipPath: 'inset(0 0 round 999px)', offset: 1 }
        ], 200);
        if (el.animate && !reduced) {
            Array.from(el.children).forEach(child => child.animate([
                { opacity: 0, transform: 'translateY(2px)' },
                { opacity: 1, transform: 'translateY(0)' }
            ], { duration: 130, delay: 35, fill: 'backwards', easing: 'cubic-bezier(0.16, 1, 0.3, 1)' }));
        }
    });
}

function filterRangeLabel(from, to) {
    if (from === '') return 'до ' + to;
    if (to === '') return 'от ' + from;
    return from + '–' + to;
}

function renderActiveFiltersFromUrl() {
    const listEl = document.getElementById('activeFiltersList');
    const sectionEl = document.getElementById('activeFiltersSection');
    if (!listEl) return;

    const params = new URLSearchParams(window.location.search);
    const chips = [];

    // Поиск
    const q = params.get('q');
    if (q !== null && q !== '') {
        const short = q.length > 20 ? q.substring(0, 20) + '...' : q;
        chips.push('<div class="filter-chip" data-filter="q"><i class="fas fa-search filter-chip-icon"></i><span>Поиск: "' + escapeHtml(short) + '"</span><button class="filter-chip-remove" title="Удалить">&times;</button></div>');
    }

    // Пустой статус
    if (params.get('empty_status') === '1') {
        chips.push('<div class="filter-chip" data-filter="status" data-status-value="__empty__"><i class="fas fa-exclamation-triangle filter-chip-icon"></i><span>Пустой статус</span><button class="filter-chip-remove" title="Удалить">&times;</button></div>');
    }

    // Статусы (учитываем все формы: status, status[], status[N])
    const statuses = getStatusValuesFromUrl(params);
    statuses.forEach(function (st) {
        if (st !== '' && st !== '__empty__') {
            chips.push('<div class="filter-chip" data-filter="status" data-status-value="' + escapeHtml(st) + '"><i class="fas fa-tag filter-chip-icon"></i><span>' + escapeHtml(st) + '</span><button class="filter-chip-remove" title="Удалить">&times;</button></div>');
        }
    });

    // Булевы и одиночные фильтры (название, иконка, подпись)
    const simpleFilters = [
        ['has_email', 'fa-envelope', 'Есть Email'],
        ['has_two_fa', 'fa-shield-alt', 'Есть 2FA'],
        ['has_token', 'fa-key', 'Есть Token'],
        ['has_fan_page', 'fa-flag', 'Есть Fan Page'],
        ['has_avatar', 'fa-image', 'Есть Аватар'],
        ['has_password', 'fa-lock', 'Есть Пароль'],
        ['has_passkey', 'fa-fingerprint', 'Есть Passkey'],
        ['has_cover', 'fa-image', 'Есть Обложка'],
        ['full_filled', 'fa-check-circle', 'Полностью заполненные'],
        ['favorites_only', 'fa-star', 'Только избранные']
    ];
    simpleFilters.forEach(function (item) {
        const name = item[0], icon = item[1], label = item[2];
        const val = params.get(name);
        if (val !== null && val !== '') {
            chips.push('<div class="filter-chip" data-filter="' + name + '"><i class="fas ' + icon + ' filter-chip-icon"></i><span>' + escapeHtml(label) + '</span><button class="filter-chip-remove" title="Удалить">&times;</button></div>');
        }
    });

    // Телефон удалён / не удалён — отдельно от simpleFilters: подпись зависит
    // от значения, а не только от факта присутствия параметра в URL.
    const phoneRemovedLabels = { yes: 'Телефон удалён', no: 'Телефон не удалён' };
    const phoneRemoved = params.get('phone_removed');
    if (phoneRemoved && phoneRemovedLabels[phoneRemoved]) {
        chips.push('<div class="filter-chip" data-filter="phone_removed"><i class="fas fa-phone-slash filter-chip-icon"></i><span>' + escapeHtml(phoneRemovedLabels[phoneRemoved]) + '</span><button class="filter-chip-remove" title="Удалить">&times;</button></div>');
    }

    // Диапазоны
    const pharmaFrom = params.get('pharma_from') || '';
    const pharmaTo = params.get('pharma_to') || '';
    if (pharmaFrom !== '' || pharmaTo !== '') {
        chips.push('<div class="filter-chip" data-filter="pharma"><i class="fas fa-pills filter-chip-icon"></i><span>Pharma: ' + escapeHtml(filterRangeLabel(pharmaFrom, pharmaTo)) + '</span><button class="filter-chip-remove" title="Удалить">&times;</button></div>');
    }
    const friendsFrom = params.get('friends_from') || '';
    const friendsTo = params.get('friends_to') || '';
    if (friendsFrom !== '' || friendsTo !== '') {
        chips.push('<div class="filter-chip" data-filter="friends"><i class="fas fa-users filter-chip-icon"></i><span>Друзья: ' + escapeHtml(filterRangeLabel(friendsFrom, friendsTo)) + '</span><button class="filter-chip-remove" title="Удалить">&times;</button></div>');
    }
    const yearFrom = params.get('year_created_from') || '';
    const yearTo = params.get('year_created_to') || '';
    if (yearFrom !== '' || yearTo !== '') {
        chips.push('<div class="filter-chip" data-filter="year_created"><i class="fas fa-calendar filter-chip-icon"></i><span>Год: ' + escapeHtml(filterRangeLabel(yearFrom, yearTo)) + '</span><button class="filter-chip-remove" title="Удалить">&times;</button></div>');
    }
    const fpYearFrom = params.get('fp_year_from') || '';
    const fpYearTo = params.get('fp_year_to') || '';
    if (fpYearFrom !== '' || fpYearTo !== '') {
        chips.push('<div class="filter-chip" data-filter="fp_year"><i class="fas fa-flag filter-chip-icon"></i><span>Год FP: ' + escapeHtml(filterRangeLabel(fpYearFrom, fpYearTo)) + '</span><button class="filter-chip-remove" title="Удалить">&times;</button></div>');
    }
    const limitRkFrom = params.get('limit_rk_from') || '';
    const limitRkTo = params.get('limit_rk_to') || '';
    if (limitRkFrom !== '' || limitRkTo !== '') {
        chips.push('<div class="filter-chip" data-filter="limit_rk"><i class="fas fa-chart-line filter-chip-icon"></i><span>Limit RK: ' + escapeHtml(filterRangeLabel(limitRkFrom, limitRkTo)) + '</span><button class="filter-chip-remove" title="Удалить">&times;</button></div>');
    }
    const bmFrom = params.get('bm_from') || '';
    const bmTo = params.get('bm_to') || '';
    if (bmFrom !== '' || bmTo !== '') {
        chips.push('<div class="filter-chip" data-filter="bm_range"><i class="fas fa-briefcase filter-chip-icon"></i><span>БМ: ' + escapeHtml(filterRangeLabel(bmFrom, bmTo)) + '</span><button class="filter-chip-remove" title="Удалить">&times;</button></div>');
    }
    const bmStatusVal = params.get('bm_status') || '';
    const bmStatusLabels = { has_valid: 'БМ: есть валидный', has_ban: 'БМ: есть в бане', only_valid: 'БМ: только валидные' };
    if (bmStatusVal !== '' && bmStatusVal !== 'any' && bmStatusLabels[bmStatusVal]) {
        chips.push('<div class="filter-chip" data-filter="bm_status"><i class="fas fa-briefcase filter-chip-icon"></i><span>' + escapeHtml(bmStatusLabels[bmStatusVal]) + '</span><button class="filter-chip-remove" title="Удалить">&times;</button></div>');
    }

    // Одиночные с подписью из значения
    const statusMarketplace = params.get('status_marketplace');
    if (statusMarketplace !== null && statusMarketplace !== '') {
        chips.push('<div class="filter-chip" data-filter="status_marketplace"><i class="fas fa-store filter-chip-icon"></i><span>Marketplace: ' + escapeHtml(statusMarketplace) + '</span><button class="filter-chip-remove" title="Удалить">&times;</button></div>');
    }
    const currency = params.get('currency');
    if (currency !== null && currency !== '') {
        chips.push('<div class="filter-chip" data-filter="currency"><i class="fas fa-coins filter-chip-icon"></i><span>Currency: ' + escapeHtml(currency) + '</span><button class="filter-chip-remove" title="Удалить">&times;</button></div>');
    }
    const geo = params.get('geo');
    if (geo !== null && geo !== '') {
        const geoLabel = geo === '__empty__' ? 'Не указано' : geo;
        chips.push('<div class="filter-chip" data-filter="geo"><i class="fas fa-globe filter-chip-icon"></i><span>Geo: ' + escapeHtml(geoLabel) + '</span><button class="filter-chip-remove" title="Удалить">&times;</button></div>');
    }
    const statusRk = params.get('status_rk');
    if (statusRk !== null && statusRk !== '') {
        const rkLabel = statusRk === '__empty__' ? 'Не указано' : statusRk;
        chips.push('<div class="filter-chip" data-filter="status_rk"><i class="fas fa-tag filter-chip-icon"></i><span>Status RK: ' + escapeHtml(rkLabel) + '</span><button class="filter-chip-remove" title="Удалить">&times;</button></div>');
    }

    reconcileFilterChips(listEl, chips.join(''));

    if (sectionEl) setActiveFiltersShown(sectionEl, chips.length > 0);

    // Показываем / скрываем кнопку "Сбросить все" вместе с секцией чипов
    var resetBtn = document.getElementById('resetAllFiltersBtn');
    if (resetBtn) {
        resetBtn.style.display = '';
        resetBtn.style.visibility = chips.length > 0 ? 'visible' : 'hidden';
    }

    const badgeEl = document.querySelector('.filters-modern-badge');
    if (badgeEl) {
        badgeEl.textContent = String(chips.length);
        badgeEl.style.display = chips.length > 0 ? '' : 'none';
    }

    const ranges = document.getElementById('rangeFiltersBody');
    const rangeBadge = document.querySelector('.range-filters-count');
    if (ranges && rangeBadge) {
        let count = 0;
        ranges.querySelectorAll('input[name], select[name]').forEach(field => {
            const value = params.get(field.name);
            if (value && !(field.name === 'bm_status' && value === 'any')) count++;
        });
        rangeBadge.hidden = count === 0;
        rangeBadge.textContent = String(count);
    }

    // Анимация появления (как при первой загрузке)
    listEl.querySelectorAll('.filter-chip').forEach(function (chip, index) {
        chip.style.animationDelay = (index * 50) + 'ms';
    });
}

window.renderActiveFiltersFromUrl = renderActiveFiltersFromUrl;

/**
 * Удаление фильтра через chip
 */
function removeFilterChip(filterName) {
    // Делаем функцию глобально доступной
    if (!window.removeFilterChip) {
        window.removeFilterChip = removeFilterChip;
    }
    const url = new URL(window.location);
    
    // Удаляем параметр из URL
    switch (filterName) {
        case 'q':
            url.searchParams.delete('q');
            // Режим «только точное совпадение» привязан к конкретному запросу:
            // без запроса он бессмысленен и незаметно сузил бы следующий поиск.
            url.searchParams.delete('exact');
            break;
        case 'has_email':
            url.searchParams.delete('has_email');
            break;
        case 'has_two_fa':
            url.searchParams.delete('has_two_fa');
            break;
        case 'has_token':
            url.searchParams.delete('has_token');
            break;
        case 'has_fan_page':
            url.searchParams.delete('has_fan_page');
            // Год страницы без самой страницы не имеет смысла: снимаем и его,
            // иначе скрытый диапазон продолжал бы молча фильтровать выборку.
            url.searchParams.delete('fp_year_from');
            url.searchParams.delete('fp_year_to');
            break;
        case 'fp_year':
            url.searchParams.delete('fp_year_from');
            url.searchParams.delete('fp_year_to');
            break;
        case 'has_avatar':
            url.searchParams.delete('has_avatar');
            break;
        case 'has_password':
            url.searchParams.delete('has_password');
            break;
        case 'has_cover':
            url.searchParams.delete('has_cover');
            break;
        case 'has_passkey':
            url.searchParams.delete('has_passkey');
            break;
        case 'phone_removed':
            url.searchParams.delete('phone_removed');
            break;
        case 'bm_range':
            url.searchParams.delete('bm_from');
            url.searchParams.delete('bm_to');
            break;
        case 'bm_status':
            url.searchParams.delete('bm_status');
            break;
        case 'full_filled':
            url.searchParams.delete('full_filled');
            break;
        case 'favorites_only':
            url.searchParams.delete('favorites_only');
            break;
        case 'pharma':
            url.searchParams.delete('pharma_from');
            url.searchParams.delete('pharma_to');
            break;
        case 'friends':
            url.searchParams.delete('friends_from');
            url.searchParams.delete('friends_to');
            break;
        case 'year_created':
            url.searchParams.delete('year_created_from');
            url.searchParams.delete('year_created_to');
            break;
        case 'limit_rk':
            url.searchParams.delete('limit_rk_from');
            url.searchParams.delete('limit_rk_to');
            break;
        case 'status_marketplace':
            url.searchParams.delete('status_marketplace');
            break;
        case 'currency':
            url.searchParams.delete('currency');
            break;
        case 'geo':
            url.searchParams.delete('geo');
            break;
        case 'status_rk':
            url.searchParams.delete('status_rk');
            break;
        default:
            (typeof logger !== 'undefined' ? logger.warn : console.warn)('Unknown filter:', filterName);
            return;
    }
    
    url.searchParams.set('page', '1');
    applyFiltersWithoutReload(url);
}

/**
 * Синхронизировать все элементы формы фильтров по текущему URL.
 * Вызывается после любого изменения URL, чтобы DOM всегда соответствовал параметрам.
 * Решает баги: удаление chip не снимало чекбокс; применение сохранённого фильтра не обновляло форму.
 */
function syncFormFromUrl() {
    var form = document.getElementById('filtersForm');
    if (!form) return;
    var params = new URLSearchParams(window.location.search);

    // Статусы (учитываем все формы: status, status[], status[N])
    var urlStatuses = getStatusValuesFromUrl(params);
    form.querySelectorAll('input.status-checkbox[name="status[]"]').forEach(function(cb) {
        var checked = urlStatuses.indexOf(cb.value) !== -1;
        if (cb.checked !== checked) cb.checked = checked;
    });
    var emptyCb = form.querySelector('input.status-checkbox[name="empty_status"]');
    if (emptyCb) {
        emptyCb.checked = params.get('empty_status') === '1';
    }
    // Подпись на кнопке списка статусов считает модуль списка (один статус —
    // его имя). Своя копия здесь уже расходилась с шаблоном и dashboard-init.js.
    if (window.DashboardStatusFilter) {
        window.DashboardStatusFilter.updateLabel();
    }

    // Быстрые фильтры (toggle-switch)
    QUICK_FILTER_PARAMS.forEach(function(name) {
        var cb = form.querySelector('input[type="checkbox"][name="' + name + '"]');
        if (!cb) return;
        var isActive = params.has(name) && params.get(name) !== '';
        cb.checked = isActive;
        var wrapper = cb.closest('.toggle-switch-wrapper');
        if (wrapper) {
            if (isActive) wrapper.classList.add('active');
            else wrapper.classList.remove('active');
        }
    });

    // Hidden-поля dropdown-фильтров + метки
    var dropdowns = [
        {name: 'status_marketplace', labelId: 'statusMarketplaceDropdownLabel', itemClass: 'status-marketplace-item', allText: 'Все статусы'},
        {name: 'currency', labelId: 'currencyDropdownLabel', itemClass: 'currency-item', allText: 'Все валюты'},
        {name: 'geo', labelId: 'geoDropdownLabel', itemClass: 'geo-item', allText: 'Все geo'},
        {name: 'status_rk', labelId: 'statusRkDropdownLabel', itemClass: 'status-rk-item', allText: 'Все статусы RK'}
    ];
    dropdowns.forEach(function(d) {
        var input = form.querySelector('input[name="' + d.name + '"]');
        var val = params.get(d.name) || '';
        if (input) input.value = val;
        var label = document.getElementById(d.labelId);
        if (label) {
            if (val === '') label.textContent = d.allText;
            else if (val === '__empty__') label.textContent = 'Не указано';
            else label.textContent = val;
        }
        document.querySelectorAll('.' + d.itemClass).forEach(function(item) {
            var itemVal = item.getAttribute('data-value');
            if (itemVal === val) item.classList.add('active');
            else item.classList.remove('active');
        });
    });

    // Поиск
    var searchInput = form.querySelector('input[name="q"]');
    if (searchInput && searchInput.value !== (params.get('q') || '')) searchInput.value = params.get('q') || '';

    // Диапазоны
    ['pharma_from','pharma_to','friends_from','friends_to','bm_from','bm_to','year_created_from','year_created_to','fp_year_from','fp_year_to','limit_rk_from','limit_rk_to'].forEach(function(name) {
        var input = form.querySelector('input[name="' + name + '"]');
        if (input && input.value !== (params.get(name) || '')) input.value = params.get(name) || '';
    });
    syncFpYearVisibility(form);

    // Телефон удалён / не удалён — синхронизируем select.
    // Без этого чужие пути изменения URL (крестик на chip, «Сбросить все»,
    // применение сохранённого фильтра) чистят параметр, а контрол продолжает
    // показывать старый выбор — форма врёт про состояние фильтра.
    var phoneRemovedSel = form.querySelector('select[name="phone_removed"]');
    if (phoneRemovedSel) {
        var phoneRemovedParam = params.get('phone_removed') || '';
        phoneRemovedSel.value = (phoneRemovedParam === 'yes' || phoneRemovedParam === 'no') ? phoneRemovedParam : '';
    }

    // Статус БМ — синхронизируем select
    var bmStatusSel = form.querySelector('select[name="bm_status"]');
    if (bmStatusSel) {
        var bmStatusParam = params.get('bm_status') || 'any';
        bmStatusSel.value = bmStatusParam;
    }

    // Per page
    var perPage = form.querySelector('select[name="per_page"]');
    if (perPage && params.get('per_page')) perPage.value = params.get('per_page');
}
window.syncFormFromUrl = syncFormFromUrl;

/**
 * Применить фильтры без перезагрузки страницы: обновить URL и подгрузить данные через AJAX.
 * После replaceState синхронизирует DOM формы, чтобы чекбоксы/инпуты соответствовали URL.
 * @param {URL} url - новый URL с параметрами фильтров
 */
function applyFiltersWithoutReload(url, options) {
    if (!url || !(url instanceof URL)) return;
    cancelPendingFilters();
    history.replaceState(null, '', url.toString());
    // Адрес уже содержит все параметры. Отправляем запрос до расчёта
    // размеров чипов и синхронизации сотен флажков в форме.
    if (typeof refreshDashboardData === 'function') {
        refreshDashboardData({ navigation: !(options && options.manual) });
    } else {
        window.location.href = url.toString();
    }
    syncFormFromUrl();
    renderActiveFiltersFromUrl();
    if (typeof window.DashboardSelection !== 'undefined' && window.DashboardSelection.clearSelection) {
        window.DashboardSelection.clearSelection();
    }
}

/**
 * Удаление конкретного статуса через chip
 */
function removeStatusChip(statusValue) {
    if (!statusValue) {
        (typeof logger !== 'undefined' ? logger.error : console.error)('removeStatusChip: statusValue is required');
        return;
    }
    
    const url = new URL(window.location);
    
    if (statusValue === '__empty__') {
        // Удаляем empty_status
        url.searchParams.delete('empty_status');
    } else {
        // Собираем текущие статусы из всех возможных форм (status, status[], status[N])
        const currentStatuses = getStatusValuesFromUrl(url);

        // Полностью зачищаем все ключи статуса в URL — иначе индексированный
        // status[0]=... оставался бы и продолжал фильтровать на бэкенде
        deleteAllStatusKeys(url);

        // Записываем обратно всё кроме удаляемого, в канонической форме status[]
        currentStatuses.forEach(function(st) {
            if (String(st) !== String(statusValue)) {
                url.searchParams.append('status[]', st);
            }
        });
    }
    
    url.searchParams.set('page', '1');
    applyFiltersWithoutReload(url);
}

// Делаем функции глобально доступными
window.removeStatusChip = removeStatusChip;
window.applyFiltersWithoutReload = applyFiltersWithoutReload;

// ========================================
// ПОЛЕ ПОИСКА
// ========================================

/**
 * Очистка поля поиска.
 * Использует AJAX-обновление вместо form.submit() (который вызывал полную перезагрузку страницы).
 */
function clearSearch() {
    var input = document.getElementById('modernSearchInput');
    if (!input) return;
    input.value = '';
    input.focus();

    var url = new URL(window.location);
    if (pendingFilters !== null && input.form) {
        applyFormFiltersWithoutReload(input.form);
        return;
    }
    if (!url.searchParams.has('q') && !url.searchParams.has('exact')) return;
    url.searchParams.delete('q');
    url.searchParams.delete('exact');
    url.searchParams.set('page', '1');
    applyFiltersWithoutReload(url);
}

// ========================================
// СБРОС ВСЕХ ФИЛЬТРОВ
// ========================================

/**
 * Показать/скрыть диапазон «Год создания Fan Page».
 *
 * Диапазон виден, когда включён тумблер Fan Page или год уже задан (например,
 * пришёл из ссылки). Скрываем через `hidden`, а не стилем: так контрол выпадает
 * и из Tab-обхода. Тумблер снимает и год — это делает обработчик ниже и
 * removeFilter('has_fan_page').
 *
 * @param {HTMLFormElement|null} form форма фильтров; null — ищем сами
 */
/**
 * Применить состояние диапазона года Fan Page: показать/скрыть инлайн-поля и
 * растянуть ячейку тумблера на место соседа. Без анимации — используется при
 * синхронизации формы из URL и на первом рендере.
 *
 * @param {HTMLFormElement|null} form форма фильтров; null — ищем сами
 * @returns {boolean} новое состояние (показан ли год)
 */
function applyFpYearState(form) {
    var cell = document.getElementById('fpQuickCell');
    var inline = document.getElementById('fpYearInline');
    if (!cell || !inline) return false;
    form = form || cell.closest('form');
    var fp = form ? form.querySelector('input[type="checkbox"][name="has_fan_page"]') : null;
    var from = inline.querySelector('input[name="fp_year_from"]');
    var to = inline.querySelector('input[name="fp_year_to"]');
    var hasYear = (from && from.value !== '') || (to && to.value !== '');
    var show = (fp && fp.checked) || hasYear;
    inline.hidden = !show;
    cell.classList.toggle('expanded', show);
    applyFpYearSpan(cell, inline, show);
    return show;
}

/**
 * Подобрать ширину открытой ячейки Fan Page под ОСТАТОК строки сетки.
 *
 * Зачем считать в JS: ширина сетки задана как repeat(auto-fit, minmax(150px,
 * 1fr)), поэтому число колонок зависит от ширины экрана, и постоянное
 * `grid-column: span 3` иногда не помещается в строку. Замер на стенде
 * 16.09.2026: на 992px в сетке пять колонок, тумблер Fan Page стоит четвёртым,
 * и ячейка на три колонки переезжала на новую строку — сетка вырастала с 73 до
 * 114px, то есть таблица под фильтрами прыгала вниз ровно так, как жаловался
 * владелец. Берём столько колонок, сколько реально осталось до конца строки
 * (но не больше трёх и не меньше двух), а если места хватает только на две —
 * прячем текст подписи, иначе она переносится на вторую строку и ячейка
 * снова становится вдвое выше соседей.
 *
 * @param {HTMLElement} cell   ячейка тумблера Fan Page
 * @param {HTMLElement} inline панель диапазона года
 * @param {boolean}     show   открыта ли панель
 */
function applyFpYearSpan(cell, inline, show) {
    cell.style.gridColumn = '';
    inline.classList.remove('compact');
    if (!show) return;
    var grid = cell.parentElement;
    if (!grid) return;
    var gs = window.getComputedStyle(grid);
    var tracks = gs.gridTemplateColumns.split(' ').map(parseFloat).filter(function (v) { return !isNaN(v); });
    var total = tracks.length;
    if (total < 2) { inline.classList.add('compact'); return; }
    var gap = parseFloat(gs.columnGap) || 0;
    // Считаем по левому краю ячейки, а не по её номеру среди детей: часть
    // тумблеров может отсутствовать (колонки нет в базе). offsetLeft не зависит
    // от transform, поэтому не врёт во время анимации соседей.
    // Мерить надо СЛОЖЕННУЮ ячейку: у растянутой позиция уже зависит от того,
    // сколько колонок мы ей дали, и расчёт зацикливается (наступили на это
    // 16.09.2026: ячейка уезжала на новую строку, offsetLeft становился 0,
    // и код каждый раз решал, что места хватает на три колонки).
    var wasExpanded = cell.classList.contains('expanded');
    cell.classList.remove('expanded');
    var left = cell.offsetLeft - grid.offsetLeft;
    if (wasExpanded) cell.classList.add('expanded');
    var acc = 0;
    var col = 1;
    for (var i = 0; i < total; i++) {
        if (Math.abs(acc - left) < 2) { col = i + 1; break; }
        acc += tracks[i] + gap;
    }
    var span = Math.min(3, Math.max(2, total - col + 1));
    cell.style.gridColumn = 'span ' + span;
    inline.classList.toggle('compact', span < 3);
}

// Старое имя оставлено как псевдоним: его зовёт syncFormFromUrl.
function syncFpYearVisibility(form) { return applyFpYearState(form); }

/**
 * Плавно перестроить сетку быстрых фильтров при появлении/скрытии поля года
 * (FLIP: запоминаем позиции ячеек до перестройки, затем анимируем сдвиг из
 * старого положения в новое). Так соседние тумблеры «съезжают вбок», а не
 * прыгают. Панель фильтров при обновлении таблицы не перерисовывается
 * (table-module меняет только tbody), поэтому анимация ничему не мешает.
 *
 * @param {HTMLFormElement|null} form форма фильтров
 */
function animateFpYearLayout(form) {
    var grid = document.querySelector('.quick-filters-grid');
    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var canAnimate = grid && typeof grid.animate === 'function' && !reduce;
    if (!canAnimate) { applyFpYearState(form); return; }

    var cells = Array.prototype.slice.call(grid.children);
    var before = cells.map(function (el) { return el.getBoundingClientRect(); });
    var beforeH = grid.offsetHeight;

    applyFpYearState(form);

    // Если тумблеры занимали строку целиком, места под год нет и сетка честно
    // становится на строку выше. Высоту тоже анимируем — иначе таблица под
    // фильтрами телепортируется вниз, и именно это читается как «прыжок».
    var afterH = grid.offsetHeight;
    if (afterH !== beforeH) {
        if (grid._fpGrow) { grid._fpGrow.cancel(); }
        grid._fpGrow = grid.animate(
            [{ height: beforeH + 'px' }, { height: afterH + 'px' }],
            { duration: 260, easing: 'cubic-bezier(0.22, 1, 0.36, 1)' }
        );
    }

    // Web Animations API: анимируем КАЖДУЮ ячейку от её старого положения к
    // новому (FLIP). WAAPI надёжнее смены transition — не оставляет инлайн-
    // стилей и не ломается при быстрых повторных кликах (перекрывающиеся
    // анимации отменяют друг друга сами через один и тот же id).
    cells.forEach(function (el, i) {
        var b = before[i];
        var a = el.getBoundingClientRect();
        var dx = b.left - a.left;
        var dy = b.top - a.top;
        if (!dx && !dy) return;
        if (el._fpSlide) { el._fpSlide.cancel(); }
        el._fpSlide = el.animate(
            [{ transform: 'translate(' + dx + 'px, ' + dy + 'px)' }, { transform: 'translate(0, 0)' }],
            { duration: 260, easing: 'cubic-bezier(0.22, 1, 0.36, 1)' }
        );
    });
}

document.addEventListener('change', function (e) {
    var t = e.target;
    if (!t || t.name !== 'has_fan_page' || t.type !== 'checkbox') return;
    var form = t.closest('form');
    if (!t.checked) {
        // Выключили Fan Page — снимаем и год, иначе скрытый диапазон молча
        // продолжит фильтровать выборку.
        ['fp_year_from', 'fp_year_to'].forEach(function (name) {
            var input = form ? form.querySelector('input[name="' + name + '"]') : null;
            if (input && input.value !== '') {
                input.value = '';
                input.dispatchEvent(new Event('input', { bubbles: true }));
            }
        });
    }
    animateFpYearLayout(form);
});

/**
 * Список всех параметров фильтров, которые сбрасываются кнопкой «Сбросить все».
 * per_page не сбрасываем — это настройка отображения, не фильтр.
 */
var ALL_FILTER_PARAMS = [
    'q', 'exact',
    'status[]', 'status', 'empty_status',
    'has_email', 'has_two_fa', 'has_token', 'has_fan_page',
    'has_avatar', 'has_password', 'has_cover', 'has_passkey', 'full_filled', 'favorites_only',
    'phone_removed',
    'pharma_from', 'pharma_to',
    'friends_from', 'friends_to',
    'bm_from', 'bm_to', 'bm_status',
    'year_created_from', 'year_created_to',
    'fp_year_from', 'fp_year_to',
    'limit_rk_from', 'limit_rk_to',
    'status_marketplace', 'currency', 'geo', 'status_rk'
];

/**
 * Сбросить все активные фильтры и обновить таблицу через AJAX.
 */
function resetAllFilters() {
    var url = new URL(window.location);
    ALL_FILTER_PARAMS.forEach(function(key) {
        url.searchParams.delete(key);
    });
    // На случай если в URL пришли status[0], status[1] (от http_build_query):
    // ALL_FILTER_PARAMS их не покрывает, нужен явный обход всех ключей.
    deleteAllStatusKeys(url);
    url.searchParams.set('page', '1');
    applyFiltersWithoutReload(url);
}
window.resetAllFilters = resetAllFilters;

// Keyboard shortcuts
document.addEventListener('keydown', function(e) {
    // Ctrl+F для фокуса на поиск
    if (e.ctrlKey && e.key === 'f') {
        e.preventDefault();
        const searchInput = document.getElementById('modernSearchInput');
        if (searchInput) {
            searchInput.focus();
            searchInput.select();
        }
    }
    
    // Escape для очистки поиска
    if (e.key === 'Escape') {
        const searchInput = document.getElementById('modernSearchInput');
        if (searchInput && searchInput === document.activeElement) {
            clearSearch();
        }
    }
});

// ========================================
// DROPDOWN СТАТУСОВ (стандартный функционал уже есть)
// ========================================

// ========================================
// БЫСТРЫЕ ФИЛЬТРЫ (TOGGLE SWITCHES)
// ========================================

/**
 * Обработка быстрых фильтров (toggle switches).
 * Клики по .toggle-switch-wrapper обрабатываются единым делегированным обработчиком в DOMContentLoaded
 * (см. document.addEventListener('click', ...) для .toggle-switch-wrapper).
 */
function initQuickFilterWrappers() {
    /* Делегирование на document — отдельных подписок не вешаем */
}


// ========================================
// АВТОМАТИЧЕСКОЕ ПРИМЕНЕНИЕ ФИЛЬТРОВ
// ========================================

/** Список параметров быстрых фильтров (чекбоксы). При снятии галочки поле не попадает в FormData — параметр нужно явно удалить из URL. */
var QUICK_FILTER_PARAMS = ['has_email', 'has_two_fa', 'has_token', 'has_fan_page', 'has_avatar', 'has_password', 'has_cover', 'has_passkey', 'full_filled', 'favorites_only'];

/**
 * Собрать URL по текущему состоянию формы фильтров (без перезагрузки).
 * @param {HTMLFormElement} form - форма #filtersForm
 * @returns {URL}
 */
function getFormFiltersUrl(form) {
    const url = new URL(window.location);
    QUICK_FILTER_PARAMS.forEach(function (key) { url.searchParams.delete(key); });
    const fd = new FormData(form);
    for (const [key, value] of fd) {
        if (key === 'status[]' || key === 'empty_status') continue;
        // Точный режим относится только к запросу, на котором его включили.
        if (key === 'q' && value !== (url.searchParams.get('q') || '')) url.searchParams.delete('exact');
        if (key === 'bm_status' && value === 'any') {
            url.searchParams.delete(key);
            continue;
        }
        if (value !== '' && value != null) {
            url.searchParams.set(key, value);
        } else {
            url.searchParams.delete(key);
        }
    }
    // Статусы и empty_status берём по текущему состоянию чекбоксов в DOM,
    // а не из FormData — иначе при быстром снятии одного и выборе другого может применяться старый набор.
    // deleteAllStatusKeys гарантирует, что индексированные status[N] (от http_build_query)
    // тоже будут удалены — иначе они остались бы в URL и продолжали фильтровать на бэкенде.
    deleteAllStatusKeys(url);
    url.searchParams.delete('empty_status');
    var emptyCb = form.querySelector('input.status-checkbox[name="empty_status"]');
    if (emptyCb && emptyCb.checked) {
        url.searchParams.set('empty_status', '1');
    }
    form.querySelectorAll('input.status-checkbox[name="status[]"]').forEach(function (cb) {
        if (cb.checked) {
            url.searchParams.append('status[]', cb.value);
        }
    });
    url.searchParams.set('page', '1');
    return url;
}

/**
 * Применить текущие значения формы фильтров без перезагрузки страницы.
 * @param {HTMLFormElement} form - форма #filtersForm
 */
function applyFormFiltersWithoutReload(form, options) {
    if (!form) return;
    const url = getFormFiltersUrl(form);
    applyFiltersWithoutReload(url, options);
}

window.applyFormFiltersWithoutReload = applyFormFiltersWithoutReload;

// У всех полей одна очередь. Применение формы, сброс или переход
// по статусу отменяют отложенную отправку предыдущего ввода.
var pendingFilters = null;
function cancelPendingFilters() {
    clearTimeout(pendingFilters);
    pendingFilters = null;
}

// Отслеживаем изменения в полях формы — применяем без перезагрузки (только таблица и статистика)
document.addEventListener('DOMContentLoaded', function() {
    var filtersForm = document.getElementById('filtersForm');
    if (!filtersForm) return;

    // Класс на .filters-modern при развёрнутом теле (вместо :has() — меньше нагрузка на рендер)
    var filtersBody = document.getElementById('filtersBody');
    var filtersModern = filtersForm && filtersForm.closest('.filters-modern');
    if (filtersBody && filtersModern) {
        function setFiltersOpen() {
            filtersModern.classList.toggle('filters-body-open', filtersBody.classList.contains('show'));
        }
        setFiltersOpen();
        /* Только shown/hidden — меньше вызовов при раскрытии/скрытии, плавнее FPS */
        filtersBody.addEventListener('shown.bs.collapse', setFiltersOpen);
        filtersBody.addEventListener('hidden.bs.collapse', setFiltersOpen);
    }

    // Инициализация обёрток быстрых фильтров (клик вне label → toggle checkbox)
    initQuickFilterWrappers();

    function scheduleFilters(delay) {
        cancelPendingFilters();
        pendingFilters = setTimeout(function() {
            pendingFilters = null;
            if (filtersForm.parentNode) applyFormFiltersWithoutReload(filtersForm);
        }, delay);
    }

    filtersForm.addEventListener('change', function(e) {
        var target = e.target;
        if (target.classList.contains('status-checkbox')) {
            scheduleFilters(120);
        } else if (target.type === 'checkbox' && QUICK_FILTER_PARAMS.indexOf(target.name) !== -1) {
            var wrapper = target.closest('.toggle-switch-wrapper');
            if (wrapper) wrapper.classList.toggle('active', target.checked);
            scheduleFilters(0);
        } else if (target.tagName === 'SELECT' && target.name !== 'per_page') {
            applyFormFiltersWithoutReload(filtersForm);
        }
    });

    filtersForm.addEventListener('input', function(e) {
        if (e.target.id === 'modernSearchInput') {
            if (e.isComposing) cancelPendingFilters();
            else if (!e.target.value || !e.inputType || e.inputType === 'insertFromPaste' || e.inputType === 'insertFromDrop') scheduleFilters(0);
            else scheduleFilters(e.inputType === 'insertText' ? 115 : 85);
        } else if (e.target.classList.contains('range-input-modern')) {
            scheduleFilters(180);
        }
    });

    filtersForm.addEventListener('compositionend', function(e) {
        if (e.target.id === 'modernSearchInput') scheduleFilters(100);
    });

    filtersForm.addEventListener('blur', function(e) {
        if (pendingFilters !== null && e.target.classList.contains('range-input-modern')) {
            scheduleFilters(60);
        }
    }, true);

    filtersForm.addEventListener('keydown', function(e) {
        if (e.key !== 'Enter' || e.isComposing) return;
        if (e.target.id === 'modernSearchInput' || e.target.classList.contains('range-input-modern')) {
            e.preventDefault();
            if (pendingFilters !== null) applyFormFiltersWithoutReload(filtersForm);
        }
    });

    // Кнопка «Обновить»: применить фильтры без перезагрузки
    filtersForm.addEventListener('submit', function(e) {
        e.preventDefault();
        applyFormFiltersWithoutReload(filtersForm, { manual: true });
    });
});

// ========================================
// УПРАВЛЕНИЕ АКТИВНЫМИ CHIPS
// ========================================

/**
 * Показать или спрятать блок «Активные фильтры» — плавно.
 *
 * Без фильтров блок спрятан целиком (с 06.12.2026; раньше он стоял всегда и
 * держал под чипы 121px пустоты — жалоба владельца). Появление доигрывает
 * DashboardWindowMotion.reveal (раскрытие по высоте). Скрытие: блок
 * сворачивается за COLLAPSE_MS, класс снимает таймер — не конец анимации,
 * поэтому без кадров (скрытая вкладка) блок всё равно исчезнет. Если за это
 * время фильтр вернулся, таймер ничего не трогает. Решает последнее «надо ли
 * показывать» (__afShown), а не наличие чипов в разметке: снятый чип ещё
 * доигрывает своё исчезновение и какое-то время стоит в списке.
 *
 * @param {Element} section #activeFiltersSection
 * @param {boolean} shown есть ли чипы
 */
var ACTIVE_FILTERS_COLLAPSE_MS = 220;
function setActiveFiltersShown(section, shown) {
    section.__afShown = !!shown;
    var was = section.classList.contains('has-filters') && !section.__collapsing;
    var motion = window.DashboardWindowMotion;
    if (shown) {
        if (section.__collapsing) {
            clearTimeout(section.__collapsing);
            section.__collapsing = null;
            section.getAnimations().forEach(function (a) { a.cancel(); });
            section.style.overflow = '';
        }
        section.classList.add('has-filters');
        if (!was && motion && typeof motion.reveal === 'function') motion.reveal(section);
        return;
    }
    if (!section.classList.contains('has-filters') || section.__collapsing) return;
    var calm = !motion || typeof motion.calm !== 'function' || motion.calm() || typeof section.animate !== 'function';
    if (calm) { section.classList.remove('has-filters'); return; }
    var cs = getComputedStyle(section);
    section.style.overflow = 'hidden';
    section.animate([
        { height: section.getBoundingClientRect().height + 'px', paddingTop: cs.paddingTop, paddingBottom: cs.paddingBottom, borderBottomWidth: cs.borderBottomWidth, opacity: 1 },
        { height: '0px', paddingTop: '0px', paddingBottom: '0px', borderBottomWidth: '0px', opacity: 0 }
    ], { duration: ACTIVE_FILTERS_COLLAPSE_MS, easing: 'cubic-bezier(.4, 0, .2, 1)', fill: 'forwards' });
    section.__collapsing = setTimeout(function () {
        section.__collapsing = null;
        section.getAnimations().forEach(function (a) { a.cancel(); });
        section.style.overflow = '';
        if (!section.__afShown) section.classList.remove('has-filters');
    }, ACTIVE_FILTERS_COLLAPSE_MS);
}

/**
 * Обновление видимости секции активных фильтров (первая загрузка страницы:
 * без движения — сервер уже отдал верный класс, здесь только сверка)
 */
function updateActiveFiltersVisibility() {
    const section = document.getElementById('activeFiltersSection');
    if (!section) return;
    
    const chips = section.querySelectorAll('.filter-chip');
    const hasChips = chips.length > 0;
    
    if (hasChips) {
        section.classList.add('has-filters');
    } else {
        section.classList.remove('has-filters');
    }

    // Синхронизируем кнопку "Сбросить все" при первичной загрузке страницы
    var resetBtn = document.getElementById('resetAllFiltersBtn');
    if (resetBtn) {
        resetBtn.style.display = '';
        resetBtn.style.visibility = hasChips ? 'visible' : 'hidden';
    }
}

// ========================================
// ИНИЦИАЛИЗАЦИЯ
// ========================================

document.addEventListener('DOMContentLoaded', function() {
    // Проверяем видимость активных фильтров и кнопки "Сбросить все"
    updateActiveFiltersVisibility();

    // Добавляем плавные анимации для chips
    document.querySelectorAll('.filter-chip').forEach((chip, index) => {
        chip.style.animationDelay = (index * 50) + 'ms';
    });
    
    // Единый делегированный обработчик кликов: chip-remove, кнопка сброса, toggle-wrapper (меньше подписок)
    document.addEventListener('click', function(e) {
        // Ссылки плашки о режиме поиска: «искать только точное совпадение» и
        // «показать похожие». href рабочий (открывается в новой вкладке и без
        // JS), но обычный клик обновляет таблицу на месте.
        const searchModeLink = e.target.closest('[data-search-mode]');
        if (searchModeLink) {
            e.preventDefault();
            const href = searchModeLink.getAttribute('href');
            if (href) {
                applyFiltersWithoutReload(new URL(href, window.location.href));
            }
            return;
        }
        const resetBtn = e.target.closest('#resetAllFiltersBtn');
        if (resetBtn) {
            resetAllFilters();
            return;
        }
        const removeBtn = e.target.closest('.filter-chip-remove');
        if (removeBtn) {
        
        e.preventDefault();
        e.stopPropagation();
        
        const chip = removeBtn.closest('.filter-chip');
        if (!chip) return;
        
        const filterType = chip.getAttribute('data-filter');
        const statusValue = chip.getAttribute('data-status-value');
        
        // Обработка удаления статуса
        if (filterType === 'status') {
            // Проверяем наличие значения статуса
            if (statusValue !== null && statusValue !== '') {
                // Вызываем removeStatusChip с правильным значением
                if (typeof removeStatusChip === 'function') {
                    removeStatusChip(statusValue);
                } else {
                    (typeof logger !== 'undefined' ? logger.error : console.error)('removeStatusChip function not found');
                }
            } else {
                (typeof logger !== 'undefined' ? logger.warn : console.warn)('Status chip missing data-status-value attribute');
            }
            return;
        }
        
        // Обработка других фильтров
        if (filterType && filterType !== 'status') {
            if (typeof removeFilterChip === 'function') {
                removeFilterChip(filterType);
            } else {
                (typeof logger !== 'undefined' ? logger.error : console.error)('removeFilterChip function not found');
            }
        }
            return;
        }
        // Toggle-wrapper: клик по обёртке (не по checkbox/label) — программный клик по checkbox
        const wrapper = e.target.closest('.toggle-switch-wrapper');
        if (wrapper && !e.target.closest('input[type="checkbox"]') && !e.target.closest('label.toggle-switch')) {
            var cb = wrapper.querySelector('input[type="checkbox"]');
            if (cb) cb.click();
        }
    });
    
    if (typeof logger !== 'undefined') logger.debug('✓ Modern Filters initialized (auto-apply mode)');
});

// ========================================
// ACCESSIBILITY
// ========================================

// Одна остановка Tab. Состояние и пробел обрабатывает сам checkbox.
document.querySelectorAll('.toggle-switch-wrapper input[type="checkbox"]').forEach(checkbox => {
    checkbox.setAttribute('role', 'switch');
    checkbox.addEventListener('keydown', function(e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            if (!e.repeat) checkbox.click();
        }
    });
});

// Tab navigation для кнопок статусов
document.querySelectorAll('.status-btn-modern').forEach(btn => {
    btn.setAttribute('tabindex', '0');
    btn.setAttribute('role', 'button');
    
    btn.addEventListener('keypress', function(e) {
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            btn.click();
        }
    });
});
