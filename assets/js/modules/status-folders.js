/**
 * status-folders.js — папки статусов (с 06.12.2026): данные на странице,
 * сохранение на сервер и чистые правила раскладки.
 *
 * Папки общие для всех в панели (решение владельца 06.12.2026) и лежат на
 * сервере (api/routes/status-folders.php, одна строка на таблицу). При
 * загрузке их кладёт в страницу колонка (script#sbFoldersData в
 * templates/partials/dashboard/sidebar.php), отсюда их берут колонка
 * (modules/sidebar.js, modules/sidebar-folders.js), поле выбора статуса
 * (modules/status-picker.js) и своя карточка (modules/custom-cards.js).
 *
 * Как менять: change(fn). fn получает копию текущих папок и возвращает
 * новые (или null — ничего не делать). Правки идут по очереди, каждая — от
 * самых свежих папок, поэтому три быстрых перетаскивания подряд не затирают
 * друг друга. Колонка меняется сразу (событие с pending: true), сервер —
 * следом. Если папки за это время поменяли в другом окне (409), fn
 * применяется ещё раз к свежим папкам: правка — это намерение («положи
 * статус в эту папку»), а не снимок, и чужая правка не теряется.
 *
 * Событие: document → 'dashboard:status-folders-changed'
 *   detail = { version, folders, pending } — pending: true, пока сервер не
 *   ответил (колонка уже показывает новое).
 *
 * Чего здесь осознанно НЕТ:
 *   - разметки и окон: колонку перекладывает sidebar-folders.js;
 *   - проверки имён по существу: последнее слово за сервером
 *     (StatusFolders::normalize), здесь — только чтобы не слать заведомо
 *     отвергнутое.
 *
 * Значок и цвет папки (с 06.12.2026): необязательные icon / color у папки —
 * ключи из StatusFolders::ICONS / COLORS; списки с подписями сервер кладёт в
 * тот же script#sbFoldersData (looks()). Обычная папка — без этих ключей.
 *
 * Наружу: window.DashboardStatusFolders = { get, change, suggest, folderOf,
 *   cardStatuses, looks, logic }.
 * logic.* — чистые функции без DOM и сети, их гоняет tests/status-folders.test.cjs.
 */
