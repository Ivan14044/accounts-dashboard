/**
 * «Найти по списку» — окно #findByListModal: человек вставляет строки
 * (логины, почты, номера профилей, ссылки, целые «логин|пароль|…»), панель
 * находит аккаунты и по кнопке отмечает их в таблице. Дальше — обычные
 * действия с отмеченными (смена статуса, выгрузка, удаление).
 *
 * Сервер: POST /api/accounts/find-by-list (PastedListMatcher). Он отдаёт
 * НОМЕРА строк, а не сами строки: тексты «не найдено» окно берёт из своего
 * снимка текста на момент поиска (строки с куками длинные).
 *
 * Чего здесь осознанно нет:
 *   - изменений данных: окно только ищет и отмечает;
 *   - «добавить к отмеченным»: «Отметить найденные» ЗАМЕНЯЕТ прежнюю отметку
 *     (и честно об этом говорит) — иначе к списку тихо примешались бы строки,
 *     отмеченные час назад, и следующая массовая операция задела бы их тоже;
 *   - поиска «похожих»: только точное совпадение, см. шапку PastedListMatcher.
 *
 * Тосты — строго window.Toast.* (см. шапку modules/undo.js).
 */
(function () {
  'use strict';

  var LIST_LIMIT = 100; // сколько строк каждого вида показывать в окне

  var modalEl = null;
  var textEl = null;
  var resultEl = null;
  var submitBtn = null;
  var selectBtn = null;
  var busy = false;
  var lastLines = [];   // снимок строк текста на момент поиска
  var lastResult = null;

  function getCsrf() {
    return (window.DashboardConfig && window.DashboardConfig.csrfToken) || '';
  }

  function apiUrl() {
    return typeof window.getTableAwareUrl === 'function'
      ? window.getTableAwareUrl('/api/accounts/find-by-list')
      : '/api/accounts/find-by-list';
  }

  function formatNumber(n) {
    return Number(n || 0).toLocaleString('ru-RU');
  }

  function plural(n, one, few, many) {
    var m10 = n % 10;
    var m100 = n % 100;
    if (m10 === 1 && m100 !== 11) return one;
    if (m10 >= 2 && m10 <= 4 && (m100 < 12 || m100 > 14)) return few;
    return many;
  }

  function lines(n) {
    return formatNumber(n) + ' ' + plural(n, 'строка', 'строки', 'строк');
  }

  /** «по 1 строке», «по 5 строкам» */
  function linesDative(n) {
    return formatNumber(n) + ' ' + plural(n, 'строке', 'строкам', 'строкам');
  }

  function accounts(n) {
    return formatNumber(n) + ' ' + plural(n, 'аккаунт', 'аккаунта', 'аккаунтов');
  }

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = text;
    return node;
  }

  /** Строка исходного текста по номеру (с 1) — так же, как режет сервер. */
  function lineText(n) {
    return (lastLines[n - 1] || '').trim();
  }

  function showMessage(text, kind) {
    resultEl.hidden = false;
    resultEl.textContent = '';
    resultEl.appendChild(el('p', 'find-list__message is-' + (kind || 'info'), text));
  }

  function resetResult() {
    lastResult = null;
    resultEl.hidden = true;
    resultEl.textContent = '';
    selectBtn.hidden = true;
    syncPrimary();
  }

  /**
   * «Найти» на время поиска становится disabled и роняет фокус на <body>:
   * окно переставало закрываться по Esc (Bootstrap слушает его на самом
   * окне), Tab начинал с начала. Так было и до 06.12.2026 — проверено на
   * прежней версии. После поиска фокус встаёт на следующее действие:
   * «Отметить найденные», если есть что отмечать, иначе снова «Найти».
   * Если фокус в окне на живом элементе (человек уже печатает) — не трогаем.
   */
  function keepFocus() {
    var modal = document.getElementById('findByListModal');
    if (!modal || !modal.classList.contains('show')) return;
    var a = document.activeElement;
    if (a && a !== document.body && modal.contains(a) && !a.disabled) return;
    var target = !selectBtn.hidden ? selectBtn : submitBtn;
    try { target.focus({ preventScroll: true }); } catch (e) { target.focus(); }
  }

  /**
   * Главная (оранжевая) кнопка в окне одна. Пока искать нечего или ничего не
   * нашлось — это «Найти»; когда найденные есть, главной становится
   * «Отметить найденные», а «Найти» — второстепенной. До 06.12.2026 «Найти»
   * всегда была с обводкой, и у окна до первого поиска главной кнопки не было.
   */
  function syncPrimary() {
    var selecting = !selectBtn.hidden;
    submitBtn.classList.toggle('btn-primary', !selecting);
    submitBtn.classList.toggle('btn-outline-secondary', selecting);
  }

  /**
   * Блок «вид строк + список». nums — номера строк; extra(n) — приписка к
   * строке (например «2 аккаунта»).
   */
  function renderGroup(title, kind, nums, extra) {
    var box = el('section', 'find-list__group is-' + kind);
    box.appendChild(el('h6', 'find-list__group-title', title));
    var list = el('ol', 'find-list__lines');
    nums.slice(0, LIST_LIMIT).forEach(function (n) {
      var li = el('li', 'find-list__line');
      li.appendChild(el('span', 'find-list__line-no', 'стр. ' + n));
      li.appendChild(el('span', 'find-list__line-text', lineText(n)));
      var note = extra ? extra(n) : '';
      if (note) li.appendChild(el('span', 'find-list__line-note', note));
      list.appendChild(li);
    });
    box.appendChild(list);
    if (nums.length > LIST_LIMIT) {
      box.appendChild(el('p', 'find-list__more', 'и ещё ' + lines(nums.length - LIST_LIMIT)));
    }
    return box;
  }

  function copyLines(nums, btn) {
    var text = nums.map(lineText).join('\n');
    var done = function () {
      var label = btn.textContent;
      btn.textContent = 'Скопировано: ' + lines(nums.length);
      setTimeout(function () { btn.textContent = label; }, 2500);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(done, function () { fallbackCopy(text); done(); });
    } else {
      fallbackCopy(text);
      done();
    }
  }

  function fallbackCopy(text) {
    var ta = document.createElement('textarea');
    ta.value = text;
    ta.setAttribute('readonly', '');
    ta.style.position = 'fixed';
    ta.style.opacity = '0';
    document.body.appendChild(ta);
    ta.select();
    try { document.execCommand('copy'); } catch (_) { /* браузер не дал — текст остаётся в окне */ }
    document.body.removeChild(ta);
  }

  function renderResult(r) {
    lastResult = r;
    resultEl.hidden = false;
    resultEl.textContent = '';

    var found = r.ids.length;
    var head = found > 0
      ? 'Нашли ' + accounts(found) + ' по ' + linesDative(r.found_lines) + ' из ' + formatNumber(r.searched_lines) + '.'
      : 'Ничего не нашли среди ' + lines(r.searched_lines) + '.';
    resultEl.appendChild(el('p', 'find-list__head', head));

    var notes = [];
    if (r.truncated) {
      notes.push('Проверили первые ' + lines(r.searched_lines) + ' из ' + formatNumber(r.total_lines) +
        ' — остальные не искались, вставьте их отдельно.');
    }
    if (r.repeated_lines > 0) {
      notes.push('Повторы (аккаунт уже найден строкой выше): ' + lines(r.repeated_lines) + '.');
    }
    notes.forEach(function (t) { resultEl.appendChild(el('p', 'find-list__note', t)); });

    if (r.ambiguous.length) {
      var counts = {};
      r.ambiguous.forEach(function (a) { counts[a.n] = a.count; });
      resultEl.appendChild(renderGroup(
        'По ' + linesDative(r.ambiguous.length) +
          ' нашлось больше одного аккаунта — отмечены все, проверьте',
        'warning',
        r.ambiguous.map(function (a) { return a.n; }),
        function (n) { return accounts(counts[n]); }
      ));
    }
    if (r.in_trash.length) {
      resultEl.appendChild(renderGroup(
        'Только в корзине: ' + lines(r.in_trash.length) + ' — такие не отмечаем',
        'muted', r.in_trash
      ));
    }
    if (r.not_found.length) {
      var group = renderGroup('Не нашли: ' + lines(r.not_found.length), 'danger', r.not_found);
      var copyBtn = el('button', 'btn btn-sm btn-outline-secondary find-list__copy', 'Скопировать ненайденные');
      copyBtn.type = 'button';
      copyBtn.addEventListener('click', function () { copyLines(r.not_found, copyBtn); });
      group.appendChild(copyBtn);
      resultEl.appendChild(group);
    }

    selectBtn.hidden = found === 0;
    syncPrimary();
    var label = selectBtn.querySelector('span');
    if (label) label.textContent = 'Отметить найденные (' + formatNumber(found) + ')';
  }

  async function search() {
    if (busy) return;
    var text = textEl.value;
    if (!text.trim()) {
      showMessage('Вставьте хотя бы одну строку.', 'error');
      textEl.focus();
      return;
    }

    busy = true;
    submitBtn.disabled = true;
    selectBtn.hidden = true;
    syncPrimary();
    var snapshot = text.split('\n');
    showMessage('Ищем…', 'info');
    resultEl.setAttribute('aria-busy', 'true');

    try {
      var res = await fetch(apiUrl(), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        body: JSON.stringify({ text: text, csrf: getCsrf() })
      });
      var json = await res.json().catch(function () { return null; });
      if (res.status === 401) throw new Error('Сессия закончилась — войдите в панель заново.');
      if (res.status === 413) throw new Error('Список слишком большой — вставьте его частями.');
      if (!res.ok || !json || !json.success) {
        throw new Error((json && json.error) || 'Сервер не ответил (код ' + res.status + ').');
      }
      lastLines = snapshot;
      renderResult(json);
    } catch (e) {
      showMessage('Не получилось найти: ' + e.message, 'error');
    } finally {
      busy = false;
      submitBtn.disabled = false;
      resultEl.removeAttribute('aria-busy');
      keepFocus();
    }
  }

  /** Заменить отметку в таблице найденными аккаунтами. */
  function selectFound() {
    var sel = window.DashboardSelection;
    if (!lastResult || !sel) return;
    var ids = lastResult.ids;
    var set = sel.getSelectedIds();
    var hadOther = sel.getSelectedAllFiltered() || Array.from(set).some(function (id) {
      return ids.indexOf(Number(id)) === -1;
    });

    sel.setSelectedAllFiltered(false);
    set.clear();
    ids.forEach(function (id) { set.add(Number(id)); });
    sel.saveSelectedIds();
    sel.updateSelectedCount();
    sel.initCheckboxStates();
    if (typeof sel.updateSelectedOnPageCounter === 'function') sel.updateSelectedOnPageCounter();

    var modal = window.bootstrap && window.bootstrap.Modal ? window.bootstrap.Modal.getInstance(modalEl) : null;
    if (modal) modal.hide();

    if (window.Toast) {
      window.Toast.success('Отмечено ' + accounts(ids.length) + ' из списка' +
        (hadOther ? ' (прежняя отметка снята)' : '') +
        '. Сменить статус, выгрузить или удалить их — кнопками над таблицей.', { duration: 7000 });
    }
  }

  function init() {
    modalEl = document.getElementById('findByListModal');
    if (!modalEl || modalEl.dataset.bound === '1') return;
    textEl = document.getElementById('findByListText');
    resultEl = document.getElementById('findByListResult');
    submitBtn = document.getElementById('findByListSubmit');
    selectBtn = document.getElementById('findByListSelect');
    if (!textEl || !resultEl || !submitBtn || !selectBtn) return;
    modalEl.dataset.bound = '1';

    submitBtn.addEventListener('click', search);
    selectBtn.addEventListener('click', selectFound);
    textEl.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
        e.preventDefault();
        search();
      }
    });
    // Список поменяли — прежний итог к нему уже не относится
    textEl.addEventListener('input', function () {
      if (lastResult) resetResult();
    });
    modalEl.addEventListener('shown.bs.modal', function () {
      textEl.focus();
    });
  }

  window.DashboardFindByList = { init: init };
})();
