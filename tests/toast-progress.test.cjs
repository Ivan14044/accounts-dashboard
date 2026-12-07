/**
 * Полоска-таймер всплывающего сообщения не пересчитывает раскладку страницы
 * на каждом кадре (assets/js/toast.js, assets/css/core-plugins.css).
 *
 * Запуск: node --test tests/toast-progress.test.cjs
 *
 * Жалоба владельца (07.12.2026): после переноса 200 аккаунтов «сайт тупит,
 * микрофризы». После «Применить» всплывают два сообщения — «Статус обновлён»
 * (3 с) и «Можно отменить» (8 с), — и их полоска-таймер сжималась плавным
 * изменением ширины. Ширину браузер не умеет анимировать сам: на каждом
 * кадре все 3–8 секунд он заново раскладывает и перерисовывает страницу —
 * ровно тогда, когда человек уже листает и отмечает таблицу. Перебор
 * анимаций на стенде после «Применить»: `transition: width` 3000 и 8000 мс у
 * .toast-progress-fill. Сжатие через transform: scaleX браузер ведёт сам, без
 * работы страницы; на глаз полоска та же.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const ROOT = path.join(__dirname, '..');

function el(cls) {
  const node = {
    className: cls || '', style: {}, children: [], parentNode: null, listeners: {},
    classList: { add() {}, remove() {}, contains: () => false },
    appendChild(c) { c.parentNode = node; node.children.push(c); return c; },
    removeChild(c) { node.children = node.children.filter((x) => x !== c); c.parentNode = null; },
    addEventListener(t, fn) { node.listeners[t] = fn; },
    set innerHTML(v) { node.html = v; node.fill = /toast-progress-fill/.test(v) ? el('toast-progress-fill') : null; },
    get innerHTML() { return node.html; },
    querySelector(sel) {
      if (sel === '.toast-progress-fill') return node.fill;
      if (sel === '.toast-close' || sel === '.toast-action') return el();
      return null;
    },
  };
  return node;
}

function load() {
  const timers = [];
  const body = el('body');
  const document = { body, createElement: () => el(), querySelector: () => null };
  const context = {
    document, window: {}, console,
    setTimeout: (fn, ms) => { timers.push({ fn, ms }); return timers.length; },
  };
  vm.runInNewContext(fs.readFileSync(path.join(ROOT, 'assets/js/toast.js'), 'utf8'), context);
  return { Toast: context.window.Toast, timers };
}

test('полоска сжимается через transform, ширина не трогается', () => {
  const { Toast, timers } = load();
  const toast = Toast.show('Можно отменить', { duration: 8000 });
  const fill = toast.fill;
  assert.ok(fill, 'у сообщения со сроком есть полоска');
  // Запуск анимации — отложенный таймер на 50 мс
  timers.filter((t) => t.ms === 50).forEach((t) => t.fn());
  assert.equal(fill.style.width, undefined, 'ширину полоски на каждом кадре браузер пересчитывает со всей раскладкой');
  assert.match(String(fill.style.transition), /^transform 8000ms linear$/);
  assert.equal(fill.style.transform, 'scaleX(0)');
});

test('закрытие останавливает полоску тоже без ширины', () => {
  const { Toast, timers } = load();
  const toast = Toast.show('Готово', { duration: 3000 });
  timers.filter((t) => t.ms === 50).forEach((t) => t.fn());
  Toast.hide(toast);
  assert.equal(toast.fill.style.width, undefined);
  assert.equal(toast.fill.style.transition, 'none');
  assert.equal(toast.fill.style.transform, 'scaleX(0)');
});

test('в стилях полоска сжимается к левому краю, а не к середине', () => {
  const css = fs.readFileSync(path.join(ROOT, 'assets/css/core-plugins.css'), 'utf8');
  const rule = css.match(/\.toast-progress-fill\s*\{([^}]*)\}/);
  assert.ok(rule, 'правило .toast-progress-fill на месте');
  assert.match(rule[1], /transform-origin\s*:\s*left/);
  assert.doesNotMatch(rule[1], /transition\s*:\s*width/);
});
