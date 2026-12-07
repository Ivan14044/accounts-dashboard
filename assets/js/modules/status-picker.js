/**
 * Поле статуса «выбери из списка или впиши свой».
 *
 * Зачем (15.11.2026). В окне «Проверка на валидность» невалидные аккаунты
 * можно было перенести только в статус, который уже есть в базе: обычный
 * выпадающий список из ~100 строк. Нового статуса под свежую пачку (например,
 * «invalid_15_11») там не было — приходилось закрывать окно и переносить в
 * другом месте. Теперь в поле можно набрать любое имя: если такого статуса
 * нет, он появляется в момент переноса (статус — это просто значение в строке
 * аккаунта, отдельного справочника статусов в базе нет).
 *
 * Что поле делает сверх обычного списка:
 *   - ищет по мере набора, понимая русскую раскладку и транслит — тем же
 *     поиском, что фильтр статусов (DashboardStatusFilter.logic), если он есть;
 *   - заранее, под полем, говорит, что будет: «существующий» / «будет создан
 *     новый» / «такой уже есть как …» / что не так с именем;
 *   - не плодит двойники по регистру: «PERECHEK_NEW» при живом «perechek_new»
 *     уходит на сервер как «perechek_new». Коллация MySQL регистронезависимая,
 *     в фильтре и счётчиках такие статусы склеиваются, а в базе жили бы двумя
 *     написаниями — путаница без пользы. Похожие, но не равные имена
 *     («perechek new» при «perechek_new») не подменяются, а только
 *     подсвечиваются с кнопкой «взять его»: это может быть осознанный выбор;
 *   - проверяет имя по тем же правилам, что сервер (Validator::validateStatus):
 *     буквы, цифры, «_», «-», пробел. Длина — до 50 знаков, а не 100, как в
 *     валидаторе: колонка status в эталонной схеме VARCHAR(50), и длинное имя
 *     база молча обрезала бы (или отвергла, смотря по sql_mode);
 *   - помнит последние применённые статусы и ставит их первыми (localStorage,
 *     своя запись для каждой таблицы — по той же причине, что у фильтра
 *     статусов: все работают под одним входом в базу, «личное» на сервере
 *     оказалось бы общим). Несколько полей одной таблицы с разным смыслом
 *     ведут свои записи через opts.scope (с 06.12.2026 в окне проверки у
 *     валидных — scope 'valid', у невалидных — без scope, то есть прежняя
 *     запись), а last()/set() дают вызывающему подставить в поле последний
 *     статус своей группы.
 *
 * Чего здесь осознанно НЕТ:
 *   - отправки на сервер: поле только решает, какой статус выбран, применяет
 *     его вызывающий модуль (dashboard-validate.js);
 *   - отправки по Enter: Enter лишь выбирает строку списка. Случайный Enter не
 *     должен переносить сотни аккаунтов.
 *
 *   - показывает рядом с каждым статусом, сколько в нём аккаунтов (по всей
 *     таблице, те же числа, что в фильтре статусов) и обновляет их вместе с
 *     таблицей — после переноса числа сразу новые.
 *
 *   - раскладывает список по папкам статусов (те же, что в колонке слева):
 *     при пустом поле — заголовок на папку, при поиске — подпись папки у
 *     строки. Обычные выпадающие списки статусов на странице
 *     (select[data-status-options]) раскладываются по <optgroup>
 *     (initSelects, с 06.12.2026).
 *
 * С 07.12.2026 это поле стоит во всех окнах, где выбирают статус для
 * переноса: «Проверка на валидность», «Изменить статус», «Массовый перенос».
 * Раньше в двух последних было два поля — список «Выберите статус» и строка
 * «Новый статус» через «или», без подсказок и без чисел, и набранное в строке
 * молча побеждало выбранное в списке. Что добавилось ради этого:
 *   - readData(input): список статусов и числа из атрибутов data-statuses /
 *     data-status-counts самого поля (их пишет сервер, status_picker_json());
 *   - opts.wide: поле во всю ширину окна, а не до 320px;
 *   - открытое поле показывает ВЕСЬ список с подсвеченным текущим статусом;
 *     отбор начинается, только когда человек начал печатать (viewQuery).
 *     Раньше поле с «avtoreg_app» внутри открывалось списком из одной строки;
 *   - подсказка у существующего статуса говорит, сколько в нём аккаунтов;
 *   - созданный в одном окне статус сразу появляется в полях остальных окон
 *     (learnStatus), без перезагрузки страницы;
 *   - длинные имена в списке переносятся, а не обрезаются многоточием.
 *
 * Список раскрывается по щелчку, набору и стрелке вниз — но НЕ оттого, что в
 * поле встал курсор (с 07.12.2026): окно «Изменить статус» ставит курсор в
 * поле при открытии, и список раскрывался сам вместе с окном.
 *
 * Наружу: window.DashboardStatusPicker = { attach, readData, addToSelects,
 *   groupSelects, initSelects, updateCounts, logic }.
 * logic.* — чистые функции без DOM, их гоняет tests/status-picker.test.cjs.
 */
