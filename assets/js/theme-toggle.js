/**
 * theme-toggle.js — тема панели: светлая, тёмная или «как в системе».
 *
 * Theme is driven by [data-bs-theme] on <html>; an inline <head> script sets it
 * before paint (no flash). Switching is instant: while we flip [data-bs-theme]
 * we add a `theme-switching` class that disables ALL CSS transitions for one
 * frame, so components (buttons, inputs, cards, toggles) don't fade their
 * colours — the whole page snaps to the new theme at once. The class is removed
 * on the next frame so normal hover transitions keep working.
 *
 * Режимы (с 05.12.2026, переключатель в боковой колонке главной):
 *   - ключ `dashboard-theme` по-прежнему хранит КОНКРЕТНУЮ тему, light или
 *     dark. Его читают загрузочные скрипты двенадцати страниц (login.php,
 *     view.php, log.php, …) и ставят data-bs-theme как есть — значение
 *     «auto» там превратилось бы в непонятную тему;
 *   - режим лежит отдельно, в `dashboard-theme-mode`: light | dark | auto.
 *     Нет ключа — режим выводится как раньше: есть сохранённая тема —
 *     она, нет — «как в системе».
 *   - в режиме «как в системе» тема следует настройке системы на лету, а
 *     `dashboard-theme` переписывается текущей, чтобы страницы без этого
 *     файла открывались в той же теме.
 * Кнопка #themeToggle в шапке переключает светлую/тёмную явно, как и раньше.
 */
(function () {
  'use strict';

  var KEY = 'dashboard-theme';
  var MODE_KEY = 'dashboard-theme-mode';
  var root = document.documentElement;
  var listeners = [];

  // ── Чистая логика (стережёт tests/theme-mode.test.cjs) ─────────────────

  function isTheme(t) { return t === 'light' || t === 'dark'; }

  /**
   * Режим по тому, что лежит в хранилище.
   * @param {?string} storedMode значение MODE_KEY
   * @param {?string} storedTheme значение KEY
   * @return {'light'|'dark'|'auto'}
   */
  function resolveMode(storedMode, storedTheme) {
    if (storedMode === 'auto' || isTheme(storedMode)) return storedMode;
    return isTheme(storedTheme) ? storedTheme : 'auto';
  }

  /** Тема, которую надо показать в этом режиме. */
  function themeFor(mode, systemDark) {
    if (isTheme(mode)) return mode;
    return systemDark ? 'dark' : 'light';
  }

  // ── Браузер ────────────────────────────────────────────────────────────

  function read(key) {
    try { return window.localStorage.getItem(key); } catch (e) { return null; }
  }

  function write(key, value) {
    try { window.localStorage.setItem(key, value); } catch (e) { /* private mode */ }
  }

  function systemQuery() {
    return window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
  }

  function systemDark() {
    var q = systemQuery();
    return !!(q && q.matches);
  }

  function mode() {
    return resolveMode(read(MODE_KEY), read(KEY));
  }

  // One-time <style> that kills transitions during the theme swap.
  function ensureKillSwitch() {
    if (document.getElementById('theme-instant-style')) return;
    var st = document.createElement('style');
    st.id = 'theme-instant-style';
    // Удвоенный класс (.theme-switching.theme-switching) поднимает специфичность
    // до (0,2,1), чтобы перебить компонентные transition с !important
    // (напр. .btn:not(.btn-close) в core-theme.css, специфичность 0,2,0).
    st.textContent =
      'html.theme-switching.theme-switching, ' +
      'html.theme-switching.theme-switching *, ' +
      'html.theme-switching.theme-switching *::before, ' +
      'html.theme-switching.theme-switching *::after ' +
      '{ transition: none !important; }';
    (document.head || document.documentElement).appendChild(st);
  }

  function current() {
    return root.getAttribute('data-bs-theme') === 'dark' ? 'dark' : 'light';
  }

  function syncButton(theme) {
    var btn = document.getElementById('themeToggle');
    if (!btn) return;
    var dark = theme === 'dark';
    btn.setAttribute('aria-pressed', dark ? 'true' : 'false');
    btn.setAttribute('title', dark ? 'Светлая тема' : 'Тёмная тема');
    btn.setAttribute('aria-label', dark ? 'Включить светлую тему' : 'Включить тёмную тему');
    // Значок с движением (includes/AnimatedIcons.php, «theme») несёт и луну, и
    // солнце — нужный показывает CSS по data-bs-theme, подменять его нельзя.
    var icon = btn.querySelector('i');
    if (icon && !icon.classList.contains('ai')) icon.className = (dark ? 'fas fa-sun' : 'fas fa-moon');
  }

  /**
   * Сообщить всем о режиме: атрибут data-theme-mode на <html> (по нему CSS
   * двигает ползунок переключателя в колонке ещё до JS — первое значение
   * ставит скрипт в <head>), событие dashboard:theme-change и подписчики
   * onChange.
   */
  function notify() {
    var m = mode();
    root.setAttribute('data-theme-mode', m);
    try {
      document.dispatchEvent(new CustomEvent('dashboard:theme-change', { detail: { mode: m, theme: current() } }));
    } catch (e) { /* старый браузер без CustomEvent — подписчики ниже всё равно узнают */ }
    listeners.forEach(function (fn) {
      try { fn(m, current()); } catch (e) { /* подписчик не должен ломать смену темы */ }
    });
  }

  function setTheme(theme) {
    ensureKillSwitch();
    root.classList.add('theme-switching');          // отключаем все transition
    root.setAttribute('data-bs-theme', theme);       // меняем тему
    write(KEY, theme);
    syncButton(theme);
    void root.offsetWidth;                            // мгновенная перерисовка в новой теме
    requestAnimationFrame(function () {
      requestAnimationFrame(function () { root.classList.remove('theme-switching'); });
    });
  }

  /**
   * Выбрать режим: 'light' | 'dark' | 'auto'.
   */
  function setMode(next) {
    if (next !== 'auto' && !isTheme(next)) return;
    write(MODE_KEY, next);
    var theme = themeFor(next, systemDark());
    if (theme !== current()) setTheme(theme);
    else write(KEY, theme);
    notify();
  }

  function onSystemChange() {
    if (mode() !== 'auto') return;
    var theme = themeFor('auto', systemDark());
    if (theme !== current()) setTheme(theme);
    notify();
  }

  function watchSystem() {
    var q = systemQuery();
    if (!q) return;
    if (typeof q.addEventListener === 'function') q.addEventListener('change', onSystemChange);
    else if (typeof q.addListener === 'function') q.addListener(onSystemChange); // Safari < 14
  }

  document.addEventListener('DOMContentLoaded', function () {
    ensureKillSwitch();
    // Режим «как в системе», а загрузочный скрипт страницы взял сохранённую
    // тему (так работают страницы, которые про режим не знают) — догоняем.
    if (mode() === 'auto') {
      var theme = themeFor('auto', systemDark());
      if (theme !== current()) setTheme(theme);
      else write(KEY, theme);
    }
    syncButton(current());
    notify();
    var btn = document.getElementById('themeToggle');
    if (btn) {
      btn.addEventListener('click', function () {
        setMode(current() === 'dark' ? 'light' : 'dark');
      });
    }
    watchSystem();
  });

  window.DashboardTheme = {
    mode: mode,
    setMode: setMode,
    current: current,
    /** fn(mode, theme) — после каждой смены режима или темы */
    onChange: function (fn) { if (typeof fn === 'function') listeners.push(fn); },
    logic: { resolveMode: resolveMode, themeFor: themeFor }
  };
})();
