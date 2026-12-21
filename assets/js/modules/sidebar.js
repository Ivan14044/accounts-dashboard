/**
 * sidebar.js — боковая колонка главной «как Почта на Маке»
 * (разметка — templates/partials/dashboard/sidebar.php, вид — core-mac.css).
 *
 * Что делает:
 *   - щелчок по статусу = «только этот статус» через тот же список статусов
 *     фильтра (DashboardStatusFilter.selectOnlyStatus): одно состояние
 *     фильтра на странице, а не два, которые могут разойтись;
 *   - повторный щелчок по статусу или папке, когда выбрано ровно это,
 *     снимает выбор — то же, что «Аккаунты» (с 06.12.2026, clickIntent);
 *     статус, выбранный в списке «Статус» вместе с другими, по щелчку
 *     по-прежнему становится единственным; второй щелчок двойного выбор
 *     не снимает;
 *   - выбор нескольких (с 07.12.2026): кружок слева от названия (.sb-mark),
 *     Cmd/Ctrl-щелчок по строке и пробел на строке добавляют статус к
 *     выбранным или убирают его (onPick, pickToggle); Cmd/Ctrl-щелчок по
 *     папке — все её статусы. Шторка на телефоне при этом не закрывается —
 *     можно отметить ещё. Пока что-то выбрано, у колонки метка has-pick
 *     (кружки — галочки), внизу «Выбрано N статусов · Сбросить» (#sbPicked),
 *     при одном выбранном — подсказка про кружок, пока им ни разу не
 *     пользовались в этом браузере (PICK_HINT_KEY);
 *   - «Аккаунты» снимает фильтр по статусу (остальные фильтры не трогает);
 *   - подсветка выбранного статуса — по адресу страницы после каждого
 *     обновления таблицы, а не по щелчку: фильтр могли сменить и в списке;
 *   - закреплённые — те же, что в списке фильтра; булавка в колонке
 *     закрепляет там же (событие dashboard:status-quick-changed);
 *   - поиск по статусам — те же правила, что в списке (раскладка, регистр);
 *   - значки «+12 / −3 с прошлого просмотра» — из modules/status-changes.js
 *     (событие dashboard:status-changes);
 *   - тема: светлая / тёмная / как в системе через window.DashboardTheme;
 *   - заголовок «где я» над таблицей (#viewTitle, #viewCaption): что выбрано
 *     и сколько в этом аккаунтов, как имя ящика в «Почте». При загрузке его
 *     рисует сервер (SidebarModel::viewTitle), здесь — после обновления
 *     таблицы и «Назад» в браузере;
 *   - шторка уже 1200px (с 05.12.2026): кнопка #sbOpenBtn в шапке открывает
 *     колонку слева поверх страницы, Esc / затемнение / выбор статуса
 *     закрывают. После выбора статуса страница прокручивается к таблице;
 *   - папки статусов (с 06.12.2026): строка папки раскрывает/сворачивает
 *     (стрелка — только это; имя — ещё и фильтр «все статусы папки» через
 *     DashboardStatusFilter.selectOnlyStatuses), раскрытость — cookie
 *     sbOpen_<таблица> (её читает сервер, поэтому список не прыгает после
 *     загрузки). Число папки — сумма, «+N» — сумма значков её статусов.
 *     Правку папок, меню и перетаскивание ведёт modules/sidebar-folders.js,
 *     после неё зовёт refresh();
 *   - избранное и корзина (с 05.12.2026, data-page на колонке): там
 *     фильтровать на месте нечего — щелчок по статусу ведёт на главную с этим
 *     статусом (homeHref), подсветки статуса нет. Закреплённые — те же: их
 *     читает и пишет DashboardStatusFilter и без списка на странице. Числа
 *     после восстановления/удаления берёт из нового ответа list-refresh.js
 *     (syncCountsFrom).
 *
 * Чего здесь осознанно НЕТ:
 *   - своих чисел: числа в колонке обновляет DashboardStatusFilter.updateCounts
 *     (у них класс status-count); здесь — только полоски, «Всего» и заголовок;
 *   - новых строк для статусов, появившихся после загрузки: в списке фильтра
 *     их тоже нет до перезагрузки, а щелчок по такой строке ничего бы не нашёл.
 *
 * Клавиатура: в списках статусов одна остановка Tab, дальше стрелки
 * (иначе до таблицы пришлось бы пройти сотню статусов); на папке → раскрывает
 * (второе нажатие — к первому статусу), ← сворачивает, со статуса в папке ←
 * уходит на папку. Булавка — только мышью: с клавиатуры закрепляют в списке
 * статусов фильтра.
 */