(function () {
  'use strict';

  /** Длина колонки status в эталонной схеме (DatabaseSchemaManager). */
  var MAX_LEN = 50;
  /** Сколько последних применённых статусов помним. */
  var RECENT_MAX = 8;

  // \p{L} в литерале регулярки — синтаксическая ошибка в старом движке, и она
  // уронила бы весь бандл dashboard.sync.js. Поэтому через конструктор в try:
  // нет поддержки — проверку по символам оставляем серверу.
  var ALLOWED = null;
  try { ALLOWED = new RegExp('^[\\p{L}0-9_\\-\\s]+$', 'u'); } catch (e) { ALLOWED = null; }

  // ── Чистая логика ────────────────────────────────────────────────────────

  /** Поиск фильтра статусов, если он загружен; берётся в момент вызова. */
  function filterLogic() {
    var f = typeof window !== 'undefined' ? window.DashboardStatusFilter : null;
    return f && f.logic && typeof f.logic.matchesQuery === 'function' ? f.logic : null;
  }

  function normalize(text) {
    var fl = filterLogic();
    if (fl && typeof fl.normalizeText === 'function') return fl.normalizeText(text);
    return String(text == null ? '' : text).toLowerCase().replace(/[\s_\-.]+/g, ' ').trim();
  }

  function variantsOf(query) {
    var fl = filterLogic();
    if (fl) return fl.queryVariants(query);
    var n = normalize(query);
    return n === '' ? [] : [n];
  }

  /** Убрать пробелы по краям и схлопнуть повторы внутри. */
  function clean(text) {
    return String(text == null ? '' : text).replace(/\s+/g, ' ').trim();
  }

  function charLength(s) {
    // Array.from считает символы, а не UTF-16 половинки (эмодзи — один знак).
    return Array.from ? Array.from(s).length : s.length;
  }

  /**
   * Что выйдет из набранного текста.
   *
   * @param {*} typed что в поле
   * @param {string[]} existing статусы, которые уже есть в таблице
   * @return {{kind: string, value: string, error: (string|null), similar: (string|null)}}
   *   kind: 'empty'    — ничего не выбрано;
   *         'existing' — точное совпадение с существующим;
   *         'case'     — отличается только регистром, value = существующее написание;
   *         'new'      — будет создан, similar = похожий существующий или null;
   *         'invalid'  — имя не пройдёт сервер, error = почему (по-русски).
   *   Существующий статус проходит без проверки знаков: он уже лежит в базе.
   */
  function resolve(typed, existing) {
    var list = Array.isArray(existing) ? existing : [];
    var value = clean(typed);
    var out = { kind: 'empty', value: value, error: null, similar: null };
    if (value === '') return out;

    if (list.indexOf(value) !== -1) { out.kind = 'existing'; return out; }

    var lower = value.toLowerCase();
    for (var i = 0; i < list.length; i++) {
      if (String(list[i]).toLowerCase() === lower) {
        out.kind = 'case';
        out.value = list[i];
        return out;
      }
    }

    if (charLength(value) > MAX_LEN) {
      out.kind = 'invalid';
      out.error = 'Слишком длинное имя: не больше ' + MAX_LEN + ' знаков';
      return out;
    }
    if (ALLOWED && !ALLOWED.test(value)) {
      out.kind = 'invalid';
      out.error = 'Можно только буквы, цифры, пробел, «_» и «-»';
      return out;
    }

    out.kind = 'new';
    var n = normalize(value);
    for (var j = 0; j < list.length; j++) {
      if (normalize(list[j]) === n) { out.similar = list[j]; break; }
    }
    return out;
  }

  /**
   * Список подсказок под полем.
   *
   * @param {string[]} list все статусы в исходном порядке
   * @param {*} query набранный текст
   * @param {string[]} [recent] недавние — встают первыми, если они есть в list
   * @return {string[]} пустой запрос — весь список (недавние сверху); иначе
   *   совпадения: точные, потом начинающиеся с запроса, потом остальные,
   *   внутри группы — в исходном порядке.
   */
  function suggest(list, query, recent) {
    var all = Array.isArray(list) ? list : [];
    var present = {};
    all.forEach(function (s) { present[s] = true; });
    var head = [];
    (Array.isArray(recent) ? recent : []).forEach(function (s) {
      if (present[s] && head.indexOf(s) === -1) head.push(s);
    });
    var base = head.concat(all.filter(function (s) { return head.indexOf(s) === -1; }));

    var variants = variantsOf(query);
    if (variants.length === 0) return base;

    var fl = filterLogic();
    var ranked = [];
    base.forEach(function (s, idx) {
      var matched = fl ? fl.matchesQuery(s, variants) : normalize(s).indexOf(variants[0]) !== -1;
      if (!matched) return;
      var n = normalize(s);
      var rank = 2;
      for (var i = 0; i < variants.length; i++) {
        if (n === variants[i]) { rank = 0; break; }
        if (n.indexOf(variants[i]) === 0) rank = Math.min(rank, 1);
      }
      ranked.push({ s: s, rank: rank, idx: idx });
    });
    ranked.sort(function (a, b) { return a.rank - b.rank || a.idx - b.idx; });
    return ranked.map(function (r) { return r.s; });
  }

  /** Запомнить применённый статус: он встаёт первым, повторов нет, не больше RECENT_MAX. */
  function remember(recent, status) {
    var list = Array.isArray(recent) ? recent : [];
    return [status].concat(list.filter(function (s) { return s !== status; })).slice(0, RECENT_MAX);
  }

  /** Вставить статус в отсортированный без учёта регистра список (как отдаёт сервер). */
  function insertSorted(list, status) {
    var out = list.slice();
    if (out.indexOf(status) !== -1) return out;
    var low = status.toLowerCase();
    var at = out.length;
    for (var i = 0; i < out.length; i++) {
      if (String(out[i]).toLowerCase() > low) { at = i; break; }
    }
    out.splice(at, 0, status);
    return out;
  }

  /**
   * Подпись числа аккаунтов в статусе — тем же форматом, что в фильтре
   * статусов («14 319»), чтобы числа в двух местах читались одинаково.
   *
   * @param {Object<string, number>|null} counts byStatus с сервера (вся таблица, без фильтра)
   * @param {string} status
   * @return {string} нет данных или мусор — «0»
   */
  function countLabel(counts, status) {
    var n = 0;
    if (counts && typeof counts === 'object' && Object.prototype.hasOwnProperty.call(counts, status)) {
      n = Math.floor(Number(counts[status]));
      if (!isFinite(n) || n < 0) n = 0;
    }
    return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0'); // как formatCount() в status-filter.js
  }

  /**
   * Список статусов после свежих чисел с сервера: статусы, появившиеся в базе
   * (их создал кто-то другой или внешняя программа), добавляются на своё место
   * по алфавиту. Обнулившиеся НЕ убираются — в статус можно переносить и
   * тогда, когда в нём сейчас никого нет. Пустой статус ('') не статус.
   *
   * @param {string[]} list
   * @param {Object<string, number>|null} counts
   * @return {string[]}
   */
  function mergeStatuses(list, counts) {
    var out = Array.isArray(list) ? list.slice() : [];
    if (!counts || typeof counts !== 'object') return out;
    Object.keys(counts).forEach(function (st) {
      if (st !== '' && Number(counts[st]) > 0) out = insertSorted(out, st);
    });
    return out;
  }

  /**
   * «аккаунт / аккаунта / аккаунтов» для числа.
   * @param {*} n мусор и отрицательные — как ноль
   * @return {string}
   */
  function accountsWord(n) {
    var v = Math.floor(Number(n));
    if (!isFinite(v) || v < 0) v = 0;
    var d = v % 10;
    var dd = v % 100;
    if (d === 1 && dd !== 11) return 'аккаунт';
    if (d >= 2 && d <= 4 && (dd < 12 || dd > 14)) return 'аккаунта';
    return 'аккаунтов';
  }

  /**
   * Подсказка под полем, когда выбран существующий статус: сколько в нём
   * аккаунтов сейчас (вся таблица, те же числа, что в списке). Чисел нет
   * (старая страница без них) — просто «уже есть».
   *
   * @param {Object<string, number>|null} counts
   * @param {string} status
   * @return {string}
   */
  function existingHint(counts, status) {
    if (!counts || typeof counts !== 'object') return 'Статус уже есть в базе';
    var label = countLabel(counts, status);
    if (label === '0') return 'Статус уже есть — сейчас в нём пусто';
    return 'Статус уже есть — в нём сейчас ' + label + ' ' + accountsWord(label.replace(/\D/g, ''));
  }

  /**
   * Список статусов и числа для поля — из его атрибутов data-statuses и
   * data-status-counts (сервер пишет их функцией status_picker_json()).
   * Битый атрибут не роняет поле: список пуст, чисел нет.
   *
   * @param {{getAttribute: function(string): (string|null)}|null} input
   * @return {{statuses: string[], counts: (Object<string, number>|null)}}
   */
  function readData(input) {
    var out = { statuses: [], counts: null };
    if (!input || typeof input.getAttribute !== 'function') return out;
    var list = null;
    var counts = null;
    try { list = JSON.parse(input.getAttribute('data-statuses') || '[]'); } catch (e) { list = null; }
    try { counts = JSON.parse(input.getAttribute('data-status-counts') || 'null'); } catch (e) { counts = null; }
    if (Array.isArray(list)) {
      out.statuses = list.filter(function (s) { return typeof s === 'string' && s !== ''; });
    }
    if (counts && typeof counts === 'object' && !Array.isArray(counts)) out.counts = counts;
    return out;
  }

  /**
   * По какому тексту отбирать строки списка. Пока человек не начал печатать
   * (поле только открыли, а в нём уже стоит статус) — весь список: иначе
   * поле с «avtoreg_app» внутри открывалось списком из одной строки, и
   * другой статус приходилось искать, сначала стерев этот.
   *
   * @param {boolean} typed печатали ли после открытия списка
   * @param {*} value что в поле
   * @return {string}
   */
  function viewQuery(typed, value) {
    return typed ? clean(value) : '';
  }

  // ── Папки статусов (с 06.12.2026) ────────────────────────────────────────
  // Те же папки, что в колонке слева (status-folders.js). Модуль может не
  // быть загружен (другая страница, старый кэш) — тогда список прежний.

  /** Заголовок для статусов вне папок, когда папки есть. */
  var NO_FOLDER = 'Без папки';

  /** Модуль папок, если он есть; берётся в момент вызова. */
  function foldersApi() {
    var f = typeof window !== 'undefined' ? window.DashboardStatusFolders : null;
    return f && f.logic && typeof f.logic.pickerGroups === 'function' ? f : null;
  }

  /** Текущие папки страницы; нет модуля или данных — []. */
  function currentFolders() {
    var f = foldersApi();
    if (!f || typeof f.get !== 'function') return [];
    try { return f.get().folders || []; } catch (e) { return []; }
  }

  /**
   * Разложить статусы по папкам: [{title, values}] или null, если раскладывать
   * нечего (нет модуля, нет папок или ни один статус списка в папках не лежит —
   * тогда один заголовок «Без папки» был бы просто шумом).
   */
  function folderGroups(values, folders) {
    var f = foldersApi();
    if (!f || !Array.isArray(folders) || folders.length === 0) return null;
    var groups = f.logic.pickerGroups(values, folders);
    if (!groups.some(function (g) { return g.name !== null; })) return null;
    return groups.map(function (g) {
      return { title: g.name === null ? NO_FOLDER : g.name, values: g.statuses };
    });
  }

  /**
   * Как показать список под полем: разделы с заголовками.
   *   - идёт поиск — один раздел без заголовка, порядок совпадений как у
   *     suggest() (точные первыми); папку подписывает folderName() у строки;
   *   - поле пустое — «Недавние» наверху (их suggest() уже поставил первыми),
   *     дальше по папкам в порядке владельца и «Без папки»; папок нет —
   *     прежнее «Все статусы» (заголовок только если были недавние).
   *
   * @param {string[]} names результат suggest()
   * @param {string[]} recent недавние
   * @param {string} query набранное
   * @param {Array} folders [{id, name, statuses}]
   * @return {Array<{title: (string|null), values: string[]}>}
   */
  function sections(names, recent, query, folders) {
    var list = Array.isArray(names) ? names.slice() : [];
    if (clean(query) !== '') return [{ title: null, values: list }];
    var rec = Array.isArray(recent) ? recent : [];
    var n = 0;
    while (n < list.length && rec.indexOf(list[n]) !== -1) n++;
    var head = list.slice(0, n);
    var rest = list.slice(n);
    var out = head.length ? [{ title: 'Недавние', values: head }] : [];
    var groups = folderGroups(rest, folders);
    if (groups) return out.concat(groups);
    if (rest.length) out.push({ title: head.length ? 'Все статусы' : null, values: rest });
    return out;
  }

  /** Имя папки, где лежит статус; '' — ни в какой (или папок нет). */
  function folderName(status, folders) {
    var f = foldersApi();
    if (!f || !Array.isArray(folders)) return '';
    var id = f.logic.folderOf(folders, status);
    var name = '';
    folders.forEach(function (x) { if (x && x.id === id && id !== null) name = String(x.name); });
    return name;
  }

  /**
   * План обычного выпадающего списка (select[data-status-options]):
   * [{label, values}] — label null значит «без <optgroup>».
   * @param {string[]} values статусы в нужном порядке
   * @param {Array} folders
   */
  function selectPlan(values, folders) {
    var list = Array.isArray(values) ? values.slice() : [];
    if (!list.length) return [];
    var groups = folderGroups(list, folders);
    if (!groups) return [{ label: null, values: list }];
    return groups.map(function (g) { return { label: g.title, values: g.values }; });
  }

  var logic = {
    accountsWord: accountsWord,
    existingHint: existingHint,
    readData: readData,
    viewQuery: viewQuery,
    sections: sections,
    folderName: folderName,
    selectPlan: selectPlan,
    NO_FOLDER: NO_FOLDER,
    MAX_LEN: MAX_LEN,
    countLabel: countLabel,
    mergeStatuses: mergeStatuses,
    RECENT_MAX: RECENT_MAX,
    clean: clean,
    resolve: resolve,
    suggest: suggest,
    remember: remember,
    insertSorted: insertSorted,
    storageKey: storageKey
  };

  // ── Хранилище недавних ───────────────────────────────────────────────────

  /**
   * Ключ «недавних» в localStorage. scope — своя запись для поля с другим
   * назначением в той же таблице: в окне проверки валидные и невалидные
   * обычно уходят в разные статусы (с 06.12.2026). Без scope ключ прежний —
   * недавние, накопленные до этого, не теряются.
   */
  function storageKey(table, scope) {
    var prefix = window.LS_KEY_STATUS_APPLIED || 'dashboard_status_applied_v1';
    return prefix + ':' + (table || 'accounts') + (scope ? ':' + scope : '');
  }

  function loadRecent(table, scope) {
    try {
      var raw = window.localStorage.getItem(storageKey(table, scope));
      var arr = raw ? JSON.parse(raw) : [];
      return Array.isArray(arr) ? arr.filter(function (s) { return typeof s === 'string' && s !== ''; }).slice(0, RECENT_MAX) : [];
    } catch (e) {
      return []; // запрет хранилища или мусор в нём — просто без недавних
    }
  }

  function saveRecent(table, scope, list) {
    try { window.localStorage.setItem(storageKey(table, scope), JSON.stringify(list)); } catch (e) { /* без недавних */ }
  }

  // ── Живое поле ───────────────────────────────────────────────────────────

  var uid = 0;

  /**
   * Превратить input в поле с подсказками.
   *
   * @param {HTMLInputElement} input
   * @param {Object} opts
   * @param {string[]} opts.statuses статусы таблицы
   * @param {string} [opts.table] имя таблицы — для недавних
   * @param {string} [opts.scope] своя запись недавних в этой таблице (см. storageKey)
   * @param {Object<string, number>} [opts.counts] сколько аккаунтов в каждом статусе
   * @param {HTMLElement} [opts.hint] куда писать, что будет
   * @param {boolean} [opts.wide] во всю ширину (окна смены статуса и переноса);
   *   без него поле не шире 320px — так оно стоит в строке с кнопкой
   * @param {function(Object)} [opts.onChange] зовётся с результатом resolve()
   * @return {Object|null} управление полем; null — нет input
   */
  function attach(input, opts) {
    if (!input) return null;
    opts = opts || {};
    var statuses = Array.isArray(opts.statuses) ? opts.statuses.slice() : [];
    var counts = opts.counts && typeof opts.counts === 'object' ? opts.counts : null;
    var table = opts.table || 'accounts';
    var scope = opts.scope ? String(opts.scope) : '';
    var recent = loadRecent(table, scope);
    var hint = opts.hint || null;
    var listId = 'statusPickerList' + (++uid);
    var items = [];       // [{value, create}]
    var active = -1;
    var open = false;
    var typed = false;    // печатали ли с открытия списка (см. viewQuery)

    var wrap = document.createElement('div');
    wrap.className = 'status-picker' + (opts.wide ? ' status-picker--wide' : '');
    input.parentNode.insertBefore(wrap, input);
    wrap.appendChild(input);

    var list = document.createElement('ul');
    list.className = 'status-picker-list';
    list.id = listId;
    list.setAttribute('role', 'listbox');
    list.hidden = true;
    // Список живёт прямо в <body>, а не рядом с полем. position: fixed внутри
    // предка с transform считается от этого предка, а не от окна: в окне
    // проверки showPane() оставляет на панели результатов transform:
    // translateY(0), и список уезжал на 250px вниз за край модалки
    // (замерено на стенде 15.11.2026). Из <body> координаты всегда экранные,
    // и край модалки список не обрезает. Клики по нему модалку не закрывают:
    // Bootstrap закрывает её только по щелчку в саму подложку .modal.
    document.body.appendChild(list);

    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-expanded', 'false');
    input.setAttribute('aria-controls', listId);
    input.setAttribute('autocomplete', 'off');
    input.setAttribute('spellcheck', 'false');
    input.setAttribute('maxlength', String(MAX_LEN + 20)); // запас, чтобы показать ошибку длины, а не молча резать

    function current() { return resolve(input.value, statuses); }

    function el(tag, cls, text) {
      var n = document.createElement(tag);
      if (cls) n.className = cls;
      if (text != null) n.textContent = text;
      return n;
    }

    function renderHint(res) {
      if (!hint) return;
      hint.textContent = '';
      hint.className = 'status-picker-hint';
      if (res.kind === 'empty') {
        hint.classList.add('is-muted');
        hint.textContent = 'Выберите из списка или впишите новый статус';
      } else if (res.kind === 'existing') {
        hint.classList.add('is-muted');
        hint.textContent = existingHint(counts, res.value);
      } else if (res.kind === 'case') {
        hint.classList.add('is-info');
        hint.appendChild(document.createTextNode('Такой статус уже есть — будет записан как '));
        hint.appendChild(el('b', null, '«' + res.value + '»'));
      } else if (res.kind === 'new') {
        hint.classList.add('is-new');
        hint.appendChild(el('i', 'fas fa-plus-circle me-1'));
        hint.appendChild(document.createTextNode('Новый статус — появится при переносе'));
        if (res.similar) {
          hint.appendChild(document.createTextNode('. Похожий уже есть: '));
          var take = el('button', 'status-picker-take', '«' + res.similar + '»');
          take.type = 'button';
          take.title = 'Взять существующий статус';
          take.addEventListener('click', function () { choose(res.similar); input.focus(); });
          hint.appendChild(take);
        }
      } else {
        hint.classList.add('is-error');
        hint.appendChild(el('i', 'fas fa-exclamation-circle me-1'));
        hint.appendChild(document.createTextNode(res.error));
      }
    }

    function notify() {
      var res = current();
      input.classList.toggle('is-invalid', res.kind === 'invalid');
      renderHint(res);
      if (typeof opts.onChange === 'function') opts.onChange(res);
      return res;
    }

    function setActive(i) {
      var nodes = list.querySelectorAll('[role="option"]');
      if (active >= 0 && nodes[active]) nodes[active].classList.remove('is-active');
      active = i;
      if (active >= 0 && nodes[active]) {
        nodes[active].classList.add('is-active');
        input.setAttribute('aria-activedescendant', nodes[active].id);
        nodes[active].scrollIntoView({ block: 'nearest' });
      } else {
        input.removeAttribute('aria-activedescendant');
      }
    }

    function render() {
      var res = current();
      var query = viewQuery(typed, input.value);
      var names = suggest(statuses, query, recent);
      items = [];
      list.textContent = '';

      var folders = currentFolders();
      var searching = query !== '';

      function addOption(it) {
        var i = items.length;
        items.push(it);
        var li = el('li', 'status-picker-option' + (it.create ? ' is-create' : ''));
        li.id = listId + '-o' + i;
        li.setAttribute('role', 'option');
        li.setAttribute('data-index', String(i));
        if (it.create) {
          li.appendChild(el('i', 'fas fa-plus me-2'));
          li.appendChild(document.createTextNode('Создать статус '));
          li.appendChild(el('b', null, '«' + it.value + '»'));
        } else {
          li.appendChild(el('span', 'status-picker-name', it.value));
          // При поиске заголовков папок нет — папку подписываем у строки
          var fname = searching ? folderName(it.value, folders) : '';
          if (fname) li.appendChild(el('span', 'status-picker-folder', fname));
          if (counts) {
            var c = el('span', 'status-picker-count', countLabel(counts, it.value));
            c.title = 'Аккаунтов в статусе';
            li.appendChild(c);
          }
          if (it.value === res.value && (res.kind === 'existing' || res.kind === 'case')) li.classList.add('is-selected');
        }
        list.appendChild(li);
      }

      if (res.kind === 'new') addOption({ value: res.value, create: true });
      sections(names, recent, query, folders).forEach(function (sec) {
        if (sec.title && sec.values.length) list.appendChild(el('li', 'status-picker-group', sec.title));
        sec.values.forEach(function (v) { addOption({ value: v, create: false }); });
      });

      if (items.length === 0) {
        list.appendChild(el('li', 'status-picker-empty', res.kind === 'invalid' ? res.error : 'Нет статусов'));
      }
      active = -1;
      // Весь список при открытии — подсветить то, что уже стоит в поле, и
      // докрутить до него: стрелки пойдут от него, Enter его же и оставит
      if (!typed && (res.kind === 'existing' || res.kind === 'case')) {
        for (var k = 0; k < items.length; k++) {
          if (!items[k].create && items[k].value === res.value) { setActive(k); break; }
        }
      }
    }

    function place() {
      // Список фиксирован к окну: в модалке он иначе раздувал бы прокрутку
      // окна или обрезался его краем. Места снизу мало — раскрываемся вверх.
      var r = input.getBoundingClientRect();
      var vh = window.innerHeight || document.documentElement.clientHeight;
      var below = vh - r.bottom - 8;
      var above = r.top - 8;
      var up = below < 200 && above > below;
      var max = Math.max(120, Math.min(300, up ? above : below));
      var vw = window.innerWidth || document.documentElement.clientWidth;
      var width = Math.min(Math.max(r.width, 240), vw - 16);
      list.style.left = Math.round(Math.max(8, Math.min(r.left, vw - width - 8))) + 'px';
      list.style.width = Math.round(width) + 'px';
      list.style.maxHeight = Math.round(max) + 'px';
      if (up) {
        list.style.top = '';
        list.style.bottom = Math.round(vh - r.top + 4) + 'px';
      } else {
        list.style.bottom = '';
        list.style.top = Math.round(r.bottom + 4) + 'px';
      }
    }

    function show() {
      typed = false;
      list.hidden = false; // до render(): докрутить до текущего можно только в видимом списке
      place();
      render();
      open = true;
      input.setAttribute('aria-expanded', 'true');
      window.addEventListener('resize', place);
      document.addEventListener('scroll', place, true);
    }

    function hide() {
      if (!open) return;
      // (список в <body>: прятать обязательно, иначе он переживёт закрытие окна)
      list.hidden = true;
      open = false;
      active = -1;
      input.setAttribute('aria-expanded', 'false');
      input.removeAttribute('aria-activedescendant');
      window.removeEventListener('resize', place);
      document.removeEventListener('scroll', place, true);
    }

    function choose(value) {
      input.value = value;
      hide();
      notify();
    }

    // Курсор в поле — ещё не «покажи список». Окно «Изменить статус» само
    // ставит курсор в поле, чтобы можно было сразу печатать, а раскрытие на
    // любое попадание курсора открывало список вместе с окном и закрывало
    // половину окна (жалоба владельца 07.12.2026). Список — по щелчку, по
    // набору текста и по стрелке вниз. Стережёт tests/status-picker.test.cjs.
    input.addEventListener('click', function () { if (!open) show(); });
    input.addEventListener('input', function () {
      if (!open) show();
      typed = true;
      render();
      place();
      notify();
    });
    input.addEventListener('blur', function () {
      // Чистим лишние пробелы, когда человек ушёл из поля: в поле остаётся
      // ровно то, что уйдёт на сервер.
      var c = clean(input.value);
      if (c !== input.value) { input.value = c; notify(); }
      hide();
    });
    input.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        if (!open) { show(); return; }
        if (items.length === 0) return;
        var d = e.key === 'ArrowDown' ? 1 : -1;
        var next = active + d;
        if (next < 0) next = items.length - 1;
        if (next >= items.length) next = 0;
        setActive(next);
      } else if (e.key === 'Enter') {
        // Enter выбирает подсвеченную строку и НИКОГДА не применяет перенос.
        e.preventDefault();
        if (open && active >= 0 && items[active]) choose(items[active].value);
        else hide();
      } else if (e.key === 'Escape') {
        if (open) {
          // Закрыть список, а не всё окно (Bootstrap закрывает модалку по Esc).
          e.preventDefault();
          e.stopPropagation();
          hide();
        }
      } else if (e.key === 'Tab') {
        hide();
      }
    });

    // mousedown, а не click: иначе blur поля успевает закрыть список раньше.
    list.addEventListener('mousedown', function (e) {
      e.preventDefault();
      var li = e.target.closest ? e.target.closest('[role="option"]') : null;
      if (!li) return;
      var it = items[parseInt(li.getAttribute('data-index'), 10)];
      if (it) choose(it.value);
    });
    list.addEventListener('mousemove', function (e) {
      var li = e.target.closest ? e.target.closest('[role="option"]') : null;
      if (!li) return;
      var i = parseInt(li.getAttribute('data-index'), 10);
      if (i !== active) setActive(i);
    });

    notify();

    var api = {
      /** @return {Object} результат resolve() для того, что сейчас в поле */
      getResolution: current,
      /** Очистить поле (новая проверка). */
      clear: function () { input.value = ''; hide(); notify(); },
      /**
       * Статус применён: запомнить в недавних. Новый (его не было в списке) —
       * сообщить всем полям и спискам страницы: он уже есть в базе, и в другом
       * окне его надо предлагать без перезагрузки.
       */
      applied: function (status) {
        if (statuses.indexOf(status) === -1) learnStatus(status);
        statuses = insertSorted(statuses, status);
        recent = remember(recent, status);
        saveRecent(table, scope, recent);
        notify();
      },
      /** В базе появился статус (создали в другом окне): добавить в список. */
      know: function (status) {
        statuses = insertSorted(statuses, status);
        if (open) { render(); place(); }
      },
      /** Последний применённый статус этого поля ('' — не было). */
      last: function () { return recent.length ? recent[0] : ''; },
      /** Поставить значение (как выбор из списка): подсказка и onChange — как обычно. */
      set: function (value) { choose(clean(value)); },
      focus: function () { input.focus(); },
      /** Свежие числа с сервера (byStatus): обновить счётчики и добрать новые статусы. */
      setCounts: function (byStatus) {
        if (!byStatus || typeof byStatus !== 'object') return;
        counts = byStatus;
        statuses = mergeStatuses(statuses, byStatus);
        renderHint(current()); // число в подсказке «в нём сейчас N» — тоже свежее
        if (open) { render(); place(); }
      }
    };
    attached.push(api);
    return api;
  }

  /** Все поля на странице — чтобы обновление таблицы раздало им свежие числа. */
  var attached = [];

  /**
   * В базе появился новый статус (его только что создали переносом в одном из
   * окон): все поля и обычные выпадающие списки страницы узнают его сразу.
   * Без этого статус, созданный в «Изменить статус», в окне переноса
   * появлялся бы только после обновления чисел или перезагрузки.
   *
   * @param {string} status
   */
  function learnStatus(status) {
    if (!status) return;
    attached.forEach(function (p) { p.know(status); });
    addToSelects(status);
  }

  /**
   * Свежие числа по статусам после обновления таблицы (зовёт dashboard-refresh.js
   * рядом с DashboardStatusFilter.updateCounts — там те же данные).
   *
   * @param {Object<string, number>} byStatus
   */
  function updateCounts(byStatus) {
    attached.forEach(function (p) { p.setCounts(byStatus); });
  }

  /**
   * Добавить только что созданный статус в обычные выпадающие списки страницы
   * (select[data-status-options]; с 07.12.2026 это только «Установить статус»
   * своей карточки — окна смены статуса и переноса перешли на это поле). Без
   * этого новый статус появлялся бы там только после перезагрузки страницы.
   * Служебные пункты ('' и '__new__') остаются на своих местах.
   *
   * @param {string} status
   * @return {number} в сколько списков добавлен
   */
  function addToSelects(status) {
    var added = 0;
    var selects = document.querySelectorAll('select[data-status-options]');
    Array.prototype.forEach.call(selects, function (sel) {
      var exists = Array.prototype.some.call(sel.options, function (o) { return o.value === status; });
      if (exists) return;
      var opt = document.createElement('option');
      opt.value = status;
      opt.textContent = status;
      // Список уже разложен по папкам: пункт внутри <optgroup>, и вставка
      // «перед соседом» уронила бы insertBefore — раскладываем заново
      if (sel.querySelector('optgroup')) {
        sel.appendChild(opt);
        groupSelect(sel, currentFolders());
        added++;
        return;
      }
      var low = status.toLowerCase();
      var before = null;
      for (var i = 0; i < sel.options.length; i++) {
        var o = sel.options[i];
        if (o.value === '') continue;
        if (o.value === '__new__' || o.value.toLowerCase() > low) { before = o; break; }
      }
      sel.insertBefore(opt, before);
      added++;
    });
    return added;
  }

  /** Сравнение статусов без учёта регистра — как в addToSelects(). */
  function byName(a, b) {
    var x = a.toLowerCase();
    var y = b.toLowerCase();
    return x < y ? -1 : (x > y ? 1 : 0);
  }

  /**
   * Разложить один выпадающий список статусов по папкам (<optgroup>).
   * Служебные пункты ('' — «не выбрано», '__new__' — «создать») остаются
   * первым и последним, выбранное значение сохраняется. Внутри групп —
   * по алфавиту. Папок нет и групп не было — список не трогается вовсе
   * (порядок с сервера остаётся побайтово прежним).
   *
   * @param {HTMLSelectElement} sel
   * @param {Array} folders
   * @return {boolean} менялся ли список
   */
  function groupSelect(sel, folders) {
    var hadGroups = !!sel.querySelector('optgroup');
    var value = sel.value;
    var head = [];
    var tail = [];
    var values = [];
    var byValue = {};
    Array.prototype.slice.call(sel.options).forEach(function (o) {
      if (o.value === '') head.push(o);
      else if (o.value === '__new__') tail.push(o);
      else if (!Object.prototype.hasOwnProperty.call(byValue, o.value)) {
        byValue[o.value] = o;
        values.push(o.value);
      }
    });
    if (hadGroups) values.sort(byName);
    var plan = selectPlan(values, folders);
    var flat = plan.length === 0 || (plan.length === 1 && plan[0].label === null);
    if (flat && !hadGroups) return false;
    while (sel.firstChild) sel.removeChild(sel.firstChild);
    head.forEach(function (o) { sel.appendChild(o); });
    plan.forEach(function (g) {
      var parent = sel;
      if (g.label !== null) {
        parent = document.createElement('optgroup');
        parent.label = g.label;
        sel.appendChild(parent);
      }
      g.values.forEach(function (v) { parent.appendChild(byValue[v]); });
    });
    tail.forEach(function (o) { sel.appendChild(o); });
    sel.value = value;
    return true;
  }

  /**
   * Разложить по папкам все выпадающие списки статусов страницы.
   * @param {Array} [folders] по умолчанию — текущие папки
   * @return {number} сколько списков изменилось
   */
  function groupSelects(folders) {
    if (typeof document === 'undefined') return 0;
    var list = Array.isArray(folders) ? folders : currentFolders();
    var changed = 0;
    Array.prototype.forEach.call(document.querySelectorAll('select[data-status-options]'), function (sel) {
      if (groupSelect(sel, list)) changed++;
    });
    return changed;
  }

  var selectsWired = false;

  /**
   * Запуск (dashboard-main.js): разложить обычные выпадающие списки статусов
   * (сейчас — своей карточки) по папкам и следить за правкой папок.
   */
  function initSelects() {
    if (typeof document === 'undefined') return;
    groupSelects();
    var f = foldersApi();
    if (!f || !f.EVENT || selectsWired) return;
    selectsWired = true;
    document.addEventListener(f.EVENT, function (e) {
      groupSelects(e && e.detail && Array.isArray(e.detail.folders) ? e.detail.folders : undefined);
    });
  }

  window.DashboardStatusPicker = {
    attach: attach,
    readData: readData,
    addToSelects: addToSelects,
    groupSelects: groupSelects,
    initSelects: initSelects,
    updateCounts: updateCounts,
    logic: logic
  };
})();
