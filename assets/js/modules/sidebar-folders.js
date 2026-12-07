/**
 * sidebar-folders.js — правка папок статусов в левой колонке (с 06.12.2026).
 *
 * Что делает:
 *   - меню: правый щелчок, долгое нажатие пальцем, клавиша меню или
 *     Shift+F10 на строке папки или статуса, кнопка «Папки» у заголовка
 *     «Статусы». Новая папка, переименовать, выше/ниже, удалить (статусы
 *     возвращаются в общий список), переложить статус в папку, вынуть из
 *     папки, «Мелкие» вкл/выкл, свернуть все;
 *   - перетаскивание мышью: статус на папку — в неё, на заголовок «Статусы»
 *     или в общий список — вынуть из папки;
 *   - окно «Значок и цвет» (с 06.12.2026): значок и цвет папки, чтобы её
 *     было легче узнать глазами; выбор — радиокнопки, папка в окне
 *     показана так, как встанет в колонку;
 *   - окно «Предложить раскладку»: сервер группирует статусы по началу имени
 *     (StatusFolders::suggest), владелец снимает лишние галочки, правит
 *     имена и сохраняет;
 *   - перекладка строк после любой правки (своей, из другого окна после
 *     409): те же узлы строк переезжают в папки, поэтому числа, закреплённые
 *     и подсветка продолжают работать. Раскладку считает
 *     DashboardStatusFolders.logic.layout — то же правило, что у сервера.
 *
 * Данные и сохранение — DashboardStatusFolders (status-folders.js),
 * раскрытие, поиск, суммы и подсветку ведёт DashboardSidebar (sidebar.js),
 * он же и запускает этот модуль.
 *
 * Чего здесь осознанно НЕТ:
 *   - innerHTML: имена статусов и папок пришли из базы — только textContent;
 *   - перетаскивания пальцем и перетаскивания самих папок: на телефоне —
 *     меню по долгому нажатию, порядок папок — «Выше / Ниже»;
 *   - системных confirm/prompt — только DashboardDialogs.
 */
