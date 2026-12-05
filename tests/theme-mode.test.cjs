/**
 * Тема «светлая / тёмная / как в системе» (assets/js/theme-toggle.js и
 * загрузочные скрипты в <head> трёх шаблонов).
 *
 * Запуск: node --test tests/theme-mode.test.cjs
 *
 * Зачем: режим решается в двух местах — скрипт в <head> до отрисовки и
 * theme-toggle.js после загрузки. Разойдутся — страница мигнёт одной темой и
 * перекрасится в другую, а ползунок переключателя встанет не на ту кнопку.
 * Плюс ключ dashboard-theme читают ещё девять страниц, которые про режим не
 * знают: в нём обязана лежать конкретная тема, а не «auto».
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

/** Мини-окружение браузера: хранилище, системная тема, <html>. */
function env(stored, systemDark) {
  const store = Object.assign({}, stored);
  const attrs = {};
  const classes = new Set();
  const html = {
    setAttribute(k, v) { attrs[k] = String(v); },
    getAttribute(k) { return Object.prototype.hasOwnProperty.call(attrs, k) ? attrs[k] : null; },
    classList: { add(c) { classes.add(c); }, remove(c) { classes.delete(c); } },
    get offsetWidth() { return 0; }
  };
  const listeners = {};
  const document = {
    documentElement: html,
    head: { appendChild() {} },
    getElementById() { return null; },
    createElement() { return { id: '', textContent: '' }; },
    addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
    dispatchEvent() { return true; }
  };
  const window = {
    localStorage: {
      getItem(k) { return Object.prototype.hasOwnProperty.call(store, k) ? store[k] : null; },
      setItem(k, v) { store[k] = String(v); }
    },
    matchMedia() { return { matches: !!systemDark, addEventListener() {} }; }
  };
  window.window = window;
  const ctx = vm.createContext({
    window, document, localStorage: window.localStorage, matchMedia: window.matchMedia,
    requestAnimationFrame(fn) { fn(); }, CustomEvent: function (t, o) { this.type = t; this.detail = o && o.detail; }
  });
  return { ctx, store, attrs, listeners, window };
}

function toggleLogic() {
  const e = env({}, false);
  vm.runInContext(fs.readFileSync('assets/js/theme-toggle.js', 'utf8'), e.ctx);
  assert.ok(e.window.DashboardTheme && e.window.DashboardTheme.logic, 'нужен window.DashboardTheme.logic');
  return e.window.DashboardTheme.logic;
}

/** Загрузочный скрипт темы из шаблона — тот, что ставит data-bs-theme. */
function bootScript(file) {
  const html = fs.readFileSync(file, 'utf8');
  const scripts = html.match(/<script>([\s\S]*?)<\/script>/g) || [];
  const s = scripts.find((x) => x.includes("data-bs-theme") && x.includes('dashboard-theme'));
  assert.ok(s, `в ${file} нет загрузочного скрипта темы`);
  return s.replace(/^<script>/, '').replace(/<\/script>$/, '');
}

const CASES = [];
for (const mode of [null, 'auto', 'light', 'dark', 'мусор']) {
  for (const theme of [null, 'light', 'dark']) {
    for (const sys of [false, true]) CASES.push({ mode, theme, sys });
  }
}

test('режим: сохранённый режим главнее, потом сохранённая тема, иначе «как в системе»', () => {
  const l = toggleLogic();
  assert.equal(l.resolveMode('auto', 'dark'), 'auto');
  assert.equal(l.resolveMode('light', 'dark'), 'light');
  assert.equal(l.resolveMode(null, 'dark'), 'dark', 'кто выбрал тёмную до появления режимов — остаётся в тёмной');
  assert.equal(l.resolveMode(null, null), 'auto');
  assert.equal(l.resolveMode('мусор', 'light'), 'light');
  assert.equal(l.themeFor('auto', true), 'dark');
  assert.equal(l.themeFor('auto', false), 'light');
  assert.equal(l.themeFor('light', true), 'light');
});

for (const file of ['templates/dashboard.php', 'templates/favorites.php', 'templates/trash.php']) {
  test(`${file}: скрипт в <head> выбирает ту же тему, что theme-toggle.js`, () => {
    const l = toggleLogic();
    const code = bootScript(file);
    for (const c of CASES) {
      const stored = {};
      if (c.mode !== null) stored['dashboard-theme-mode'] = c.mode;
      if (c.theme !== null) stored['dashboard-theme'] = c.theme;
      const e = env(stored, c.sys);
      vm.runInContext(code, e.ctx);
      const expected = l.themeFor(l.resolveMode(c.mode, c.theme), c.sys);
      assert.equal(e.attrs['data-bs-theme'], expected, JSON.stringify(c));
    }
  });
}

// Переключатель темы в колонке «как Почта на Маке» есть на главной, в
// избранном и в корзине (с 05.12.2026): ползунок встаёт по data-theme-mode
// ещё до запуска скриптов, иначе он перепрыгивает после загрузки.
for (const file of ['templates/dashboard.php', 'templates/favorites.php', 'templates/trash.php']) {
  test(`${file}: скрипт в <head> ставит data-theme-mode как resolveMode()`, () => {
    const l = toggleLogic();
    const code = bootScript(file);
    for (const c of CASES) {
      const stored = {};
      if (c.mode !== null) stored['dashboard-theme-mode'] = c.mode;
      if (c.theme !== null) stored['dashboard-theme'] = c.theme;
      const e = env(stored, c.sys);
      vm.runInContext(code, e.ctx);
      assert.equal(e.attrs['data-theme-mode'], l.resolveMode(c.mode, c.theme), JSON.stringify(c));
    }
  });
}

test('выбор режима пишет конкретную тему в dashboard-theme, а «auto» — только в режим', () => {
  for (const sys of [false, true]) {
    const e = env({ 'dashboard-theme': 'light' }, sys);
    e.attrs['data-bs-theme'] = 'light'; // как после скрипта в <head>
    vm.runInContext(fs.readFileSync('assets/js/theme-toggle.js', 'utf8'), e.ctx);
    e.window.DashboardTheme.setMode('auto');
    assert.equal(e.store['dashboard-theme-mode'], 'auto');
    assert.equal(e.store['dashboard-theme'], sys ? 'dark' : 'light', 'остальные страницы читают этот ключ как есть');
    assert.equal(e.attrs['data-bs-theme'], sys ? 'dark' : 'light');
    assert.equal(e.attrs['data-theme-mode'], 'auto', 'по атрибуту CSS двигает ползунок');
  }
});

test('неизвестный режим игнорируется', () => {
  const e = env({ 'dashboard-theme': 'dark', 'dashboard-theme-mode': 'dark' }, false);
  vm.runInContext(fs.readFileSync('assets/js/theme-toggle.js', 'utf8'), e.ctx);
  e.window.DashboardTheme.setMode('purple');
  assert.equal(e.store['dashboard-theme-mode'], 'dark');
  assert.equal(e.store['dashboard-theme'], 'dark');
});
