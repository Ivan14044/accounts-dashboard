const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

// Реальные обработчики формы и сбор URL, часы управляются из теста.
function setup(search = '') {
  const listeners = {}, timers = new Set(), ready = [], requests = [];
  const entries = new Map();
  const form = {
    parentNode: {}, closest: () => null,
    querySelector: () => null, querySelectorAll: () => [],
    addEventListener(type, fn) { listeners[type] = fn; },
  };
  const window = { location: new URL('https://dashboard.test/index.php' + search) };
  const ctx = {
    URL, URLSearchParams, window,
    FormData: function () { return entries; },
    document: {
      addEventListener(type, fn) { if (type === 'DOMContentLoaded') ready.push(fn); },
      getElementById(id) { return id === 'filtersForm' ? form : null; },
      querySelectorAll: () => [],
    },
    history: { replaceState(_, __, next) { window.location = new URL(next); } },
    refreshDashboardData() { requests.push(window.location.searchParams); },
    setTimeout(fn) { timers.add(fn); return fn; },
    clearTimeout(fn) { timers.delete(fn); },
  };
  vm.runInNewContext(fs.readFileSync('assets/js/filters-modern.js', 'utf8'), ctx);
  ready.forEach(fn => fn());
  const flush = () => { for (const fn of timers) { timers.delete(fn); fn(); } };
  const emit = (event, target, extra) => listeners[event]({ target, preventDefault() {}, ...extra });
  return { emit, entries, requests, flush, ctx };
}

test('серия переключений и ввод диапазона до потери фокуса отправляются один раз', () => {
  const t = setup('?page=8&table=other');
  const box = { name: 'has_email', type: 'checkbox', checked: true, closest: () => null, classList: { contains: () => false } };
  t.entries.set(box.name, '1');
  t.emit('change', box);
  const range = { classList: { contains: c => c === 'range-input-modern' } };
  t.entries.set('fp_year_from', '2021');
  t.emit('input', range);
  t.emit('blur', range);
  assert.equal(t.requests.length, 0);
  t.flush();
  t.emit('blur', range);
  t.flush();
  assert.equal(t.requests.length, 1);
  assert.deepEqual(Object.fromEntries(t.requests[0]), { table: 'other', page: '1', has_email: '1', fp_year_from: '2021' });
});

test('ввод с композицией, Enter и сброс не оставляют отложенного запроса', () => {
  const t = setup('?q=123&exact=1');
  const input = { id: 'modernSearchInput', value: 'Н' };
  t.emit('input', input, { isComposing: true });
  t.flush();
  assert.equal(t.requests.length, 0);
  t.entries.set('q', 'Новые');
  t.emit('compositionend', input);
  t.emit('keydown', input, { key: 'Enter' });
  t.flush();
  assert.equal(t.requests.length, 1);
  assert.equal(t.requests[0].get('q'), 'Новые');
  assert.equal(t.requests[0].has('exact'), false);
  t.emit('input', input);
  t.ctx.resetAllFilters();
  t.flush();
  assert.equal(t.requests.length, 2);
  assert.equal(t.requests[1].has('q'), false);
});

test('односторонние диапазоны понятны, ноль не считается пустым полем', () => {
  const { filterRangeLabel } = setup().ctx;
  assert.equal(filterRangeLabel('', '2021'), 'до 2021');
  assert.equal(filterRangeLabel('10', ''), 'от 10');
  assert.equal(filterRangeLabel('', '0'), 'до 0');
  assert.equal(filterRangeLabel('0', '50'), '0–50');
});
