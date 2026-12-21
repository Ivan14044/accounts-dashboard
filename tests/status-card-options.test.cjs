const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function setup(saved) {
  const cards = ['status:~one', 'status:~two', 'status:ready'].map((id, index) => ({
    value: { textContent: '0', classList: new Set() },
    querySelector(name) { return name === '.stat-value' ? this.value : null; },
    getAttribute(name) {
      if (name === 'data-card') return id;
      if (name === 'data-status') return ['Новые', 'Готовы', 'ready'][index];
      if (name === 'data-card-legacy' && id !== 'status:ready') return 'status:_';
      return null;
    },
    classList: new Set(), style: { setProperty() {} }, setAttribute() {},
  }));
  const ctx = vm.createContext({
    window: { addEventListener() {} },
    document: { body: {}, querySelector() {}, querySelectorAll: () => cards },
    setTimeout() {},
    localStorage: { getItem: () => JSON.stringify(saved) },
    MutationObserver: class { observe() {} },
  });
  for (const file of ['columns-cards-settings', 'cards-hide-sync', 'dashboard-stats']) {
    vm.runInContext(fs.readFileSync('assets/js/modules/' + file + '.js', 'utf8'), ctx);
  }
  return { cards, resolve: ctx.window.resolveHiddenCardKeys, updateStatusCards: ctx.updateStatusCards };
}

test('старый общий ключ скрывает всю группу, прежние настройки других карточек остаются', () => {
  const ids = ['status:_', 'custom:1', 'status:missing_key'];
  const { cards, resolve } = setup(ids);
  assert.deepEqual(cards.map(c => c.classList.has('hidden')), [true, true, false]);
  assert.deepEqual([...resolve(ids)].sort(), ['custom:1', 'status:missing_key', 'status:~one', 'status:~two']);
});

test('после сохранения отдельный ключ не скрывает соседнюю карточку', () => {
  const ids = ['status:~two'];
  const { cards, resolve } = setup(ids);
  assert.deepEqual(cards.map(c => c.classList.has('hidden')), [false, true, false]);
  assert.deepEqual([...resolve(ids)], ids);
});

test('обновление счётчиков сопоставляет русские названия через data-status', () => {
  const { cards, updateStatusCards } = setup([]);
  updateStatusCards({ Готовы: 23, Новые: 11, ready: 5 });
  assert.deepEqual(cards.map(card => card.value.textContent), ['11', '23', '5']);
});

test('массовый выбор сохраняет один раз и меняет только найденные карточки', () => {
  const source = fs.readFileSync('assets/js/dashboard-init.js', 'utf8');
  const start = source.indexOf('(function()', source.indexOf('// ===== Поиск и управление в модалке настроек'));
  const end = source.indexOf('})();', start);
  assert.ok(start > 0 && end > start);
  const boxes = Array.from({ length: 195 }, (_, i) => ({
    checked: true, dataset: { card: 'status:' + i },
    closest() { return { style: { display: i < 10 ? 'none' : '' } }; },
  }));
  const cards = boxes.map(cb => ({ dataset: cb.dataset, visible: true }));
  let saves = 0;
  let handler;
  const btn = {
    classList: { contains: () => false }, dataset: { target: '.card-toggle' },
    addEventListener(event, cb) { if (event === 'click') handler = cb; },
  };
  const document = {
    getElementById: () => null,
    addEventListener(event, cb) { if (event === 'DOMContentLoaded') cb(); },
    querySelectorAll(selector) {
      if (selector.includes('.btn-deselect-all')) return [btn];
      if (selector === '.card-settings .card-toggle') return boxes;
      if (selector.includes('.stat-card[data-card]')) return cards;
      return [];
    },
  };
  vm.runInNewContext(source.slice(start, end + 5), {
    document, window: {}, saveHiddenCards() { saves++; },
    setCardVisible(card, visible) { card.visible = visible; },
  });
  handler();
  assert.equal(saves, 1);
  assert.equal(cards.filter(c => c.visible).length, 10);
  assert.deepEqual(cards.map(c => c.visible), boxes.map(cb => cb.checked));
  handler();
  assert.equal(saves, 1, 'при повторном снятии нечего сохранять');
});