(function () {
  'use strict';

  /** Как SidebarModel::SMALL_* на сервере. */
  var SMALL_MAX = 2;
  var SMALL_MIN_ROWS = 2;
  var SMALL_ID = '__small__';
  var SMALL_NAME = 'Мелкие';
  /** Как StatusFolders::NAME_MAX. */
  var NAME_MAX = 40;
  var ID_RE = /^[a-z0-9_-]{1,32}$/;
  /** Вид ключа значка и цвета — как SidebarModel::lookKey(); есть ли он в списке, решает сервер. */
  var LOOK_RE = /^[a-z]{1,16}$/;
  var DEFAULT_ICON = 'folder';
  var EVENT = 'dashboard:status-folders-changed';

  // ── Чистая логика ────────────────────────────────────────────────────────

  function str(v) {
    return v === null || v === undefined ? '' : String(v);
  }

  function lookKey(v) {
    return typeof v === 'string' && LOOK_RE.test(v) ? v : null;
  }

  /**
   * Глубокая копия списка папок; мусор отбрасывается. Значок и цвет (с
   * 06.12.2026) едут вместе с папкой, только правильного вида, и только если
   * есть: у обычной папки этих ключей нет — как в базе (StatusFolders).
   */
  function copy(folders) {
    var out = [];
    (Array.isArray(folders) ? folders : []).forEach(function (f) {
      if (!f || typeof f !== 'object' || typeof f.id !== 'string' || typeof f.name !== 'string') return;
      var c = {
        id: f.id,
        name: f.name,
        statuses: (Array.isArray(f.statuses) ? f.statuses : []).filter(function (s) {
          return typeof s === 'string' || typeof s === 'number';
        }).map(str)
      };
      var icon = lookKey(f.icon);
      var color = lookKey(f.color);
      if (icon && icon !== DEFAULT_ICON) c.icon = icon;
      if (color) c.color = color;
      out.push(c);
    });
    return out;
  }

  /**
   * Раскладка колонки — как SidebarModel::folderLayout() на сервере
   * (случаи общие: tests/fixtures/status_folders_layout.json).
   * @param {Array<{name: string, count: number}>} rows статусы по алфавиту колонки
   * @param {Array} folders
   * @param {string[]} openIds раскрытые папки, SMALL_ID — «Мелкие»
   * @param {boolean} small собирать ли «Мелкие»
   * @return {{folders: Array<{id, name, statuses, rows: string[], count, open, icon, color}>, loose: string[],
   *           small: ({id, name, rows: string[], count, open}|null)}}
   */
  function layout(rows, folders, openIds, small) {
    var open = {};
    (Array.isArray(openIds) ? openIds : []).forEach(function (id) { if (typeof id === 'string') open[id] = true; });
    var owner = {};
    var out = [];
    copy(folders).forEach(function (f) {
      var stored = [];
      f.statuses.forEach(function (st) {
        if (st === '' || Object.prototype.hasOwnProperty.call(owner, st)) return;
        owner[st] = out.length;
        stored.push(st);
      });
      out.push({
        id: f.id, name: f.name, statuses: stored, rows: [], count: 0, open: !!open[f.id],
        icon: f.icon || null, color: f.color || null
      });
    });
    var loose = [];
    var tiny = [];
    var tinySum = 0;
    (Array.isArray(rows) ? rows : []).forEach(function (row) {
      var name = str(row && row.name);
      var n = Math.max(0, Math.floor(Number(row && row.count)) || 0);
      if (Object.prototype.hasOwnProperty.call(owner, name)) {
        var f = out[owner[name]];
        f.rows.push(name);
        f.count += n;
        return;
      }
      if (n <= SMALL_MAX) { tiny.push(name); tinySum += n; }
      loose.push({ name: name, n: n });
    });
    var smallGroup = null;
    if (small && tiny.length >= SMALL_MIN_ROWS) {
      smallGroup = { id: SMALL_ID, name: SMALL_NAME, rows: tiny, count: tinySum, open: !!open[SMALL_ID] };
      loose = loose.filter(function (r) { return r.n > SMALL_MAX; });
    }
    return { folders: out, loose: loose.map(function (r) { return r.name; }), small: smallGroup };
  }

  /** Имя папки — как StatusFolders::cleanName: без управляющих, пробельные подряд — один, без краёв. */
  function cleanName(name) {
    // eslint-disable-next-line no-control-regex
    return str(name).replace(/[\u0000-\u0008\u000B-\u001F\u007F]/g, '').replace(/\s+/g, ' ').trim();
  }

  /**
   * Что не так с именем папки (null — всё хорошо).
   * @param {Array} folders
   * @param {string} name уже cleanName()
   * @param {string} [exceptId] своя папка при переименовании
   */
  function nameProblem(folders, name, exceptId) {
    if (name === '') return 'Пустое имя';
    if (Array.from(name).length > NAME_MAX) return 'Имя длиннее ' + NAME_MAX + ' знаков';
    var key = name.toLowerCase();
    var dup = copy(folders).some(function (f) { return f.id !== exceptId && f.name.toLowerCase() === key; });
    return dup ? 'Папка «' + name + '» уже есть' : null;
  }

  /** id папки со статусом или null. */
  function folderOf(folders, status) {
    var st = str(status);
    var hit = null;
    copy(folders).some(function (f) {
      if (f.statuses.indexOf(st) !== -1) { hit = f.id; return true; }
      return false;
    });
    return hit;
  }

  /** Новый id, которого нет среди папок. */
  function newId(folders, rnd) {
    var taken = {};
    copy(folders).forEach(function (f) { taken[f.id] = true; });
    var random = typeof rnd === 'function' ? rnd : Math.random;
    for (var i = 0; i < 50; i++) {
      var id = 'f' + Math.floor(random() * 1e12).toString(36);
      if (!taken[id] && ID_RE.test(id)) return id;
    }
    var n = 1;
    while (taken['f' + n]) n++;
    return 'f' + n;
  }

  /**
   * Переложить статусы в папку (или вынуть из всех — folderId null).
   * В папку они встают в конец, из остальных папок уходят.
   */
  function moveStatuses(folders, statuses, folderId) {
    var list = (Array.isArray(statuses) ? statuses : [statuses]).map(str).filter(function (s) { return s !== ''; });
    var set = {};
    list.forEach(function (s) { set[s] = true; });
    var out = copy(folders).map(function (f) {
      f.statuses = f.statuses.filter(function (s) { return !set[s]; });
      return f;
    });
    if (folderId !== null && folderId !== undefined) {
      out.forEach(function (f) {
        if (f.id !== folderId) return;
        list.forEach(function (s) { if (f.statuses.indexOf(s) === -1) f.statuses.push(s); });
      });
    }
    return out;
  }

  /** Новая папка в конце (со статусами — они уходят из других папок). */
  function addFolder(folders, name, statuses, id) {
    var out = copy(folders);
    var taken = out.some(function (f) { return f.id === id; });
    var fid = id && ID_RE.test(id) && !taken ? id : newId(out);
    out.push({ id: fid, name: cleanName(name), statuses: [] });
    return { folders: moveStatuses(out, statuses || [], fid), id: fid };
  }

  function renameFolder(folders, id, name) {
    return copy(folders).map(function (f) {
      if (f.id === id) f.name = cleanName(name);
      return f;
    });
  }

  /**
   * Задать папке значок и/или цвет. Не названное в look не меняется;
   * значок «папка» и пустой цвет снимают оформление (ключ пропадает).
   * @param {Array} folders
   * @param {string} id
   * @param {{icon?: (string|null), color?: (string|null)}} look
   */
  function setLook(folders, id, look) {
    var l = look && typeof look === 'object' ? look : {};
    return copy(folders).map(function (f) {
      if (f.id !== id) return f;
      if (Object.prototype.hasOwnProperty.call(l, 'icon')) {
        var icon = lookKey(l.icon);
        if (icon && icon !== DEFAULT_ICON) f.icon = icon; else delete f.icon;
      }
      if (Object.prototype.hasOwnProperty.call(l, 'color')) {
        var color = lookKey(l.color);
        if (color) f.color = color; else delete f.color;
      }
      return f;
    });
  }

  /**
   * Списки значков и цветов из данных страницы (sidebar.php кладёт их парами
   * [ключ, подпись] из StatusFolders::ICONS / COLORS). Кривые пары пропускаются.
   * @param {*} data
   * @return {{icons: Array<{key: string, label: string}>, colors: Array<{key: string, label: string}>}}
   */
  function looksFrom(data) {
    function pairs(list) {
      return (Array.isArray(list) ? list : []).filter(function (p) {
        return Array.isArray(p) && lookKey(p[0]) && typeof p[1] === 'string' && p[1] !== '';
      }).map(function (p) { return { key: p[0], label: p[1] }; });
    }
    var d = data && typeof data === 'object' ? data : {};
    return { icons: pairs(d.icons), colors: pairs(d.colors) };
  }

  function inList(key, list) {
    return !!key && list.some(function (x) { return x.key === key; });
  }

  /**
   * Адрес рисунка значка для <use href> — как StatusFolders::iconHref(): обычная
   * папка и незнакомый значок — прежний знак колонки.
   */
  function iconHref(icon, looks) {
    var icons = looks && Array.isArray(looks.icons) ? looks.icons : [];
    return icon && icon !== DEFAULT_ICON && inList(icon, icons) ? '#sb-fi-' + icon : '#sb-i-folder';
  }

  /** Цвет папки, если он есть в списке страницы, иначе null. */
  function colorOf(color, looks) {
    var colors = looks && Array.isArray(looks.colors) ? looks.colors : [];
    return inList(color, colors) ? color : null;
  }

  /** Удалить папку: её статусы возвращаются в общий список. */
  function removeFolder(folders, id) {
    return copy(folders).filter(function (f) { return f.id !== id; });
  }

  /** Сдвинуть папку на delta мест (−1 — выше, +1 — ниже), за края не уходит. */
  function moveFolder(folders, id, delta) {
    var out = copy(folders);
    var i = -1;
    out.forEach(function (f, k) { if (f.id === id) i = k; });
    var j = i + (delta < 0 ? -1 : 1);
    if (i === -1 || j < 0 || j >= out.length) return out;
    var t = out[i]; out[i] = out[j]; out[j] = t;
    return out;
  }

  /**
   * Принять выбранные группы из «Предложить раскладку».
   * Группа с folder_id (или с именем существующей папки) — статусы
   * дописываются в неё; остальные — новые папки в конце, в порядке групп.
   * @param {Array} folders
   * @param {Array<{name: string, statuses: string[], folder_id?: string|null}>} groups
   * @param {function} [rnd] для тестов
   */
  function applySuggestion(folders, groups, rnd) {
    var out = copy(folders);
    (Array.isArray(groups) ? groups : []).forEach(function (g) {
      if (!g || !Array.isArray(g.statuses) || !g.statuses.length) return;
      var name = cleanName(g.name);
      var target = null;
      out.forEach(function (f) {
        if ((g.folder_id && f.id === g.folder_id) || (!target && name !== '' && f.name.toLowerCase() === name.toLowerCase())) target = f.id;
      });
      if (target) {
        out = moveStatuses(out, g.statuses, target);
        return;
      }
      if (name === '' || nameProblem(out, name)) return;
      var id = newId(out, rnd);
      out = addFolder(out, name, g.statuses, id).folders;
    });
    return out;
  }

  /**
   * Группы для выбора статуса (status-picker.js, <select>): папки по порядку
   * владельца со своими статусами из списка, затем остальные (name: null).
   * Порядок статусов внутри группы — как в списке на входе. Пустые группы
   * не возвращаются.
   * @param {string[]} statuses
   * @param {Array} folders
   * @return {Array<{name: (string|null), id: (string|null), statuses: string[]}>}
   */
  function pickerGroups(statuses, folders) {
    var list = (Array.isArray(statuses) ? statuses : []).map(str);
    var owner = {};
    var groups = copy(folders).map(function (f, i) {
      f.statuses.forEach(function (s) { if (!Object.prototype.hasOwnProperty.call(owner, s)) owner[s] = i; });
      return { name: f.name, id: f.id, statuses: [] };
    });
    var rest = { name: null, id: null, statuses: [] };
    list.forEach(function (s) {
      if (Object.prototype.hasOwnProperty.call(owner, s)) groups[owner[s]].statuses.push(s);
      else rest.statuses.push(s);
    });
    return groups.concat([rest]).filter(function (g) { return g.statuses.length > 0; });
  }

  /**
   * Статусы своей карточки (custom-cards.js), привязанной к папке.
   * Карточка хранит filters.status_folder = {id, name} и снимок статусов
   * папки в filters.status на момент создания. Если папка есть и не пуста —
   * берутся её ТЕКУЩИЕ статусы: положили статус в папку — он попал в
   * карточку сам. Папку удалили или опустошили — снимок: пустой список у
   * фильтра значит «статус не важен», и карточка вдруг считала бы всю
   * таблицу.
   * @param {Object} filters фильтры карточки
   * @param {Array} folders
   * @return {string[]}
   */
  function cardStatuses(filters, folders) {
    var f = filters && typeof filters === 'object' ? filters : {};
    var snap = Array.isArray(f.status) ? f.status.map(str).filter(Boolean)
      : (typeof f.status === 'string' && f.status !== '' ? [f.status] : []);
    var link = f.status_folder && typeof f.status_folder === 'object' ? str(f.status_folder.id) : '';
    if (!link) return snap;
    var hit = null;
    copy(folders).some(function (x) { if (x.id === link) { hit = x; return true; } return false; });
    return hit && hit.statuses.length ? hit.statuses : snap;
  }

  /**
   * Какая папка отмечена галочками ровно целиком (окно своей карточки).
   * @param {string[]} checked отмеченные статусы
   * @param {Array} folders
   * @param {string[]} [available] какие статусы вообще есть в списке галочек:
   *   статус папки без аккаунтов там не показан и отмечен быть не может
   * @return {(string|null)} id папки или null
   */
  function folderMatching(checked, folders, available) {
    var set = {};
    var n = 0;
    (Array.isArray(checked) ? checked : []).forEach(function (s) {
      s = str(s);
      if (s && !set[s]) { set[s] = true; n++; }
    });
    if (n === 0) return null;
    var avail = null;
    if (Array.isArray(available)) {
      avail = {};
      available.forEach(function (s) { avail[str(s)] = true; });
    }
    var hit = null;
    copy(folders).some(function (f) {
      var own = avail ? f.statuses.filter(function (s) { return avail[s]; }) : f.statuses;
      if (own.length !== n) return false;
      if (own.every(function (s) { return set[s]; })) { hit = f.id; return true; }
      return false;
    });
    return hit;
  }

  /** Раскрытые папки из значения cookie («id1,id2»): только годные id. */
  function openIdsFromCookie(value) {
    return str(value).split(',').filter(function (id) { return ID_RE.test(id); });
  }

  // ── Данные на странице ───────────────────────────────────────────────────

  var state = null;     // { version, folders } — подтверждённое сервером
  var looksCache = null;
  var queue = Promise.resolve();

  function pageData() {
    var el = typeof document !== 'undefined' ? document.getElementById('sbFoldersData') : null;
    if (!el) return null;
    try {
      return JSON.parse(el.textContent || '{}');
    } catch (e) {
      return null;
    }
  }

  function readInitial() {
    var data = pageData();
    if (!data) return { version: 0, folders: [] };
    return { version: Math.max(0, Math.floor(Number(data.version)) || 0), folders: copy(data.folders) };
  }

  /** Значки и цвета, из которых можно выбирать (см. looksFrom). */
  function looks() {
    if (!looksCache) looksCache = looksFrom(pageData());
    return looksCache;
  }

  /** Текущие папки (копия). */
  function get() {
    if (!state) state = readInitial();
    return { version: state.version, folders: copy(state.folders) };
  }

  function emit(folders, version, pending) {
    if (typeof document === 'undefined' || typeof CustomEvent !== 'function') return;
    document.dispatchEvent(new CustomEvent(EVENT, {
      detail: { version: version, folders: copy(folders), pending: !!pending }
    }));
  }

  /** Адрес API с таблицей: ?table= обязателен, иначе сервер возьмёт accounts. */
  function apiUrl(path) {
    var url = '/api' + path;
    if (typeof window.getTableAwareUrl === 'function') return window.getTableAwareUrl(url);
    var cfg = window.DashboardConfig || {};
    var sb = document.getElementById('macSidebar');
    var table = cfg.currentTable || (sb && sb.getAttribute('data-table')) || '';
    return table ? url + '?table=' + encodeURIComponent(table) : url;
  }

  function csrf() {
    var cfg = window.DashboardConfig || {};
    if (cfg.csrfToken) return cfg.csrfToken;
    var meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') : '';
  }

  /** Ответ сервера → объект; сбой сети и не-JSON — понятной ошибкой. */
  function request(path, body) {
    return fetch(apiUrl(path), {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      body: JSON.stringify(Object.assign({ csrf: csrf() }, body))
    }).then(function (res) {
      return res.json().catch(function () { return null; }).then(function (json) {
        return { status: res.status, json: json };
      });
    }, function () {
      throw new Error('Нет связи с сервером — папки не сохранены.');
    });
  }

  function failure(r) {
    if (r.status === 401) return new Error('Сессия закончилась — войдите в панель заново.');
    var msg = r.json && r.json.error ? String(r.json.error) : 'Сервер не ответил (код ' + r.status + ').';
    return new Error(msg);
  }

  /**
   * Изменить папки. См. шапку файла.
   * @param {function(Array): (Array|null)} fn копия папок → новые папки
   * @return {Promise<{version: number, folders: Array}|null>} null — fn ничего не поменял
   */
  function change(fn) {
    var run = function () {
      var cur = get();
      var next = fn(copy(cur.folders));
      if (!next) return null;
      next = copy(next);
      emit(next, cur.version, true);
      return send(cur.version, next, fn, 1);
    };
    var p = queue.then(run, run);
    queue = p.catch(function () { /* очередь не останавливается на ошибке */ });
    return p;
  }

  function send(version, folders, fn, retries) {
    return request('/status-folders', { version: version, folders: folders }).then(function (r) {
      if (r.status === 200 && r.json && r.json.success) {
        state = { version: Math.floor(Number(r.json.version)) || 0, folders: copy(r.json.folders) };
        emit(state.folders, state.version, false);
        return get();
      }
      if (r.status === 409 && r.json && r.json.code === 'version_conflict') {
        state = { version: Math.floor(Number(r.json.version)) || 0, folders: copy(r.json.folders) };
        var again = retries > 0 ? fn(copy(state.folders)) : null;
        if (!again) {
          emit(state.folders, state.version, false);
          var err = new Error('Папки только что изменили в другом окне — показаны свежие. Повторите действие.');
          err.conflict = true;
          throw err;
        }
        again = copy(again);
        emit(again, state.version, true);
        return send(state.version, again, fn, retries - 1);
      }
      throw failure(r);
    }).catch(function (e) {
      // Колонка уже показала правку — вернуть то, что на самом деле на сервере
      if (!e.conflict) emit(get().folders, get().version, false);
      throw e;
    });
  }

  /**
   * Предложение раскладки с сервера (ничего не пишет).
   * @param {string[]} statuses все статусы колонки
   * @return {Promise<Array<{name, key, statuses, folder_id}>>}
   */
  function suggest(statuses) {
    return request('/status-folders/suggest', { statuses: statuses }).then(function (r) {
      if (r.status === 200 && r.json && r.json.success && Array.isArray(r.json.groups)) return r.json.groups;
      throw failure(r);
    });
  }

  window.DashboardStatusFolders = {
    get: get,
    change: change,
    suggest: suggest,
    folderOf: function (status) { return folderOf(get().folders, status); },
    /** Статусы своей карточки с учётом её папки (см. logic.cardStatuses). */
    cardStatuses: function (filters) { return cardStatuses(filters, get().folders); },
    /** Значки и цвета папок со страницы: {icons, colors} — [{key, label}]. */
    looks: looks,
    EVENT: EVENT,
    SMALL_ID: SMALL_ID,
    logic: {
      layout: layout,
      cleanName: cleanName,
      nameProblem: nameProblem,
      folderOf: folderOf,
      newId: newId,
      moveStatuses: moveStatuses,
      addFolder: addFolder,
      renameFolder: renameFolder,
      removeFolder: removeFolder,
      moveFolder: moveFolder,
      setLook: setLook,
      looksFrom: looksFrom,
      iconHref: iconHref,
      colorOf: colorOf,
      applySuggestion: applySuggestion,
      pickerGroups: pickerGroups,
      cardStatuses: cardStatuses,
      folderMatching: folderMatching,
      openIdsFromCookie: openIdsFromCookie,
      SMALL_MAX: SMALL_MAX,
      SMALL_ID: SMALL_ID,
      SMALL_NAME: SMALL_NAME,
      NAME_MAX: NAME_MAX
    }
  };
})();