(function () {
  'use strict';

  var root = null;
  var menuEl = null;
  var menuReturn = null;
  var openNext = [];       // папки, которые раскрыть после ближайшей перекладки
  var dragged = null;      // статус, который тащат
  var dropEl = null;
  var suppressClick = false;
  var lookOpen = false;
  var SVG_NS = 'http://www.w3.org/2000/svg';
  /** Сколько держится класс «вспышки» значка (анимация в core-mac.css — 0,38 с). */
  var POP_MS = 450;

  function folders() { return window.DashboardStatusFolders || null; }
  function logic() { var f = folders(); return f ? f.logic : null; }
  function sidebar() { return window.DashboardSidebar || null; }
  function dialogs() { return window.DashboardDialogs || null; }
  function list() { return document.getElementById('sbStatuses'); }

  function node(tag, className, text) {
    var el = document.createElement(tag);
    if (className) el.className = className;
    if (text !== undefined && text !== null) el.textContent = String(text);
    return el;
  }

  /**
   * Значок для меню и окна: <svg class="sb-i …"><use href="…"></svg>.
   * @param {string} href адрес рисунка (#sb-fi-… / #sb-i-folder)
   * @param {(string|null)} color ключ цвета — метка data-fcolor для core-mac.css
   * @param {string} [cls]
   */
  function svgIcon(href, color, cls) {
    var svg = document.createElementNS(SVG_NS, 'svg');
    svg.setAttribute('class', 'sb-i' + (cls ? ' ' + cls : ''));
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    if (color) svg.setAttribute('data-fcolor', color);
    var use = document.createElementNS(SVG_NS, 'use');
    use.setAttribute('href', href);
    svg.appendChild(use);
    return svg;
  }

  function formatCount(n) {
    var sb = sidebar();
    return sb && sb.logic ? sb.logic.formatCount(n) : String(n);
  }

  /** «1 статус / 2 статуса / 5 статусов». */
  function statusesWord(n) {
    var m10 = n % 10;
    var m100 = n % 100;
    var w = (m10 === 1 && m100 !== 11) ? 'статус'
      : (m10 >= 2 && m10 <= 4 && (m100 < 12 || m100 > 14)) ? 'статуса' : 'статусов';
    return formatCount(n) + ' ' + w;
  }

  /** Как сравнивает сервер (StatusFolders::compareNames): без регистра, при равенстве — с ним. */
  function compareNames(a, b) {
    var la = a.toLowerCase();
    var lb = b.toLowerCase();
    if (la !== lb) return la < lb ? -1 : 1;
    return a < b ? -1 : (a > b ? 1 : 0);
  }

  function countOf(row) {
    var c = row.querySelector('.sb-count');
    return c ? (parseInt(c.textContent.replace(/\D/g, ''), 10) || 0) : 0;
  }

  function smallOn() {
    return !/(?:^|;\s*)sbSmall=0(?:;|$)/.test(document.cookie);
  }

  function setSmall(on) {
    document.cookie = 'sbSmall=' + (on ? '1' : '0') + '; path=/; max-age=31536000; SameSite=Lax' +
      (window.location.protocol === 'https:' ? '; Secure' : '');
  }

  /**
   * Перерисовать колонку с движением строк (sidebar-motion.js); нет модуля —
   * просто перерисовать. Вложенный renderPinned() из sidebar.js движение
   * не дублирует: его считает внешний вызов.
   * @param {function(): *} fn
   */
  function withMotion(fn) {
    var m = window.DashboardSidebarMotion;
    var root = document.getElementById('macSidebar');
    return m && typeof m.around === 'function' && root ? m.around(root, fn) : fn();
  }

  function folderLis() {
    var ul = list();
    return ul ? Array.prototype.slice.call(ul.querySelectorAll('.sb-folder')) : [];
  }

  function isOpenLi(li) {
    var b = li.querySelector('.sb-fold');
    return !!b && b.getAttribute('aria-expanded') === 'true';
  }

  /** Все статусы колонки (без «Без статуса»). */
  function allStatuses() {
    var ul = list();
    if (!ul) return [];
    return Array.prototype.map.call(ul.querySelectorAll('.sb-row'), function (r) {
      return r.getAttribute('data-status') || '';
    }).filter(function (s) { return s !== ''; });
  }

  // ── Перекладка строк по папкам ─────────────────────────────────────────

  function makeFolder() {
    var tpl = document.getElementById('sbFolderTpl');
    var li = tpl && tpl.content ? tpl.content.firstElementChild : null;
    return li ? li.cloneNode(true) : null;
  }

  /**
   * Привести строку папки к раскладке и сложить в неё строки статусов.
   * @param {Element} li
   * @param {{id: string, name: string, count: number, rows: string[], open: boolean,
   *          icon: (string|null), color: (string|null)}} f
   * @param {Object<string, Element>} rowByName
   */
  function fillFolder(li, f, rowByName) {
    var L = logic();
    var small = f.id === L.SMALL_ID;
    var btn = li.querySelector('.sb-fold');
    var body = li.querySelector('.sb-fold-body');
    var looks = folders().looks();
    // Та же папка, что была (а не новая из заготовки) — тогда смена значка
    // или цвета заметна глазу «вспышкой» значка
    var same = li.getAttribute('data-folder') === f.id;
    var color = small ? null : L.colorOf(f.color, looks);
    var href = small ? '#sb-i-small' : L.iconHref(f.icon, looks);
    var icon = btn.querySelector('.sb-fold-i');
    var use = icon ? icon.querySelector('use') : null;
    var restyled = same && ((li.getAttribute('data-fcolor') || null) !== color || (use && use.getAttribute('href') !== href));
    li.setAttribute('data-folder', f.id);
    if (color) li.setAttribute('data-fcolor', color); else li.removeAttribute('data-fcolor');
    if (use) use.setAttribute('href', href);
    if (restyled && icon) {
      icon.classList.remove('is-restyled');
      void icon.getBoundingClientRect(); // перезапуск анимации при быстрой повторной смене
      icon.classList.add('is-restyled');
      setTimeout(function () { icon.classList.remove('is-restyled'); }, POP_MS);
    }
    li.classList.toggle('sb-folder--small', small);
    btn.setAttribute('data-folder', f.id);
    btn.setAttribute('aria-controls', 'sbFold-' + f.id);
    btn.setAttribute('aria-expanded', f.open ? 'true' : 'false');
    btn.title = small ? 'Статусы, где 1–2 аккаунта' : f.name;
    var name = btn.querySelector('.sb-name');
    if (name && name.textContent !== f.name) name.textContent = f.name;
    var count = btn.querySelector('.sb-fold-count');
    if (count) count.textContent = formatCount(f.count);
    body.id = 'sbFold-' + f.id;
    body.setAttribute('aria-label', f.name);
    body.hidden = !f.open;
    while (body.firstChild) body.removeChild(body.firstChild);
    f.rows.forEach(function (n) { if (rowByName[n]) body.appendChild(rowByName[n]); });
    if (!f.rows.length) body.appendChild(node('li', 'sb-fold-empty', 'Пусто'));
    return li;
  }

  /**
   * Переложить строки колонки по папкам. Узлы строк те же — переезжают, а
   * движение (sidebar-motion.js) доигрывает их путь со старого места.
   * @param {Array} folderList папки
   */
  function relayout(folderList) {
    withMotion(function () { relayoutNow(folderList); });
  }

  function relayoutNow(folderList) {
    var ul = list();
    var L = logic();
    if (!ul || !L) return;
    var focused = document.activeElement;
    var rowByName = {};
    Array.prototype.forEach.call(ul.querySelectorAll('.sb-row'), function (r) {
      if (!r.classList.contains('sb-row--empty')) rowByName[r.getAttribute('data-status') || ''] = r;
    });
    var names = Object.keys(rowByName).sort(compareNames);
    var open = folderLis().filter(isOpenLi).map(function (li) { return li.getAttribute('data-folder'); }).concat(openNext);
    openNext = [];
    var lay = L.layout(names.map(function (n) { return { name: n, count: countOf(rowByName[n]) }; }), folderList, open, smallOn());

    var existing = {};
    folderLis().forEach(function (li) { existing[li.getAttribute('data-folder')] = li; });
    var frag = document.createDocumentFragment();
    function placeFolder(f) {
      var li = existing[f.id] || makeFolder();
      delete existing[f.id];
      if (li) frag.appendChild(fillFolder(li, f, rowByName));
    }
    lay.folders.forEach(placeFolder);
    lay.loose.forEach(function (n) { frag.appendChild(rowByName[n]); });
    if (lay.small) placeFolder(lay.small);
    var empty = ul.querySelector('.sb-row--empty');
    if (empty) frag.appendChild(empty);
    Object.keys(existing).forEach(function (id) {
      if (existing[id].parentNode) existing[id].parentNode.removeChild(existing[id]);
    });
    ul.appendChild(frag);

    var sb = sidebar();
    if (sb && typeof sb.refresh === 'function') sb.refresh();
    // Перенос узла снимает с него фокус — возвращаем, чтобы стрелки и меню работали дальше
    if (focused && focused !== document.activeElement && document.contains(focused) && typeof focused.focus === 'function') {
      focused.focus({ preventScroll: true });
    }
  }

  // ── Действия ───────────────────────────────────────────────────────────

  function showError(err) {
    var d = dialogs();
    var msg = err && err.message ? err.message : 'Не удалось сохранить папки.';
    if (d) d.alert({ title: err && err.conflict ? 'Папки изменились' : 'Папки не сохранены', message: msg });
  }

  /**
   * Изменить папки и сохранить. Ошибка — окном; колонка уже вернулась к
   * тому, что на сервере (status-folders.js).
   * @param {function(Array): (Array|null)} fn
   * @param {string} [openId] раскрыть эту папку после перекладки
   */
  function run(fn, openId) {
    var api = folders();
    if (!api) return Promise.resolve(null);
    if (openId) openNext.push(openId);
    return api.change(fn).catch(showError);
  }

  /**
   * Спросить имя папки, пока оно не станет годным (или отмена).
   * @return {Promise<string|null>}
   */
  function askName(title, value, exceptId, confirmText) {
    var d = dialogs();
    var L = logic();
    if (!d || !L) return Promise.resolve(null);
    return d.prompt({
      title: title,
      label: 'Имя папки',
      value: value || '',
      placeholder: 'Например, Фермы',
      maxLength: L.NAME_MAX,
      confirmText: confirmText || 'Сохранить'
    }).then(function (raw) {
      if (raw === null || raw === undefined) return null;
      var name = L.cleanName(raw);
      var problem = L.nameProblem(folders().get().folders, name, exceptId);
      if (!problem) return name;
      return d.alert({ title: 'Так назвать нельзя', message: problem }).then(function () {
        return askName(title, name, exceptId, confirmText);
      });
    });
  }

  function newFolder(statuses) {
    var L = logic();
    return askName(statuses && statuses.length ? 'Новая папка с «' + statuses[0] + '»' : 'Новая папка', '', null, 'Создать').then(function (name) {
      if (!name) return null;
      var id = L.newId(folders().get().folders);
      return run(function (f) { return L.addFolder(f, name, statuses || [], id).folders; }, id);
    });
  }

  function folderById(id) {
    var hit = null;
    folders().get().folders.forEach(function (f) { if (f.id === id) hit = f; });
    return hit;
  }

  function renameFolder(id) {
    var f = folderById(id);
    if (!f) return;
    askName('Переименовать папку', f.name, id).then(function (name) {
      if (!name || name === f.name) return;
      run(function (list2) { return logic().renameFolder(list2, id, name); });
    });
  }

  function removeFolder(id) {
    var f = folderById(id);
    var d = dialogs();
    if (!f || !d) return;
    d.confirm({
      title: 'Удалить папку «' + f.name + '»?',
      message: 'Статусы из неё вернутся в общий список. Аккаунты и их статусы не меняются.',
      confirmText: 'Удалить папку',
      danger: true
    }).then(function (yes) {
      if (yes) run(function (list2) { return logic().removeFolder(list2, id); });
    });
  }

  function moveStatus(status, folderId) {
    return run(function (f) { return logic().moveStatuses(f, [status], folderId); }, folderId || undefined);
  }

  function setAllOpen(open) {
    var sb = sidebar();
    if (!sb || typeof sb.setFolderOpen !== 'function') return;
    // Одно движение на все папки сразу, а не по одному на каждую
    withMotion(function () {
      folderLis().forEach(function (li) { sb.setFolderOpen(li.getAttribute('data-folder'), open); });
    });
  }

  // ── Меню ───────────────────────────────────────────────────────────────

  function closeMenu(restoreFocus) {
    if (!menuEl) return;
    var back = menuReturn;
    if (menuEl.parentNode) menuEl.parentNode.removeChild(menuEl);
    menuEl = null;
    menuReturn = null;
    var btn = document.getElementById('sbFoldersBtn');
    if (btn) btn.setAttribute('aria-expanded', 'false');
    document.removeEventListener('pointerdown', onOutside, true);
    window.removeEventListener('resize', onWindowChange);
    window.removeEventListener('blur', onWindowChange);
    if (restoreFocus && back && document.contains(back)) back.focus({ preventScroll: true });
  }

  function onOutside(e) {
    if (menuEl && !menuEl.contains(e.target)) closeMenu(false);
  }

  function onWindowChange() { closeMenu(false); }

  function menuButtons() {
    return menuEl ? Array.prototype.filter.call(menuEl.querySelectorAll('[role^="menuitem"]'), function (b) { return !b.disabled; }) : [];
  }

  function onMenuKey(e) {
    var items = menuButtons();
    var i = items.indexOf(document.activeElement);
    if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); closeMenu(true); return; }
    if (e.key === 'Tab') { e.preventDefault(); closeMenu(true); return; }
    var next = null;
    if (e.key === 'ArrowDown') next = items[(i + 1) % items.length];
    else if (e.key === 'ArrowUp') next = items[(i - 1 + items.length) % items.length];
    else if (e.key === 'Home') next = items[0];
    else if (e.key === 'End') next = items[items.length - 1];
    if (next) { e.preventDefault(); next.focus(); }
  }

  /**
   * Наполнить меню пунктами.
   * @param {Array<{label?: string, run?: function, sub?: function, disabled?: boolean,
   *         danger?: boolean, checked?: boolean, sep?: boolean,
   *         icon?: {href: string, color: (string|null)}}>} items
   */
  function fillMenu(items) {
    while (menuEl.firstChild) menuEl.removeChild(menuEl.firstChild);
    items.forEach(function (it) {
      if (it.sep) { menuEl.appendChild(node('div', 'sb-menu-sep')).setAttribute('role', 'separator'); return; }
      var b = node('button', 'sb-menu-item' + (it.danger ? ' is-danger' : '') + (it.note ? ' is-note' : ''));
      b.type = 'button';
      b.tabIndex = -1;
      if (typeof it.checked === 'boolean') {
        b.setAttribute('role', 'menuitemcheckbox');
        b.setAttribute('aria-checked', it.checked ? 'true' : 'false');
        b.appendChild(node('span', 'sb-menu-check')).setAttribute('aria-hidden', 'true');
      } else {
        b.setAttribute('role', 'menuitem');
      }
      if (it.icon) b.appendChild(svgIcon(it.icon.href, it.icon.color, 'sb-menu-i'));
      b.appendChild(node('span', 'sb-menu-label', it.label));
      if (it.sub) b.setAttribute('aria-haspopup', 'menu');
      if (it.disabled) b.disabled = true;
      b.addEventListener('click', function (e) {
        e.stopPropagation();
        if (it.sub) {
          fillMenu(it.sub());
          var first = menuButtons()[0];
          if (first) first.focus();
          return;
        }
        closeMenu(true);
        if (it.run) it.run();
      });
      menuEl.appendChild(b);
    });
  }

  /**
   * Открыть меню.
   * @param {Array} items
   * @param {{x: number, y: number}|Element} at точка щелчка или элемент (меню под ним)
   * @param {Element} returnTo куда вернуть фокус после Esc
   * @param {string} label подпись меню для читалки
   */
  function openMenu(items, at, returnTo, label) {
    closeMenu(false);
    if (!items || !items.length) return;
    menuEl = node('div', 'sb-menu');
    menuEl.setAttribute('role', 'menu');
    menuEl.setAttribute('aria-label', label || 'Папки');
    menuEl.addEventListener('keydown', onMenuKey);
    menuEl.addEventListener('contextmenu', function (e) { e.preventDefault(); });
    menuReturn = returnTo || null;
    fillMenu(items);
    document.body.appendChild(menuEl);
    var w = menuEl.offsetWidth;
    var h = menuEl.offsetHeight;
    var x;
    var y;
    if (at && typeof at.getBoundingClientRect === 'function') {
      var r = at.getBoundingClientRect();
      x = r.left;
      y = r.bottom + 4;
      if (y + h > window.innerHeight - 8) y = r.top - h - 4;
    } else {
      x = at ? at.x : 8;
      y = at ? at.y : 8;
      if (y + h > window.innerHeight - 8) y = y - h;
    }
    x = Math.max(8, Math.min(x, window.innerWidth - w - 8));
    y = Math.max(8, Math.min(y, window.innerHeight - h - 8));
    menuEl.style.left = Math.round(x) + 'px';
    menuEl.style.top = Math.round(y) + 'px';
    document.addEventListener('pointerdown', onOutside, true);
    window.addEventListener('resize', onWindowChange);
    window.addEventListener('blur', onWindowChange);
    var first = menuButtons()[0];
    if (first) first.focus({ preventScroll: true });
  }

  /** Пункты «куда переложить статус». */
  function moveChoices(status, back) {
    var cur = folders().folderOf(status);
    var L = logic();
    var looks = folders().looks();
    var items = folders().get().folders.filter(function (f) { return f.id !== cur; }).map(function (f) {
      return {
        label: f.name,
        icon: { href: L.iconHref(f.icon, looks), color: L.colorOf(f.color, looks) },
        run: function () { moveStatus(status, f.id); }
      };
    });
    if (items.length) items.push({ sep: true });
    items.push({ label: 'Новая папка…', run: function () { newFolder([status]); } });
    items.push({ label: '← Назад', sub: back });
    return items;
  }

  function generalItems() {
    var items = [
      { label: 'Новая папка…', run: function () { newFolder([]); } },
      { label: 'Предложить раскладку…', run: openSuggest },
      { sep: true },
      { label: 'Собирать статусы с 1–2 аккаунтами в «Мелкие»', checked: smallOn(), run: function () {
        setSmall(!smallOn());
        relayout(folders().get().folders);
      } }
    ];
    if (folderLis().length) {
      items.push({ sep: true });
      items.push({ label: 'Свернуть все папки', run: function () { setAllOpen(false); } });
      items.push({ label: 'Раскрыть все папки', run: function () { setAllOpen(true); } });
    }
    return items;
  }

  /**
   * «Добавить к выбранным / Убрать из выбранных» (с 07.12.2026) — то же, что
   * кружок слева от названия. В меню — ради телефона: папку целиком пальцем
   * иначе к выбору не добавить (Cmd/Ctrl-щелчка там нет). Только на главной.
   * @param {string[]} target статусы
   * @return {Array} пункт и разделитель или пусто
   */
  function pickItems(target) {
    var sb = sidebar();
    if (!sb || typeof sb.pick !== 'function' || !sb.isHome() || !target.length) return [];
    var on = sb.isPicked(target);
    return [
      { label: on ? 'Убрать из выбранных' : 'Добавить к выбранным', run: function () { sb.pick(target); } },
      { sep: true }
    ];
  }

  /** Живые статусы папки — строки в её теле. */
  function folderMembers(li) {
    return li ? Array.prototype.map.call(li.querySelectorAll('.sb-fold-body .sb-row'), function (r) {
      return r.getAttribute('data-status') || '';
    }).filter(function (st) { return st !== ''; }) : [];
  }

  /** Пункты меню для строки колонки (папка или статус) или null. */
  function itemsFor(el) {
    var L = logic();
    var fold = el.closest('.sb-fold');
    if (fold) {
      var id = fold.getAttribute('data-folder');
      var li = fold.closest('.sb-folder');
      if (id === L.SMALL_ID) {
        return [
          { label: 'Не собирать мелкие статусы в папку', run: function () { setSmall(false); relayout(folders().get().folders); } },
          { sep: true },
          { label: 'Новая папка…', run: function () { newFolder([]); } },
          { label: 'Предложить раскладку…', run: openSuggest }
        ];
      }
      var all = folders().get().folders;
      var idx = -1;
      all.forEach(function (f, k) { if (f.id === id) idx = k; });
      if (idx === -1) return null;
      var open = li && isOpenLi(li);
      return pickItems(folderMembers(li)).concat([
        { label: open ? 'Свернуть' : 'Раскрыть', run: function () { var sb = sidebar(); if (sb) sb.setFolderOpen(id, !open); } },
        { label: 'Переименовать…', run: function () { renameFolder(id); } },
        { label: 'Значок и цвет…', run: function () { openLook(id); } },
        { label: 'Выше', disabled: idx === 0, run: function () { run(function (f) { return L.moveFolder(f, id, -1); }); } },
        { label: 'Ниже', disabled: idx === all.length - 1, run: function () { run(function (f) { return L.moveFolder(f, id, 1); }); } },
        { sep: true },
        { label: 'Удалить папку…', danger: true, run: function () { removeFolder(id); } },
        { sep: true },
        { label: 'Новая папка…', run: function () { newFolder([]); } },
        { label: 'Предложить раскладку…', run: openSuggest }
      ]);
    }
    var st = el.closest('.sb-status');
    var status = st ? (st.getAttribute('data-status') || '') : '';
    if (!st || status === '') return null;
    var cur = folders().folderOf(status);
    var curFolder = cur ? folderById(cur) : null;
    var main = function () {
      var items = pickItems([status]);
      if (folders().get().folders.length) {
        items.push({ label: 'Переложить в папку…', sub: function () { return moveChoices(status, main); } });
      }
      items.push({ label: 'В новую папку…', run: function () { newFolder([status]); } });
      if (curFolder) items.push({ label: 'Вынуть из «' + curFolder.name + '»', run: function () { moveStatus(status, null); } });
      return items;
    };
    return main();
  }

  /** Подпись меню для читалки: чьё это меню. */
  function menuLabel(target) {
    return target.classList.contains('sb-fold') ? 'Папка' : 'Статус';
  }

  function onContextMenu(e) {
    var target = e.target.closest('.sb-fold, .sb-status');
    if (!target || !root.contains(target)) return;
    var items = itemsFor(target);
    if (!items) return;
    e.preventDefault();
    // Хром на Андроиде на долгом нажатии сам шлёт contextmenu (~500 мс) —
    // свой таймер долгого нажатия тогда не нужен, иначе меню откроется дважды
    // (проверено на стенде: без этого меню создавалось два раза подряд)
    if (press) {
      window.clearTimeout(press.timer);
      press = null;
      suppressClick = true;
    }
    // С клавиатуры (клавиша меню, Shift+F10) у события нет точки — меню под строкой
    var keyboard = e.clientX === 0 && e.clientY === 0;
    openMenu(items, keyboard ? target : { x: e.clientX, y: e.clientY }, target, menuLabel(target));
  }

  // Долгое нажатие пальцем — то же меню (iOS не шлёт contextmenu)
  var press = null;

  function onPointerDown(e) {
    // Новое нажатие — прежний запрет щелчка больше не нужен: если после
    // долгого нажатия браузер щелчка не прислал (так бывает), запрет иначе
    // съел бы следующее обычное нажатие по колонке
    suppressClick = false;
    if (e.pointerType !== 'touch') return;
    var target = e.target.closest('.sb-fold, .sb-status');
    if (!target) return;
    var x = e.clientX;
    var y = e.clientY;
    press = {
      x: x,
      y: y,
      timer: window.setTimeout(function () {
        press = null;
        var items = itemsFor(target);
        if (!items) return;
        suppressClick = true;
        openMenu(items, { x: x, y: y }, target, menuLabel(target));
      }, 550)
    };
  }

  function cancelPress(e) {
    if (!press) return;
    if (e && e.type === 'pointermove' && Math.abs(e.clientX - press.x) < 10 && Math.abs(e.clientY - press.y) < 10) return;
    window.clearTimeout(press.timer);
    press = null;
  }

  // ── Перетаскивание (мышь) ──────────────────────────────────────────────

  function markDraggable() {
    var ul = list();
    if (!ul || !window.matchMedia || !window.matchMedia('(pointer: fine)').matches) return;
    Array.prototype.forEach.call(ul.querySelectorAll('.sb-row'), function (r) {
      if (!r.classList.contains('sb-row--empty')) r.setAttribute('draggable', 'true');
    });
  }

  /**
   * Куда упадёт статус: {id} — в папку, {id: null} — вынуть из папок;
   * undefined — сюда нельзя (в ту же папку, в «Мелкие», вне списка).
   */
  function dropTarget(el) {
    if (!dragged || !el || !el.closest) return undefined;
    var L = logic();
    var cur = folders().folderOf(dragged);
    var li = el.closest('#sbStatuses .sb-folder');
    if (li) {
      var id = li.getAttribute('data-folder');
      if (id === L.SMALL_ID) return cur ? { id: null, el: list() } : undefined;
      return id === cur ? undefined : { id: id, el: li };
    }
    var heading = el.closest('.sb-heading-row');
    if (heading && cur) return { id: null, el: heading };
    if (el.closest('#sbStatuses') && cur) return { id: null, el: list() };
    return undefined;
  }

  function setDrop(el) {
    if (dropEl === el) return;
    if (dropEl) dropEl.classList.remove('is-drop');
    dropEl = el;
    if (dropEl) dropEl.classList.add('is-drop');
  }

  function onDragStart(e) {
    var row = e.target && e.target.closest ? e.target.closest('#sbStatuses .sb-row') : null;
    if (!row || row.classList.contains('sb-row--empty')) return;
    dragged = row.getAttribute('data-status') || '';
    if (!dragged) return;
    row.classList.add('is-dragging');
    try {
      e.dataTransfer.effectAllowed = 'move';
      e.dataTransfer.setData('text/plain', dragged);
    } catch (err) { /* старый браузер — перетаскивание всё равно идёт */ }
    closeMenu(false);
  }

  function onDragOver(e) {
    var t = dropTarget(e.target);
    if (!t) { setDrop(null); return; }
    e.preventDefault();
    try { e.dataTransfer.dropEffect = 'move'; } catch (err) { /* нет — не страшно */ }
    setDrop(t.el);
  }

  function onDrop(e) {
    var t = dropTarget(e.target);
    var status = dragged;
    endDrag();
    if (!t || !status) return;
    e.preventDefault();
    moveStatus(status, t.id);
  }

  function endDrag() {
    setDrop(null);
    dragged = null;
    var ul = list();
    var row = ul ? ul.querySelector('.sb-row.is-dragging') : null;
    if (row) row.classList.remove('is-dragging');
  }

  // ── «Предложить раскладку» ─────────────────────────────────────────────

  var suggestOpen = false;

  function openSuggest() {
    var api = folders();
    var d = dialogs();
    if (!api || !d || suggestOpen) return;
    suggestOpen = true;
    api.suggest(allStatuses()).then(function (groups) {
      suggestOpen = false;
      if (!groups.length) {
        return d.alert({
          title: 'Предлагать нечего',
          message: 'Статусов с одинаковым началом имени нет, или они уже лежат в папках.'
        });
      }
      return showSuggest(groups);
    }, function (err) {
      suggestOpen = false;
      d.alert({ title: 'Не удалось предложить раскладку', message: err && err.message ? err.message : '' });
    });
  }

  /** Первые статусы группы строкой: «setup_1, setup_2 и ещё 5». */
  function preview(statuses) {
    var shown = statuses.slice(0, 6).join(', ');
    return statuses.length > 6 ? shown + ' и ещё ' + (statuses.length - 6) : shown;
  }

  function showSuggest(groups) {
    var L = logic();
    if (typeof window.HTMLDialogElement !== 'function') return;
    var dlg = node('dialog', 'app-dialog sb-suggest');
    var form = node('form', 'app-dialog__sheet');
    form.noValidate = true;
    var title = node('h2', 'app-dialog__title', 'Предложить раскладку');
    title.id = 'sbSuggestTitle';
    dlg.setAttribute('aria-labelledby', title.id);
    form.appendChild(title);
    form.appendChild(node('p', 'app-dialog__message',
      'Статусы с одинаковым началом имени — в одну папку. Снимите галочку, если папка не нужна; имя можно поправить. Аккаунты не меняются.'));
    var box = node('div', 'sb-suggest-list');
    var rows = groups.map(function (g, i) {
      var item = node('div', 'sb-suggest-item');
      var cb = node('input', 'form-check-input sb-suggest-cb');
      cb.type = 'checkbox';
      cb.checked = true;
      cb.id = 'sbSuggestCb' + i;
      var main = node('div', 'sb-suggest-main');
      var nameInput = null;
      if (g.folder_id) {
        var lbl = node('label', 'sb-suggest-into', 'Добавить в «' + g.name + '»');
        lbl.htmlFor = cb.id;
        main.appendChild(lbl);
      } else {
        nameInput = node('input', 'form-control form-control-sm sb-suggest-name');
        nameInput.type = 'text';
        nameInput.value = g.name;
        nameInput.maxLength = L.NAME_MAX;
        nameInput.autocomplete = 'off';
        nameInput.setAttribute('aria-label', 'Имя папки');
        cb.setAttribute('aria-label', 'Создать папку');
        main.appendChild(nameInput);
      }
      var sts = node('p', 'sb-suggest-statuses', statusesWord(g.statuses.length) + ': ' + preview(g.statuses));
      sts.title = g.statuses.join(', ');
      main.appendChild(sts);
      var err = node('p', 'sb-suggest-err');
      err.hidden = true;
      err.setAttribute('role', 'alert');
      main.appendChild(err);
      item.appendChild(cb);
      item.appendChild(main);
      box.appendChild(item);
      cb.addEventListener('change', function () {
        item.classList.toggle('is-off', !cb.checked);
        if (nameInput) nameInput.disabled = !cb.checked;
        updateSubmit();
      });
      return { group: g, cb: cb, name: nameInput, err: err };
    });
    form.appendChild(box);
    var actions = node('div', 'app-dialog__actions');
    var cancel = node('button', 'btn btn-outline-secondary', 'Отмена');
    cancel.type = 'button';
    var ok = node('button', 'btn btn-primary');
    ok.type = 'submit';
    actions.appendChild(cancel);
    actions.appendChild(ok);
    form.appendChild(actions);
    dlg.appendChild(form);

    function updateSubmit() {
      var n = rows.filter(function (r) { return r.cb.checked; }).length;
      ok.disabled = n === 0;
      ok.textContent = n === 0 ? 'Ничего не выбрано' : 'Разложить: ' + statusesWord(rows.filter(function (r) {
        return r.cb.checked;
      }).reduce(function (sum, r) { return sum + r.group.statuses.length; }, 0));
    }
    updateSubmit();

    function finish() {
      if (dlg.open) dlg.close();
      dlg.remove();
    }

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var current = folders().get().folders;
      var chosen = [];
      var taken = current.slice();
      var bad = null;
      rows.forEach(function (r) {
        r.err.hidden = true;
        if (!r.cb.checked) return;
        if (r.group.folder_id) { chosen.push(r.group); return; }
        var name = L.cleanName(r.name.value);
        var problem = L.nameProblem(taken, name);
        if (problem) {
          r.err.textContent = problem;
          r.err.hidden = false;
          if (!bad) bad = r.name;
          return;
        }
        taken.push({ id: '_new' + chosen.length, name: name, statuses: [] });
        chosen.push({ name: name, statuses: r.group.statuses, folder_id: null });
      });
      if (bad) { bad.focus(); return; }
      finish();
      run(function (f) { return L.applySuggestion(f, chosen); });
    });
    cancel.addEventListener('click', finish);
    dlg.addEventListener('cancel', function (e) { e.preventDefault(); finish(); });
    ['keydown', 'keyup', 'keypress'].forEach(function (type) {
      dlg.addEventListener(type, function (e) { e.stopPropagation(); });
    });
    document.body.appendChild(dlg);
    dlg.showModal();
    var firstName = rows.length && rows[0].name ? rows[0].name : ok;
    firstName.focus();
  }

  // ── Окно «Значок и цвет» ───────────────────────────────────────────────

  /**
   * Группа радиокнопок окна оформления.
   * @param {string} legend подпись группы
   * @param {string} name имя группы радиокнопок
   * @param {Array<{key: string, label: string}>} options
   * @param {string} checked ключ отмеченной
   * @param {function({key: string, label: string}): Element} face что нарисовать в кнопке
   * @param {string} listClass класс ряда кнопок
   */
  function lookSet(legend, name, options, checked, face, listClass) {
    var set = node('fieldset', 'sb-look-set');
    set.appendChild(node('legend', '', legend));
    var box = node('div', listClass);
    options.forEach(function (o, i) {
      var input = node('input', 'sb-look-in');
      input.type = 'radio';
      input.name = name;
      input.value = o.key;
      input.id = name + '-' + i;
      input.checked = o.key === checked;
      var label = node('label', 'sb-look-opt');
      label.htmlFor = input.id;
      label.title = o.label;
      label.appendChild(face(o));
      label.appendChild(node('span', 'visually-hidden', o.label));
      box.appendChild(input);
      box.appendChild(label);
    });
    set.appendChild(box);
    return { el: set, box: box };
  }

  /**
   * Окно выбора значка и цвета папки. Сохраняется только по «Сохранить»;
   * ничего не поменяли — окно просто закрывается, без запроса.
   * @param {string} id папка
   */
  function openLook(id) {
    var api = folders();
    var L = logic();
    var f = api ? folderById(id) : null;
    if (!f || !L || lookOpen || typeof window.HTMLDialogElement !== 'function') return;
    var looks = api.looks();
    if (!looks.icons.length && !looks.colors.length) return;
    lookOpen = true;
    var back = document.activeElement;
    var curIcon = f.icon && L.iconHref(f.icon, looks) !== '#sb-i-folder' ? f.icon : 'folder';
    var curColor = L.colorOf(f.color, looks) || '';
    var li = null;
    folderLis().forEach(function (x) { if (x.getAttribute('data-folder') === id) li = x; });
    var countEl = li ? li.querySelector('.sb-fold-count') : null;

    var dlg = node('dialog', 'app-dialog sb-look');
    var form = node('form', 'app-dialog__sheet');
    form.noValidate = true;
    var title = node('h2', 'app-dialog__title', 'Значок и цвет');
    title.id = 'sbLookTitle';
    dlg.setAttribute('aria-labelledby', title.id);
    form.appendChild(title);
    form.appendChild(node('p', 'app-dialog__message', 'Папки общие: значок и цвет увидят все, кто открывает панель.'));

    var preview = node('div', 'sb-look-preview');
    preview.setAttribute('aria-hidden', 'true');
    var pIcon = svgIcon(L.iconHref(curIcon, looks), curColor || null, 'sb-look-pi');
    preview.appendChild(pIcon);
    preview.appendChild(node('span', 'sb-name', f.name));
    if (countEl) preview.appendChild(node('span', 'sb-count', countEl.textContent));
    form.appendChild(preview);

    var colorOpts = [{ key: '', label: 'Без цвета' }].concat(looks.colors);
    var colors = lookSet('Цвет', 'sbLookColor', colorOpts, curColor, function (o) {
      var sw = node('span', 'sb-look-sw' + (o.key ? '' : ' sb-look-sw--none'));
      if (o.key) sw.setAttribute('data-fcolor', o.key);
      return sw;
    }, 'sb-look-colors');
    var icons = lookSet('Значок', 'sbLookIcon', looks.icons, curIcon, function (o) {
      return svgIcon(L.iconHref(o.key, looks), null);
    }, 'sb-look-icons');
    if (looks.colors.length) form.appendChild(colors.el);
    if (looks.icons.length) form.appendChild(icons.el);

    var actions = node('div', 'app-dialog__actions');
    var cancel = node('button', 'btn btn-outline-secondary', 'Отмена');
    cancel.type = 'button';
    var ok = node('button', 'btn btn-primary', 'Сохранить');
    ok.type = 'submit';
    actions.appendChild(cancel);
    actions.appendChild(ok);
    form.appendChild(actions);
    dlg.appendChild(form);

    function picked(name, fallback) {
      var el = form.querySelector('input[name="' + name + '"]:checked');
      return el ? el.value : fallback;
    }

    /** Папка в окне и значки в сетке — выбранным цветом. */
    function paint() {
      var color = picked('sbLookColor', curColor);
      var icon = picked('sbLookIcon', curIcon);
      if (color) {
        pIcon.setAttribute('data-fcolor', color);
        icons.box.setAttribute('data-fcolor', color);
      } else {
        pIcon.removeAttribute('data-fcolor');
        icons.box.removeAttribute('data-fcolor');
      }
      pIcon.querySelector('use').setAttribute('href', L.iconHref(icon, looks));
    }
    paint();
    form.addEventListener('change', paint);

    function finish() {
      lookOpen = false;
      if (dlg.open) dlg.close();
      dlg.remove();
      if (back && document.contains(back) && typeof back.focus === 'function') back.focus({ preventScroll: true });
    }

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var color = picked('sbLookColor', curColor);
      var icon = picked('sbLookIcon', curIcon);
      finish();
      if (color === curColor && icon === curIcon) return;
      run(function (list2) { return L.setLook(list2, id, { icon: icon, color: color }); });
    });
    cancel.addEventListener('click', finish);
    dlg.addEventListener('cancel', function (e) { e.preventDefault(); finish(); });
    // Горячие клавиши страницы (быстрый поиск и т. п.) под окном не срабатывают
    ['keydown', 'keyup', 'keypress'].forEach(function (type) {
      dlg.addEventListener(type, function (e) { e.stopPropagation(); });
    });
    document.body.appendChild(dlg);
    dlg.showModal();
    var first = form.querySelector('input[name="' + (looks.colors.length ? 'sbLookColor' : 'sbLookIcon') + '"]:checked');
    if (first) first.focus();
  }

  // ── Запуск ─────────────────────────────────────────────────────────────

  /**
   * @param {Element} sidebarRoot #macSidebar (зовёт DashboardSidebar.init)
   */
  function init(sidebarRoot) {
    if (!sidebarRoot || !folders() || !document.getElementById('sbStatuses')) return;
    if (root === sidebarRoot) return;
    root = sidebarRoot;
    root.addEventListener('contextmenu', onContextMenu);
    root.addEventListener('pointerdown', onPointerDown);
    root.addEventListener('pointermove', cancelPress);
    root.addEventListener('pointerup', cancelPress);
    root.addEventListener('pointercancel', cancelPress);
    // После долгого нажатия палец отпускают — щелчок по строке не должен
    // ещё и выбрать статус
    root.addEventListener('click', function (e) {
      if (!suppressClick) return;
      suppressClick = false;
      e.preventDefault();
      e.stopPropagation();
    }, true);
    root.addEventListener('dragstart', onDragStart);
    root.addEventListener('dragover', onDragOver);
    root.addEventListener('drop', onDrop);
    root.addEventListener('dragend', endDrag);
    root.addEventListener('dragleave', function (e) {
      if (!root.contains(e.relatedTarget)) setDrop(null);
    });
    var btn = document.getElementById('sbFoldersBtn');
    if (btn) {
      btn.addEventListener('click', function () {
        if (menuEl && menuReturn === btn) { closeMenu(true); return; }
        openMenu(generalItems(), btn, btn, 'Папки статусов');
        btn.setAttribute('aria-expanded', 'true');
      });
    }
    document.addEventListener(folders().EVENT, function (e) {
      relayout(e && e.detail ? e.detail.folders : folders().get().folders);
    });
    markDraggable();
  }

  window.DashboardSidebarFolders = {
    init: init,
    relayout: function () { relayout(folders().get().folders); },
    /** Окно «Значок и цвет» папки id (то же, что пункт меню папки). */
    openLook: openLook
  };
})();