(function () {
  'use strict';

  var root = null;
  var lists = [];
  var lastChanges = [];
  var lastByStatus = null;   // последний byStatus из update() — для заголовка «где я»
  var lastTotal = null;

  function warn(msg) {
    if (typeof logger !== 'undefined' && logger && typeof logger.warn === 'function') logger.warn(msg);
  }

  // ── Чистая логика (стережёт tests/sidebar.test.cjs) ────────────────────

  /**
   * Доли для полосок величины: от самого большого статуса, не меньше 0.02
   * у ненулевых — как SidebarModel::statusRows() на сервере.
   * @param {Object<string, number>} byStatus
   * @return {Object<string, number>} статус → 0..1 (пустой статус не входит)
   */
  function shares(byStatus) {
    var out = {};
    var max = 0;
    Object.keys(byStatus || {}).forEach(function (k) {
      var v = Number(byStatus[k]);
      if (k !== '' && isFinite(v) && v > max) max = v;
    });
    Object.keys(byStatus || {}).forEach(function (k) {
      if (k === '') return;
      var v = Number(byStatus[k]);
      if (!isFinite(v) || v <= 0 || max <= 0) { out[k] = 0; return; }
      out[k] = Math.max(0.02, Math.round((v / max) * 1000) / 1000);
    });
    return out;
  }

  /**
   * Что подсветить по адресу страницы.
   * @param {string[]} statuses status[] из адреса
   * @param {boolean} empty есть ли empty_status
   * @return {{all: boolean, selected: Object<string, boolean>}}
   *         selected[''] — «Без статуса»
   */
  function activeFrom(statuses, empty) {
    var selected = {};
    (statuses || []).forEach(function (s) { selected[String(s)] = true; });
    if (empty) selected[''] = true;
    return { all: !Object.keys(selected).length, selected: selected };
  }

  /**
   * Что делает щелчок по строке колонки (с 06.12.2026, просьба владельца:
   * «если я ещё раз нажму на этот статус, то чтобы этот статус убрался»).
   *
   * Снимает выбор (вернуть «Все аккаунты»), только если выбрано РОВНО то,
   * что щелчок и так выбрал бы, — тогда «выбрать» ничего бы не поменяло.
   * Во всех остальных случаях — «выбрать только это», как было: статус,
   * отмеченный в списке «Статус» вместе с другими, по щелчку становится
   * единственным, а не пропадает из выбора.
   *
   * Второй щелчок двойного (detail ≥ 2) только что сделанный выбор не
   * снимает: двойной щелчок по привычке не должен сбрасывать фильтр. С
   * клавиатуры (Enter/пробел) detail = 0 — работает как одиночный.
   *
   * @param {Object<string, boolean>} selected activeFrom().selected
   * @param {string[]} target что выбирает щелчок: [статус] ('' — «Без
   *        статуса») или живые статусы папки
   * @param {number} [detail] MouseEvent.detail
   * @param {boolean} [shownCurrent] папка уже подсвечена как выбранная
   *        целиком (markFolders: опустевший статус папки может быть не выбран)
   * @return {'select'|'clear'|'none'}
   */
  function clickIntent(selected, target, detail, shownCurrent) {
    var same = shownCurrent === true;
    if (!same && selected && typeof selected === 'object' && Array.isArray(target) && target.length) {
      var want = {};
      target.forEach(function (s) { want[String(s)] = true; });
      var have = Object.keys(selected).filter(function (k) { return selected[k]; });
      same = have.length === Object.keys(want).length &&
        have.every(function (k) { return want[k] === true; });
    }
    if (!same) return 'select';
    return Number(detail) >= 2 ? 'none' : 'clear';
  }

  /**
   * Кружок слева от названия (с 07.12.2026): добавить к выбранным или убрать.
   *
   * Цель уже вся в выборе — её статусы убираются, иначе — добавляются
   * недостающие (у папки, выбранной частично, добираются остальные, а не
   * снимаются выбранные). Остальной выбор не трогается. Убрали последний —
   * пустой набор, то есть все аккаунты.
   *
   * @param {Object<string, boolean>} selected activeFrom().selected
   * @param {string[]} target [статус] ('' или null — «Без статуса») или
   *        статусы папки
   * @return {{statuses: string[], empty: boolean}} новый выбор целиком
   */
  function pickToggle(selected, target) {
    var sel = {};
    if (selected && typeof selected === 'object') {
      Object.keys(selected).forEach(function (k) { if (selected[k] === true) sel[k] = true; });
    }
    var want = [];
    (Array.isArray(target) ? target : []).forEach(function (t) {
      var s1 = t === null || t === undefined ? '' : String(t);
      if (want.indexOf(s1) === -1) want.push(s1);
    });
    if (want.length) {
      var allIn = want.every(function (s1) { return sel[s1] === true; });
      want.forEach(function (s1) {
        if (allIn) delete sel[s1];
        else sel[s1] = true;
      });
    }
    return {
      statuses: Object.keys(sel).filter(function (k) { return k !== ''; }),
      empty: sel[''] === true
    };
  }

  /**
   * «Выбрано 2 статуса», «Выбран 21 статус» — как SidebarModel::pickedCaption().
   */
  function pickedCaption(n) {
    var v = Math.floor(Number(n));
    if (!isFinite(v) || v < 0) v = 0;
    var m10 = v % 10;
    var m100 = v % 100;
    if (m10 === 1 && m100 !== 11) return 'Выбран ' + formatCount(v) + ' статус';
    if (m10 >= 2 && m10 <= 4 && (m100 < 12 || m100 > 14)) return 'Выбрано ' + formatCount(v) + ' статуса';
    return 'Выбрано ' + formatCount(v) + ' статусов';
  }

  /**
   * Число по-русски: 147137 → «147 137» (неразрывный пробел) — как
   * format_count() на сервере и toLocaleString('ru-RU') на карточках.
   * Отрицательное и мусор — «0».
   */
  function formatCount(n) {
    var v = Math.floor(Number(n));
    if (!isFinite(v) || v < 0) v = 0;
    return String(v).replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0');
  }

  /**
   * Заголовок «где я»: что выбрано в фильтре по статусу и сколько в этом
   * аккаунтов. Тот же расчёт — SidebarModel::viewTitle() на сервере.
   * @param {string[]} statuses выбранные статусы (повторы не считаются)
   * @param {boolean} empty выбран «Без статуса»
   * @param {Object<string, number>} byStatus пустой статус — под ключом ''
   * @param {number} total всего; не число — сумма по статусам
   * @param {Array<{name: string, statuses: string[]}>} [groups] папки: выбрано
   *        от двух статусов, все из одной папки и все её статусы, что есть в
   *        таблице, — заголовок = имя папки (как на сервере)
   * @return {{title: string, count: number}}
   */
  function viewTitle(statuses, empty, byStatus, total, groups) {
    var by = byStatus && typeof byStatus === 'object' ? byStatus : {};
    function countOf(name) {
      if (!Object.prototype.hasOwnProperty.call(by, name)) return 0;
      var v = Math.floor(Number(by[name]));
      return isFinite(v) && v > 0 ? v : 0;
    }
    var seen = {};
    var labels = [];
    var count = 0;
    (statuses || []).forEach(function (st) {
      if (st === null || typeof st === 'object' || st === undefined) return;
      st = String(st);
      if (st === '' || seen[st]) return;
      seen[st] = true;
      labels.push(st);
      count += countOf(st);
    });
    if (empty) {
      labels.push('Без статуса');
      count += countOf('');
    }
    if (!labels.length) {
      var all = Math.floor(Number(total));
      if (total === null || total === undefined || total === '' || !isFinite(all)) {
        all = 0;
        Object.keys(by).forEach(function (k) { all += countOf(k); });
      }
      return { title: 'Все аккаунты', count: Math.max(0, all) };
    }
    if (!empty && labels.length >= 2 && Array.isArray(groups)) {
      for (var g = 0; g < groups.length; g++) {
        if (isWholeGroup(seen, groups[g], by)) return { title: String(groups[g].name), count: count };
      }
    }
    var title = labels.length === 1 ? labels[0]
      : labels.length === 2 ? labels[0] + ', ' + labels[1]
      : labels[0] + ', ' + labels[1] + ' и ещё ' + (labels.length - 2);
    return { title: title, count: count };
  }

  /**
   * Выбранное — вся папка: каждый выбранный статус в ней, и каждый её статус,
   * что есть в byStatus, выбран. Как SidebarModel::isWholeGroup().
   */
  function isWholeGroup(selected, group, by) {
    if (!group || typeof group.name !== 'string' || !Array.isArray(group.statuses)) return false;
    var inGroup = {};
    group.statuses.forEach(function (s) { inGroup[String(s)] = true; });
    var names = Object.keys(selected);
    for (var i = 0; i < names.length; i++) {
      if (!inGroup[names[i]]) return false;
    }
    return Object.keys(inGroup).every(function (s) {
      return !Object.prototype.hasOwnProperty.call(by, s) || !!selected[s];
    });
  }

  /** «1 аккаунт», «2 аккаунта», «1 585 аккаунтов» — как SidebarModel::countCaption(). */
  function countCaption(n) {
    var v = Math.floor(Number(n));
    if (!isFinite(v) || v < 0) v = 0;
    var m10 = v % 10;
    var m100 = v % 100;
    var word = (m10 === 1 && m100 !== 11) ? 'аккаунт'
      : (m10 >= 2 && m10 <= 4 && (m100 < 12 || m100 > 14)) ? 'аккаунта'
      : 'аккаунтов';
    return formatCount(v) + ' ' + word;
  }

  /**
   * Адрес главной с одним статусом — для щелчка в избранном и корзине.
   * Строится от ссылки «Аккаунты» в колонке: в ней уже выбранная таблица.
   * Старый фильтр по статусу и номер страницы из базы не тянутся.
   * Без URLSearchParams — чтобы считалось и в тестах без браузера.
   * @param {string} base href ссылки «Аккаунты» (index.php[?table=…])
   * @param {string|string[]} status '' — «Без статуса»; список — папка
   * @return {string}
   */
  function homeHref(base, status) {
    var b = typeof base === 'string' && base !== '' ? base : 'index.php';
    var hash = b.indexOf('#');
    if (hash !== -1) b = b.slice(0, hash);
    var q = b.indexOf('?');
    var path = q === -1 ? b : b.slice(0, q);
    var drop = { 'status[]': true, status: true, empty_status: true, page: true };
    var keep = (q === -1 ? '' : b.slice(q + 1)).split('&').filter(function (part) {
      if (!part) return false;
      var name = part.split('=')[0].replace(/\+/g, ' ');
      try { name = decodeURIComponent(name); } catch (e) { /* битая кодировка — имя как есть */ }
      return !drop[name];
    });
    if (Array.isArray(status)) {
      status.forEach(function (one) {
        var s1 = one === null || one === undefined ? '' : String(one);
        if (s1 !== '') keep.push('status%5B%5D=' + encodeURIComponent(s1));
      });
      return path + '?' + keep.join('&');
    }
    var st = status === null || status === undefined ? '' : String(status);
    keep.push(st === '' ? 'empty_status=1' : 'status%5B%5D=' + encodeURIComponent(st));
    return path + '?' + keep.join('&');
  }

  /** Значок изменения: «+12», «−3» (настоящий минус), разряды — как formatCount. */
  function formatDelta(n) {
    return (n > 0 ? '+' : '−') + formatCount(Math.abs(n));
  }

  // ── DOM ────────────────────────────────────────────────────────────────

  // Повторная запись того же значения (даже hidden или tabIndex) уведомляет
  // наблюдателей DOM и может заставить браузер пересчитать стили всей строки.
  function setHidden(el, hidden) {
    if (el && el.hidden !== hidden) el.hidden = hidden;
  }

  function setAttr(el, name, value) {
    if (el.getAttribute(name) === value) return;
    if (value === null) el.removeAttribute(name);
    else el.setAttribute(name, value);
  }

  function statusButtons() {
    return root ? Array.prototype.slice.call(root.querySelectorAll('.sb-status')) : [];
  }

  function rowOf(status) {
    var rows = root.querySelectorAll('#sbStatuses .sb-row');
    for (var i = 0; i < rows.length; i++) {
      if (rows[i].getAttribute('data-status') === status) return rows[i];
    }
    return null;
  }

  function filter() {
    return window.DashboardStatusFilter || null;
  }

  // ── Папки ─────────────────────────────────────────────────────────────

  /**
   * Перерисовать колонку с движением строк (sidebar-motion.js): до — где
   * стояли, после — где встали, путь доигрывается. Нет модуля — просто
   * перерисовать, как раньше.
   * @param {function(): *} fn
   */
  function withMotion(fn) {
    var m = window.DashboardSidebarMotion;
    return m && typeof m.around === 'function' && root ? m.around(root, fn) : fn();
  }

  function folderItems() {
    return root ? Array.prototype.slice.call(root.querySelectorAll('#sbStatuses .sb-folder')) : [];
  }

  function foldBtn(li) { return li.querySelector('.sb-fold'); }
  function foldBody(li) { return li.querySelector('.sb-fold-body'); }

  /** Статусы, у которых в папке есть строка (живые). */
  function membersOf(li) {
    var body = foldBody(li);
    return body ? Array.prototype.map.call(body.querySelectorAll('.sb-row'), function (r) {
      return r.getAttribute('data-status') || '';
    }).filter(function (s) { return s !== ''; }) : [];
  }

  /** Папки для заголовка «где я»: имя и живые статусы. */
  function titleGroups() {
    return folderItems().map(function (li) {
      var name = li.querySelector('.sb-fold .sb-name');
      return { name: name ? name.textContent : '', statuses: membersOf(li) };
    });
  }

  function isOpen(li) {
    var b = foldBtn(li);
    return !!b && b.getAttribute('aria-expanded') === 'true';
  }

  /** Видимость списка, стрелка и состояние для экранного диктора меняются вместе. */
  function showFolder(li, open) {
    var b = foldBtn(li);
    var body = foldBody(li);
    if (b) setAttr(b, 'aria-expanded', open ? 'true' : 'false');
    setHidden(body, !open);
  }

  function openCookieName() {
    var table = root ? (root.getAttribute('data-table') || 'accounts') : 'accounts';
    return 'sbOpen_' + table.replace(/[^A-Za-z0-9_]/g, '_');
  }

  /** Раскрытые папки — в cookie: сервер нарисует их раскрытыми сразу. */
  function saveOpen() {
    var ids = folderItems().filter(isOpen).map(function (li) { return li.getAttribute('data-folder'); });
    document.cookie = openCookieName() + '=' + encodeURIComponent(ids.join(',')) +
      '; path=/; max-age=31536000; SameSite=Lax' + (window.location.protocol === 'https:' ? '; Secure' : '');
  }

  /**
   * Раскрыть / свернуть папку.
   * @param {Element} li .sb-folder
   * @param {boolean} open
   */
  function setOpen(li, open) {
    if (isOpen(li) === open) return;
    withMotion(function () { showFolder(li, open); });
    if (!li.hasAttribute('data-before-search')) saveOpen();
    markFolders();
    lists.forEach(resetRoving);
  }

  /** Сумма числа папки из byStatus (нет ключа — 0: статус опустел). */
  function folderSums(byStatus) {
    folderItems().forEach(function (li) {
      var sum = 0;
      membersOf(li).forEach(function (m) {
        var v = Math.floor(Number(byStatus[m]));
        if (Object.prototype.hasOwnProperty.call(byStatus, m) && isFinite(v) && v > 0) sum += v;
      });
      var c = li.querySelector('.sb-fold-count');
      var text = formatCount(sum);
      if (c && c.textContent !== text) c.textContent = text;
    });
  }

  /**
   * Подсветка папок по адресу: выбрана вся папка — aria-current; внутри
   * свёрнутой выбран статус — метка has-current (иначе выбор не видно).
   */
  function markFolders(st, by) {
    st = st || urlState();
    var count = Object.keys(st.selected).length;
    var canSelectFolder = count >= 2 && !st.selected[''];
    if (canSelectFolder && !by) by = lastByStatus || countsFromDom();
    folderItems().forEach(function (li) {
      var b = foldBtn(li);
      if (!b) return;
      var members = count ? membersOf(li) : [];
      var whole = canSelectFolder && isFolderWhole(li, st, by, members);
      var holds = members.some(function (m) { return !!st.selected[m]; });
      setAttr(b, 'aria-current', whole ? 'true' : null);
      b.classList.toggle('has-current', !whole && holds && !isOpen(li));
    });
  }

  /**
   * Выбрана ли папка целиком (подсветка aria-current): от двух статусов, все
   * из неё и все её статусы, что есть в таблице. Как isWholeGroup на сервере.
   * @param {Element} li .sb-folder
   * @param {{selected: Object<string, boolean>}} st urlState()
   * @param {Object<string, number>} by числа статусов
   * @param {string[]} members статусы текущей папки
   */
  function isFolderWhole(li, st, by, members) {
    var name = li.querySelector('.sb-fold .sb-name');
    return !st.selected[''] && Object.keys(st.selected).length >= 2 &&
      isWholeGroup(st.selected, { name: name ? name.textContent : '', statuses: members }, by);
  }

  /**
   * Щелчок по строке папки.
   * @param {Element} btn .sb-fold
   * @param {boolean} chevOnly щёлкнули по стрелке — только раскрыть/свернуть
   * @param {number} [detail] MouseEvent.detail — см. clickIntent()
   * @return {boolean} true — уходим на другую страницу или таблицу не трогали
   */
  function onFolderClick(btn, chevOnly, detail) {
    var li = btn.closest('.sb-folder');
    if (!li) return false;
    var members = membersOf(li);
    if (chevOnly || !members.length) {
      setOpen(li, !isOpen(li));
      return true; // таблицу не трогали — прокручивать к ней незачем
    }
    var all = document.getElementById('sbAll');
    if (!isHome()) {
      window.location.href = homeHref(all ? all.getAttribute('href') : '', members);
      return true;
    }
    var st = urlState();
    var intent = clickIntent(st.selected, members, detail, isFolderWhole(li, st, lastByStatus || countsFromDom(), members));
    if (intent === 'none') return true;
    // Папка выбрана целиком — второй щелчок снимает выбор; раскрыта она или
    // нет, не меняем (за это отвечает стрелка)
    if (intent === 'clear') return clearFromSidebar();
    setOpen(li, true);
    statusButtons().forEach(function (b) { b.removeAttribute('aria-current'); });
    folderItems().forEach(function (other) { var ob = foldBtn(other); if (ob) ob.removeAttribute('aria-current'); });
    btn.setAttribute('aria-current', 'true');
    btn.classList.remove('has-current');
    if (all) all.removeAttribute('aria-current');
    var f = filter();
    if (f && typeof f.selectOnlyStatuses === 'function' && f.selectOnlyStatuses(members)) { syncActive(); return false; }
    var params = new URLSearchParams(window.location.search);
    params.delete('status[]');
    params.delete('status');
    params.delete('empty_status');
    params.delete('page');
    members.forEach(function (m) { params.append('status[]', m); });
    window.location.search = params.toString();
    return true;
  }

  /** Главная ли это (там статус фильтрует таблицу на месте). Без атрибута — главная. */
  function isHome() {
    var page = root ? root.getAttribute('data-page') : null;
    return !page || page === 'index';
  }

  function urlState() {
    // В избранном и корзине выбранного статуса нет: status[] в адресе корзины —
    // фильтр самой корзины. «Аккаунты» тоже не выбраны — выбран свой раздел.
    if (!isHome()) return { all: false, selected: {}, statuses: [], empty: false };
    var params = new URLSearchParams(window.location.search);
    var f = filter();
    var statuses = f && typeof f.statusesInUrl === 'function'
      ? f.statusesInUrl()
      : (typeof window.getStatusValuesFromUrl === 'function' ? window.getStatusValuesFromUrl(params) : params.getAll('status[]'));
    var empty = !!params.get('empty_status');
    var state = activeFrom(statuses, empty);
    // Заголовок использует порядок в URL, в том числе у числовых имён.
    state.statuses = statuses;
    state.empty = empty;
    return state;
  }

  /** Числа статусов из строк колонки — пока update() ещё не приходил. */
  function countsFromDom() {
    var out = {};
    Array.prototype.forEach.call(root.querySelectorAll('.sb-status'), function (btn) {
      var c = btn.querySelector('.sb-count');
      if (c) out[btn.getAttribute('data-status') || ''] = parseInt(c.textContent.replace(/\D/g, ''), 10) || 0;
    });
    return out;
  }

  /** Переписать заголовок «где я» по адресу страницы и последним числам. */
  function renderView(st, by) {
    var titleEl = document.getElementById('viewTitle');
    var capEl = document.getElementById('viewCaption');
    if (!root || (!titleEl && !capEl)) return;
    var total = lastTotal;
    if (total === null) {
      var t = document.getElementById('sbTotal');
      total = t ? (parseInt(t.textContent.replace(/\D/g, ''), 10) || 0) : null;
    }
    if (!by && total === null) by = countsFromDom();
    var groups = !st.empty && st.statuses.length >= 2 ? titleGroups() : [];
    var v = viewTitle(st.statuses, st.empty, by, total, groups);
    if (titleEl && titleEl.textContent !== v.title) {
      titleEl.textContent = v.title;
      titleEl.title = v.title;
    }
    var cap = countCaption(v.count);
    if (capEl && capEl.textContent !== cap) capEl.textContent = cap;
  }

  function syncActive() {
    if (!root) return;
    var st = urlState();
    var by = lastByStatus || (Object.keys(st.selected).length ? countsFromDom() : null);
    renderView(st, by);
    var all = document.getElementById('sbAll');
    if (all && isHome()) setAttr(all, 'aria-current', st.all ? 'page' : null);
    statusButtons().forEach(function (btn) {
      var on = !!st.selected[btn.getAttribute('data-status') || ''];
      setAttr(btn, 'aria-current', on ? 'true' : null);
      var mark = btn.querySelector('.sb-mark');
      if (mark) setAttr(mark, 'title', on ? 'Убрать из выбранных' : 'Добавить к выбранным');
    });
    root.classList.toggle('has-pick', isHome() && !st.all);
    markFolders(st, by);
    renderPicked(st, by);
    lists.forEach(resetRoving);
  }

  // ── Выбор нескольких (с 07.12.2026) ───────────────────────────────────

  /** Подсказка про кружок показана и больше не нужна (память браузера). */
  var PICK_HINT_KEY = 'dashboard_sb_pick_hint_v1';

  function pickHintDone() {
    try { return window.localStorage.getItem(PICK_HINT_KEY) === '1'; } catch (e) { return true; }
  }

  function retirePickHint() {
    try { window.localStorage.setItem(PICK_HINT_KEY, '1'); } catch (e) { /* запрет браузера — подсказка просто останется */ }
  }

  /** Подсказка: мышью — ещё и про Cmd/Ctrl-щелчок, пальцем — только кружок. */
  function pickHintText() {
    var coarse = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
    if (coarse) return 'Чтобы добавить ещё статус, нажмите на кружок слева от него';
    var mac = /Mac|iPhone|iPad/.test((navigator && (navigator.platform || navigator.userAgent)) || '');
    return 'Чтобы добавить ещё статус, нажмите на кружок слева от него или ' + (mac ? '⌘' : 'Ctrl') + '-щелчок по строке';
  }

  /**
   * Строка внизу колонки: от двух выбранных — «Выбрано N статусов», число
   * аккаунтов в них и «Сбросить»; при одном — подсказка про кружок, пока ею
   * не воспользовались. Только textContent: имена и числа — из базы.
   * @param {{selected: Object<string, boolean>}} st urlState()
   */
  function renderPicked(st, by) {
    var box = document.getElementById('sbPicked');
    var text = document.getElementById('sbPickedText');
    var btn = document.getElementById('sbPickedClear');
    if (!box || !text || !btn) return;
    var names = Object.keys(st.selected).filter(function (k) { return st.selected[k]; });
    var mode = names.length >= 2 ? 'sum' : (names.length === 1 && !pickHintDone() ? 'hint' : '');
    if (!mode) {
      setHidden(box, true);
      setAttr(box, 'data-mode', null);
      return;
    }
    if (mode === 'sum') {
      by = by || lastByStatus || countsFromDom();
      var sum = 0;
      names.forEach(function (n) {
        var v = Math.floor(Number(by[n]));
        if (Object.prototype.hasOwnProperty.call(by, n) && isFinite(v) && v > 0) sum += v;
      });
      var b = text.querySelector('b');
      var cap = text.querySelector('span');
      if (!b || !cap) {
        b = document.createElement('b');
        cap = document.createElement('span');
        text.replaceChildren(b, ' ', cap);
      }
      var picked = pickedCaption(names.length);
      var caption = countCaption(sum);
      if (b.textContent !== picked) b.textContent = picked;
      if (cap.textContent !== caption) cap.textContent = caption;
    } else {
      var hint = pickHintText();
      if (text.textContent !== hint) text.textContent = hint;
    }
    var label = mode === 'sum' ? 'Сбросить' : 'Понятно';
    if (btn.textContent !== label) btn.textContent = label;
    setAttr(box, 'data-mode', mode);
    setHidden(box, false);
  }

  /** «Сбросить» — все аккаунты; «Понятно» — подсказка больше не нужна. */
  function onPickedButton() {
    var box = document.getElementById('sbPicked');
    var hadFocus = box && box.contains(document.activeElement);
    if (box && box.getAttribute('data-mode') === 'hint') {
      retirePickHint();
      renderPicked(urlState());
      var cur = root.querySelector('#sbStatuses .sb-status[aria-current="true"]');
      if (hadFocus && cur) cur.focus();
      return;
    }
    clearFromSidebar();
    var all = document.getElementById('sbAll');
    if (hadFocus && all) all.focus();
  }

  /**
   * Добавить к выбранным или убрать (кружок, Cmd/Ctrl-щелчок, пробел,
   * пункт меню). Шторку не закрывает: человек, скорее всего, отмечает ещё.
   * @param {string[]} target [статус] ('' — «Без статуса») или статусы папки
   * @return {boolean} true — уходим на другую страницу
   */
  function onPick(target) {
    if (!root || !Array.isArray(target) || !target.length) return false;
    var all = document.getElementById('sbAll');
    if (!isHome()) {
      // В избранном и корзине добавлять не к чему — как щелчок по названию
      window.location.href = homeHref(all ? all.getAttribute('href') : '', target.length === 1 ? target[0] : target);
      return true;
    }
    retirePickHint(); // кружком воспользовались — подсказка больше не нужна
    var next = pickToggle(urlState().selected, target);
    var f = filter();
    if (f && typeof f.selectStatuses === 'function' && f.selectStatuses(next.statuses, next.empty)) {
      syncActive(); // адрес уже новый — подсветка, галочки и строка внизу сразу
      return false;
    }
    // Списка статусов нет — обычный переход с новым набором
    var params = new URLSearchParams(window.location.search);
    Array.from(params.keys()).forEach(function (k) {
      if (k === 'status' || k === 'empty_status' || k === 'page' || /^status\[\d*\]$/.test(k)) params.delete(k);
    });
    next.statuses.forEach(function (m) { params.append('status[]', m); });
    if (next.empty) params.set('empty_status', '1');
    window.location.search = params.toString();
    return true;
  }

  /** Выбрано ли всё из target — для подписи пункта меню. */
  function isPicked(target) {
    var st = urlState();
    return Array.isArray(target) && target.length > 0 && target.every(function (t) {
      return !!st.selected[t === null || t === undefined ? '' : String(t)];
    });
  }

  /**
   * Щелчок по статусу: выбрать только его, а если выбран ровно он — снять
   * выбор (clickIntent).
   * @param {Element} btn .sb-status
   * @param {number} [detail] MouseEvent.detail — см. clickIntent()
   * @return {boolean} true — уходим на другую страницу (таблицу показывать не надо)
   */
  function onStatusClick(btn, detail) {
    var status = btn.getAttribute('data-status') || '';
    var f = filter();
    var all = document.getElementById('sbAll');
    if (!isHome()) {
      // Избранное, корзина: статус — это ящик на главной
      window.location.href = homeHref(all ? all.getAttribute('href') : '', status);
      return true;
    }
    var intent = clickIntent(urlState().selected, [status], detail);
    if (intent === 'none') return true;
    if (intent === 'clear') return clearFromSidebar();
    // Сразу подсвечиваем — таблица ещё грузится, а щелчок должен быть виден
    statusButtons().forEach(function (b) {
      if ((b.getAttribute('data-status') || '') === status) b.setAttribute('aria-current', 'true');
      else b.removeAttribute('aria-current');
    });
    folderItems().forEach(function (li) { var b = foldBtn(li); if (b) b.removeAttribute('aria-current'); });
    if (all) all.removeAttribute('aria-current');
    if (f && typeof f.selectOnlyStatus === 'function' && f.selectOnlyStatus(status)) { syncActive(); return false; }
    // Списка статусов нет (не та страница или он не поднялся) — обычный переход
    var params = new URLSearchParams(window.location.search);
    params.delete('status[]');
    params.delete('status');
    params.delete('empty_status');
    params.delete('page');
    if (status === '') params.set('empty_status', '1');
    else params.append('status[]', status);
    window.location.search = params.toString();
    return true;
  }

  /** Сразу подсветить «Аккаунты» и погасить статусы и папки — таблица ещё грузится. */
  function markAllCurrent() {
    statusButtons().forEach(function (b) { b.removeAttribute('aria-current'); });
    folderItems().forEach(function (li) { var b = foldBtn(li); if (b) { b.removeAttribute('aria-current'); b.classList.remove('has-current'); } });
    var all = document.getElementById('sbAll');
    if (all) all.setAttribute('aria-current', 'page');
  }

  /**
   * Снять выбор статуса повторным щелчком — то же, что «Аккаунты»: фильтр
   * по статусу снимается, поиск и остальные фильтры остаются (clearStatuses
   * собирает адрес из формы фильтров, как «Очистить» в списке «Статус»).
   * @return {boolean} true — уходим на другую страницу
   */
  function clearFromSidebar() {
    var f = filter();
    markAllCurrent();
    if (f && typeof f.clearStatuses === 'function' && document.getElementById('statusDropdown')) {
      f.clearStatuses();
      syncActive();
      return false;
    }
    // Списка статусов нет — обычный переход без статуса
    var params = new URLSearchParams(window.location.search);
    Array.from(params.keys()).forEach(function (k) {
      if (k === 'status' || k === 'empty_status' || k === 'page' || /^status\[\d*\]$/.test(k)) params.delete(k);
    });
    window.location.search = params.toString();
    return true;
  }

  function onAllClick(e) {
    var f = filter();
    if (!isHome()) return; // избранное, корзина — обычная ссылка на главную
    if (e.metaKey || e.ctrlKey || e.shiftKey || e.button === 1) return; // новая вкладка — как ссылка
    if (!f || typeof f.clearStatuses !== 'function' || !document.getElementById('statusDropdown')) return;
    e.preventDefault();
    markAllCurrent();
    f.clearStatuses();
    syncActive();
    closeDrawerAndRevealTable();
  }

  // ── Закреплённые ──────────────────────────────────────────────────────

  function renderPinned() {
    var box = document.getElementById('sbPinned');
    var section = document.getElementById('sbPinnedSection');
    if (!box || !section) { syncActive(); return; }
    var f = filter();
    var pinned = f && typeof f.pinnedStatuses === 'function' ? f.pinnedStatuses() : [];
    var pinnedSet = {};
    // Копии собираются заново целиком; движение (sidebar-motion.js) узнаёт
    // их по статусу и доигрывает путь: новая вылетает из списка, снятая тает.
    withMotion(function () {
      while (box.firstChild) box.removeChild(box.firstChild);
      pinned.forEach(function (status) {
        pinnedSet[status] = true;
        var src = rowOf(status);
        if (!src) return; // опустевший закреплённый — в колонке его нет
        var copy = src.cloneNode(true);
        copy.hidden = false;
        copy.classList.add('sb-row--pinned');
        box.appendChild(copy);
      });
      section.hidden = !box.children.length;
    });
    Array.prototype.forEach.call(root.querySelectorAll('.sb-pin'), function (pin) {
      var on = !!pinnedSet[pin.getAttribute('data-status')];
      var name = pin.getAttribute('data-status');
      setAttr(pin, 'aria-pressed', on ? 'true' : 'false');
      setAttr(pin, 'title', on ? 'Открепить' : 'Закрепить');
      setAttr(pin, 'aria-label', (on ? 'Открепить «' : 'Закрепить «') + name + '»');
    });
    renderDeltas(lastChanges);
    syncActive();
  }

  // ── Поиск ─────────────────────────────────────────────────────────────

  function onSearch(e) {
    applySearch(e && e.target ? e.target.value : '');
  }

  /**
   * На время поиска раскрываем папки с совпадениями, остальные прячем.
   * Если совпало имя папки, показываем её целиком.
   */
  function applySearch(q) {
    var f = filter();
    var logic = f && f.logic;
    var variants = logic && typeof logic.queryVariants === 'function' ? logic.queryVariants(q) : null;
    var plain = String(q || '').trim().toLowerCase();
    var searching = plain !== '';
    function matches(name) {
      return !plain || (variants && typeof logic.matchesQuery === 'function'
        ? logic.matchesQuery(name, variants)
        : name.toLowerCase().indexOf(plain) !== -1);
    }
    var shown = 0;
    folderItems().forEach(function (li) {
      var nameEl = li.querySelector('.sb-fold .sb-name');
      var byName = searching && matches(nameEl ? nameEl.textContent : '');
      var any = false;
      Array.prototype.forEach.call(li.querySelectorAll('.sb-row'), function (row) {
        var ok = !searching || byName || matches(row.getAttribute('data-status') || '');
        setHidden(row, !ok);
        if (ok) any = true;
      });
      setHidden(li, searching && !any && !byName);
      if (!li.hidden) shown++;
      // Запоминаем и скрытые папки, ведь «Свернуть все» затрагивает и их.
      var before = li.getAttribute('data-before-search');
      if (searching) {
        if (before === null) li.setAttribute('data-before-search', String(isOpen(li)));
        if (!li.hidden) showFolder(li, true);
      } else if (before !== null) {
        showFolder(li, before === 'true');
        li.removeAttribute('data-before-search');
      }
    });
    Array.prototype.forEach.call(root.querySelectorAll('#sbStatuses > .sb-row'), function (row) {
      var name = row.getAttribute('data-status') || 'Без статуса';
      var ok = matches(name);
      setHidden(row, !ok);
      if (ok) shown++;
    });
    var nothing = document.getElementById('sbNothing');
    setHidden(nothing, shown > 0);
    if (root.classList.contains('has-pick')) markFolders();
    lists.forEach(resetRoving);
  }

  // ── Значки «с прошлого просмотра» ─────────────────────────────────────

  function renderDeltas(changes) {
    lastChanges = Array.isArray(changes) ? changes : [];
    var byName = {};
    lastChanges.forEach(function (c) { if (c && c.delta) byName[c.name] = c; });
    statusButtons().forEach(function (btn) {
      var old = btn.querySelector('.sb-delta');
      if (old) old.parentNode.removeChild(old);
      var c = byName[btn.getAttribute('data-status') || ''];
      if (!c) return;
      var badge = document.createElement('span');
      badge.className = 'sb-delta ' + (c.delta > 0 ? 'is-up' : 'is-down');
      badge.textContent = formatDelta(c.delta);
      badge.title = 'С прошлого просмотра: было ' + formatCount(c.before) + ', стало ' + formatCount(c.after);
      var count = btn.querySelector('.sb-count');
      btn.insertBefore(badge, count);
    });
    // «+N» на папке — сумма значков её статусов
    folderItems().forEach(function (li) {
      var b = foldBtn(li);
      if (!b) return;
      var old2 = b.querySelector('.sb-delta');
      if (old2) old2.parentNode.removeChild(old2);
      var delta = 0;
      membersOf(li).forEach(function (m) { if (byName[m]) delta += byName[m].delta; });
      if (!delta) return;
      var badge2 = document.createElement('span');
      badge2.className = 'sb-delta ' + (delta > 0 ? 'is-up' : 'is-down');
      badge2.textContent = formatDelta(delta);
      badge2.title = 'С прошлого просмотра по статусам папки: ' + formatDelta(delta);
      b.insertBefore(badge2, b.querySelector('.sb-fold-count'));
    });
  }

  // ── Шторка (уже 1200px) ───────────────────────────────────────────────
  // Шире 1200px колонка стоит слева всегда; уже — выезжает по кнопке в шапке.
  // Открытость — класс sb-drawer-open на <html> (вид — core-mac.css, 5а).
  // Пока шторка открыта, она — окно: aria-modal, Tab ходит по кругу внутри,
  // Esc и щелчок по затемнению закрывают, фокус возвращается на кнопку.

  var wideMq = null;
  var openBtn = null;
  var scrim = null;
  var focusBeforeDrawer = null;

  function isDrawerOpen() {
    return document.documentElement.classList.contains('sb-drawer-open');
  }

  function isDrawerMode() {
    return !(wideMq && wideMq.matches);
  }

  /** То, куда можно попасть по Tab внутри шторки, по порядку. */
  function drawerFocusables() {
    return Array.prototype.filter.call(
      root.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), [tabindex]'),
      function (el) { return el.tabIndex >= 0 && el.getClientRects().length > 0; }
    );
  }

  /**
   * Открыть/закрыть шторку. На широком экране открыть нельзя — там колонка и так видна.
   * @param {boolean} open
   * @param {{restoreFocus?: boolean}} [opts] restoreFocus: false — не возвращать фокус на кнопку
   *        (экран расширился, или после выбора статуса фокус уводим к таблице)
   */
  function setDrawer(open, opts) {
    if (!root) return;
    if (open && !isDrawerMode()) open = false;
    if (open === isDrawerOpen()) return;
    document.documentElement.classList.toggle('sb-drawer-open', open);
    if (openBtn) openBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (scrim) scrim.hidden = !open;
    if (open) {
      root.setAttribute('role', 'dialog');
      root.setAttribute('aria-modal', 'true');
      focusBeforeDrawer = document.activeElement;
      var target = visibleItems(root).find(function (b) {
        return b.hasAttribute('aria-current') || b.classList.contains('has-current');
      })
        || root.querySelector('#sbAll[aria-current]')
        || drawerFocusables()[0];
      if (target) target.focus();
      return;
    }
    root.removeAttribute('role');
    root.removeAttribute('aria-modal');
    var back = focusBeforeDrawer;
    focusBeforeDrawer = null;
    if (opts && opts.restoreFocus === false) return;
    if (back && typeof back.focus === 'function' && document.contains(back)) back.focus();
    else if (openBtn) openBtn.focus();
  }

  function openDrawer() { setDrawer(true); }
  function closeDrawer(opts) { setDrawer(false, opts); }

  /**
   * После выбора статуса в шторке: закрыть её и показать таблицу. Уже 1200px
   * над таблицей карточки и фильтры, и без прокрутки выбор было бы не видно.
   */
  function closeDrawerAndRevealTable() {
    if (!isDrawerOpen()) return;
    closeDrawer({ restoreFocus: false });
    if (openBtn) openBtn.focus({ preventScroll: true });
    var bar = document.querySelector('.toolbar');
    if (!bar) return;
    var header = document.querySelector('.workspace-header');
    var stuck = header && window.getComputedStyle(header).position === 'sticky';
    var offset = stuck ? header.getBoundingClientRect().height : 0;
    var top = bar.getBoundingClientRect().top;
    if (top >= offset && top < window.innerHeight * 0.5) return; // таблица и так на виду
    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    window.scrollTo({ top: Math.max(0, top + window.pageYOffset - offset - 8), behavior: reduce ? 'auto' : 'smooth' });
  }

  function onDrawerKey(e) {
    if (!isDrawerOpen()) return;
    if (e.key === 'Escape') {
      // Открыт выбор таблицы внутри колонки — Esc закрывает сначала его (Bootstrap)
      if (root.querySelector('.dropdown-menu.show')) return;
      e.preventDefault();
      closeDrawer();
      return;
    }
    if (e.key !== 'Tab') return;
    var items = drawerFocusables();
    if (!items.length) return;
    var first = items[0];
    var last = items[items.length - 1];
    var inside = root.contains(document.activeElement);
    if (e.shiftKey && (document.activeElement === first || !inside)) {
      e.preventDefault();
      last.focus();
    } else if (!e.shiftKey && (document.activeElement === last || !inside)) {
      e.preventDefault();
      first.focus();
    }
  }

  function initDrawer() {
    openBtn = document.getElementById('sbOpenBtn');
    scrim = document.getElementById('sbScrim');
    if (window.matchMedia) {
      wideMq = window.matchMedia('(min-width: 1200px)');
      var onWide = function () { if (!isDrawerMode()) closeDrawer({ restoreFocus: false }); };
      if (typeof wideMq.addEventListener === 'function') wideMq.addEventListener('change', onWide);
      else if (typeof wideMq.addListener === 'function') wideMq.addListener(onWide); // Safari < 14
    }
    if (openBtn) {
      openBtn.addEventListener('click', function () { setDrawer(!isDrawerOpen()); });
    }
    if (scrim) scrim.addEventListener('click', function () { closeDrawer(); });
    document.addEventListener('keydown', onDrawerKey);
  }

  // ── Тема ──────────────────────────────────────────────────────────────

  function syncTheme() {
    var mode = document.documentElement.getAttribute('data-theme-mode') || 'auto';
    Array.prototype.forEach.call(root.querySelectorAll('.sb-seg [data-theme-mode]'), function (b) {
      b.setAttribute('aria-pressed', b.getAttribute('data-theme-mode') === mode ? 'true' : 'false');
    });
  }

  // ── Клавиатура: одна остановка Tab на список, дальше стрелки ─────────

  var ROVING = '.sb-status, .sb-fold';

  function isVisibleIn(list, button) {
    var hidden = button.parentElement ? button.parentElement.closest('[hidden]') : null;
    return !hidden || !list.contains(hidden);
  }

  /** Строки списка, до которых можно дойти стрелками: не в свёрнутой папке, не спрятаны поиском. */
  function visibleItems(list) {
    return Array.prototype.filter.call(list.querySelectorAll(ROVING), function (b) {
      return isVisibleIn(list, b);
    });
  }

  function setTabStop(items, current) {
    for (var i = 0; i < items.length; i++) {
      var index = items[i] === current ? 0 : -1;
      if (items[i].tabIndex !== index || (index === 0 && !items[i].hasAttribute('tabindex'))) {
        items[i].tabIndex = index;
      }
    }
  }

  function resetRoving(list) {
    var items = list.querySelectorAll(ROVING);
    var focus = document.activeElement;
    var first = null;
    var selected = null;
    // Ближайшего скрытого предка ищем лишь у кандидатов на остановку Tab.
    // Учитываем и скрытые строки при сбросе старого tabIndex.
    for (var i = 0; i < items.length; i++) {
      var b = items[i];
      var current = !selected && b.getAttribute('aria-current') === 'true';
      if (b !== focus && first && !current) continue;
      if (!isVisibleIn(list, b)) continue;
      if (b === focus) { setTabStop(items, b); return; }
      if (!first) first = b;
      if (current) selected = b;
    }
    setTabStop(items, selected || first);
  }

  /**
   * Пробел на строке статуса — добавить к выбранным / убрать (как кружок),
   * Enter — по-прежнему «только этот». Так устроены списки с несколькими
   * галочками: пробел отмечает, Enter открывает.
   */
  function isSpace(e) { return e.key === ' ' || e.key === 'Spacebar'; }

  function onListKeyUp(e) {
    // Кнопка нажимается пробелом при ОТПУСКАНИИ: без этого вслед за
    // добавлением сработал бы ещё и щелчок «только этот»
    if (isSpace(e) && e.target && e.target.classList && e.target.classList.contains('sb-status')) e.preventDefault();
  }

  function onListKey(e) {
    var list = e.currentTarget;
    if (isSpace(e) && e.target && e.target.classList && e.target.classList.contains('sb-status')) {
      e.preventDefault();
      if (!e.repeat) onPick([e.target.getAttribute('data-status') || '']);
      return;
    }
    if (['ArrowDown', 'ArrowUp', 'ArrowLeft', 'ArrowRight', 'Home', 'End'].indexOf(e.key) === -1) return;
    var cur = document.activeElement;
    var items = list.querySelectorAll(ROVING);
    var i = Array.prototype.indexOf.call(items, cur);
    if (i === -1 || !isVisibleIn(list, cur)) return;
    var next = null;
    var folder = cur.classList.contains('sb-fold') ? cur.closest('.sb-folder') : null;
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp' || e.key === 'Home' || e.key === 'End') {
      // До первого видимого соседа. На границе списка фокус остаётся на месте.
      var step = e.key === 'ArrowUp' || e.key === 'End' ? -1 : 1;
      var start = e.key === 'Home' ? 0 : (e.key === 'End' ? items.length - 1 : i + step);
      next = cur;
      for (var j = start; j >= 0 && j < items.length; j += step) {
        if (isVisibleIn(list, items[j])) { next = items[j]; break; }
      }
    } else if (e.key === 'ArrowRight' && folder) {
      e.preventDefault();
      if (!isOpen(folder)) { setOpen(folder, true); return; }
      next = visibleItems(foldBody(folder))[0] || null;
    } else if (e.key === 'ArrowLeft' && folder) {
      e.preventDefault();
      if (isOpen(folder)) setOpen(folder, false);
      return;
    } else if (e.key === 'ArrowLeft') {
      var parent = cur.closest('.sb-folder');
      next = parent ? foldBtn(parent) : null;
    }
    if (!next) return;
    e.preventDefault();
    // Мышью фокус мог попасть на строку вне очереди Tab.
    if (cur.tabIndex !== 0) setTabStop(items, next);
    else if (cur !== next) { cur.tabIndex = -1; next.tabIndex = 0; }
    if (cur !== next) next.focus();
  }

  // ── Публичное ─────────────────────────────────────────────────────────

  /**
   * Новые числа после обновления счётчиков (dashboard-refresh.js). Сами числа
   * в строках уже обновил DashboardStatusFilter.updateCounts — здесь полоски
   * величины и «Аккаунты».
   * @param {Object<string, number>} byStatus вся таблица, без фильтра
   * @param {number} [total]
   */
  function update(byStatus, total) {
    if (!root || !byStatus || typeof byStatus !== 'object') return;
    lastByStatus = byStatus;
    if (typeof total === 'number' && isFinite(total)) lastTotal = total;
    var s = shares(byStatus);
    Array.prototype.forEach.call(root.querySelectorAll('.sb-status'), function (btn) {
      var name = btn.getAttribute('data-status') || '';
      var bar = btn.querySelector('.sb-mag i');
      if (bar && Object.prototype.hasOwnProperty.call(s, name)) {
        var transform = 'scaleX(' + s[name] + ')';
        if (bar.style.transform !== transform) bar.style.transform = transform;
      }
    });
    folderSums(byStatus);
    var totalEl = document.getElementById('sbTotal');
    if (totalEl && typeof total === 'number' && isFinite(total)) {
      var text = formatCount(total);
      if (totalEl.textContent !== text) totalEl.textContent = text;
    }
    var st = urlState();
    renderView(st, byStatus);
    markFolders(st, byStatus);
  }

  /** Раскрыть / свернуть папку по id (меню «Свернуть все» в sidebar-folders.js). */
  function setFolderOpen(id, open) {
    folderItems().forEach(function (li) { if (li.getAttribute('data-folder') === id) setOpen(li, !!open); });
  }

  /**
   * Перечитать колонку после того, как sidebar-folders.js переложил строки
   * по папкам: суммы, значки, подсветка, поиск, остановка Tab.
   */
  function refresh() {
    if (!root) return;
    folderSums(lastByStatus || countsFromDom());
    renderPinned(); // заодно значки и подсветка
    var search = document.getElementById('sbSearch');
    if (search && search.value) applySearch(search.value);
  }

  /**
   * Числа колонки из свежей разметки страницы — после восстановления и
   * удаления в избранном и корзине (list-refresh.js перерисовывает только
   * список, а колонка стоит вне его). Берутся из колонки в ответе сервера:
   * те же числа, что нарисовал бы переход на страницу. Статус, которого в
   * ответе уже нет, — ноль; новых строк не добавляем (их нет и в списке
   * фильтра до перезагрузки).
   * @param {Document} doc разобранный ответ
   */
  function syncCountsFrom(doc) {
    if (!root || !doc || typeof doc.getElementById !== 'function') return;
    var fresh = doc.getElementById('macSidebar');
    if (!fresh) return;
    var byStatus = {};
    Array.prototype.forEach.call(fresh.querySelectorAll('#sbStatuses .sb-status'), function (btn) {
      var c = btn.querySelector('.sb-count');
      if (c) byStatus[btn.getAttribute('data-status') || ''] = parseInt(c.textContent.replace(/\D/g, ''), 10) || 0;
    });
    Array.prototype.forEach.call(root.querySelectorAll('.sb-status'), function (btn) {
      var c = btn.querySelector('.sb-count');
      if (!c) return;
      var name = btn.getAttribute('data-status') || '';
      var text = formatCount(Object.prototype.hasOwnProperty.call(byStatus, name) ? byStatus[name] : 0);
      if (c.textContent !== text) c.textContent = text;
    });
    var t = fresh.querySelector('#sbTotal');
    var total = t ? (parseInt(t.textContent.replace(/\D/g, ''), 10) || 0) : undefined;
    update(byStatus, total);
  }

  function init() {
    root = document.getElementById('macSidebar');
    if (!root || root.getAttribute('data-bound') === '1') return;
    root.setAttribute('data-bound', '1');

    lists = [document.getElementById('sbStatuses'), document.getElementById('sbPinned')].filter(Boolean);
    lists.forEach(function (list) {
      list.addEventListener('keydown', onListKey);
      list.addEventListener('keyup', onListKeyUp);
    });

    root.addEventListener('click', function (e) {
      var pin = e.target.closest('.sb-pin');
      if (pin) {
        var f = filter();
        if (f && typeof f.togglePinStatus === 'function') f.togglePinStatus(pin.getAttribute('data-status'));
        else warn('Колонка: список статусов не поднялся, закрепить нельзя');
        return;
      }
      // Cmd (Мак) / Ctrl (Windows) — добавить к выбранным, как в Finder и
      // Проводнике. Ctrl-щелчок на Маке — меню (contextmenu), щелчка нет.
      var adding = e.metaKey || e.ctrlKey;
      var fold = e.target.closest('.sb-fold');
      if (fold) {
        var folderLi = fold.closest('.sb-folder');
        if (adding && folderLi && !e.target.closest('.sb-fold-chev')) { onPick(membersOf(folderLi)); return; }
        if (!onFolderClick(fold, !!e.target.closest('.sb-fold-chev'), e.detail)) closeDrawerAndRevealTable();
        return;
      }
      var st = e.target.closest('.sb-status');
      if (st && (e.target.closest('.sb-mark') || adding)) { onPick([st.getAttribute('data-status') || '']); return; }
      if (st) { if (!onStatusClick(st, e.detail)) closeDrawerAndRevealTable(); return; }
      var mode = e.target.closest('.sb-seg [data-theme-mode]');
      if (mode && window.DashboardTheme) window.DashboardTheme.setMode(mode.getAttribute('data-theme-mode'));
    });
    var all = document.getElementById('sbAll');
    if (all) all.addEventListener('click', onAllClick);
    var pickedBtn = document.getElementById('sbPickedClear');
    if (pickedBtn) pickedBtn.addEventListener('click', onPickedButton);
    var search = document.getElementById('sbSearch');
    if (search) search.addEventListener('input', onSearch);

    document.addEventListener('dashboard:status-quick-changed', renderPinned);
    document.addEventListener('dashboard:status-changes', function (e) {
      renderDeltas(e && e.detail ? e.detail.changes : []);
    });
    document.addEventListener('dashboard:theme-change', syncTheme);
    window.addEventListener('popstate', syncActive);
    if (window.DashboardRefresh && typeof window.DashboardRefresh.onAfterRefresh === 'function') {
      window.DashboardRefresh.onAfterRefresh(function (info) {
        if (!info || info.applied !== false) syncActive();
      });
    }

    var sc = window.DashboardStatusChanges;
    if (sc && typeof sc.changes === 'function') lastChanges = sc.changes();
    renderPinned(); // заодно значки и подсветка
    syncTheme();
    initDrawer();
    // Правка папок: меню, перетаскивание, «Предложить раскладку»
    if (window.DashboardSidebarFolders && typeof window.DashboardSidebarFolders.init === 'function') {
      window.DashboardSidebarFolders.init(root);
    }
  }

  window.DashboardSidebar = {
    init: init,
    update: update,
    syncCountsFrom: syncCountsFrom,
    refresh: refresh,
    setFolderOpen: setFolderOpen,
    openDrawer: openDrawer,
    closeDrawer: closeDrawer,
    /** Добавить к выбранным / убрать (меню колонки, sidebar-folders.js). */
    pick: function (target) { return onPick(target); },
    isPicked: isPicked,
    /** Главная ли это: в избранном и корзине выбирать несколько не из чего. */
    isHome: function () { return isHome(); },
    logic: { shares: shares, activeFrom: activeFrom, clickIntent: clickIntent, pickToggle: pickToggle, pickedCaption: pickedCaption, formatCount: formatCount, formatDelta: formatDelta, viewTitle: viewTitle, countCaption: countCaption, homeHref: homeHref }
  };
})();
