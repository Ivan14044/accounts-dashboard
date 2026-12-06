/**
 * Движение в окне «Проверка на валидность» (assets/js/modules/validate-motion.js).
 *
 * Запуск: node --test tests/validate-motion.test.cjs
 *
 * Проверяется чистая логика без браузера. Главное, что стережёт тест:
 *   - лента показывает аккаунты в том порядке, в каком их отправили на
 *     проверку, и с тем итогом, что вернул сервер: валидный не может
 *     нарисоваться крестиком, а «не проверен» (сбой сервиса) — галочкой;
 *   - пачка в 1000 аккаунтов не превращается в 1000 строк в окне — только
 *     последние cap штук;
 *   - кольцо не уходит за 0 % и 100 % на кривых числах;
 *   - каскад строк укладывается в заданное время при любом размере пачки —
 *     иначе пачка из 24 строк «доигрывала» бы дольше, чем идёт проверка.
 * Как это выглядит и что анимация не держит итог, проверяется на стенде.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

/** Загрузить модуль как на странице, но без DOM: при загрузке он не должен его трогать. */
function load() {
  const ctx = vm.createContext({ window: {}, console });
  vm.runInContext(fs.readFileSync('assets/js/modules/validate-motion.js', 'utf8'), ctx);
  const api = ctx.window.DashboardValidateMotion;
  assert.ok(api && api.logic, 'модуль должен объявить window.DashboardValidateMotion.logic');
  return api.logic;
}

const plain = (o) => JSON.parse(JSON.stringify(o));

test('кольцо: сколько дуги спрятать, в процентах длины', () => {
  const { ringOffset } = load();
  assert.equal(ringOffset(0), 100);
  assert.equal(ringOffset(37), 63);
  assert.equal(ringOffset(100), 0);
  assert.equal(ringOffset(150), 0, 'больше 100 % не бывает');
  assert.equal(ringOffset(-5), 100, 'меньше нуля не бывает');
  assert.equal(ringOffset('x'), 100, 'мусор — пустое кольцо');
  assert.equal(ringOffset(33.3), 66.7);
});

test('лента: порядок отправки, итог сервера, «не проверен» отдельно', () => {
  const { feedEntries } = load();
  const batch = [
    { id: 1, login: 'a@x.io' },
    { id: 2, login: '  b  ' },
    { id: 3, login: '' },
    { id: 4, login: 'd' },
    { id: 5, login: 'e' },
  ];
  // сервер отдаёт группы по отдельности, не в порядке отправки
  const res = {
    valid: [{ id: 4, login: 'd' }, { id: 1, login: 'a@x.io' }],
    invalid: [{ id: '2', login: 'b' }],
    errored: [{ id: 3, login: '' }],
  };
  assert.deepEqual(plain(feedEntries(batch, res, 24)), [
    { id: 1, name: 'a@x.io', kind: 'valid' },
    { id: 2, name: 'b', kind: 'invalid' },
    { id: 3, name: '#3', kind: 'errored' },
    { id: 4, name: 'd', kind: 'valid' },
  ], 'id 5 без ответа сервера в ленту не попадает — нечего рисовать');
});

test('лента: противоречивый ответ — не галочка', () => {
  const { feedEntries } = load();
  const one = [{ id: 7, login: 'x' }];
  assert.equal(feedEntries(one, { valid: [{ id: 7 }], invalid: [{ id: 7 }] }, 24)[0].kind, 'invalid');
  assert.equal(feedEntries(one, { valid: [{ id: 7 }], errored: [{ id: 7 }] }, 24)[0].kind, 'errored',
    '«не проверен» сильнее всего: сбой сервиса нельзя показать итогом');
});

test('лента: пачка из 1000 — только последние cap', () => {
  const { feedEntries } = load();
  const batch = Array.from({ length: 1000 }, (_, i) => ({ id: i + 1, login: 'u' + (i + 1) }));
  const res = { valid: batch.map((b) => ({ id: b.id })), invalid: [], errored: [] };
  const out = feedEntries(batch, res, 24);
  assert.equal(out.length, 24);
  assert.equal(out[0].id, 977);
  assert.equal(out[23].id, 1000, 'последний аккаунт пачки — последним');
  assert.equal(feedEntries(batch, res, 0).length, 0, 'cap 0 — пусто');
  assert.equal(feedEntries(batch, res).length, 24, 'по умолчанию 24');
});

test('лента: кривые входы не роняют окно', () => {
  const { feedEntries } = load();
  assert.deepEqual(plain(feedEntries(null, null, 24)), []);
  assert.deepEqual(plain(feedEntries([{ id: 1 }], null, 24)), []);
  assert.deepEqual(plain(feedEntries([null, { id: 1, login: 'q' }], { valid: [null, { id: 1 }] }, 24)),
    [{ id: 1, name: 'q', kind: 'valid' }]);
});

test('финал: галочка, когда есть валидные; крестик, когда только невалидные', () => {
  const { finaleKind } = load();
  assert.equal(finaleKind(14, 0), 'valid');
  assert.equal(finaleKind(3, 9), 'valid');
  assert.equal(finaleKind(0, 9), 'invalid');
  assert.equal(finaleKind(0, 0), 'none', 'никого не проверили (сбой сервиса) — без финала');
  assert.equal(finaleKind('x', null), 'none');
});

test('каскад укладывается во время при любом размере пачки', () => {
  const { staggerDelay } = load();
  assert.equal(staggerDelay(0, 1), 0);
  for (const n of [1, 2, 14, 24, 1000]) {
    const last = staggerDelay(n - 1, n);
    assert.ok(last <= 700, `пачка ${n}: последняя строка через ${last} мс`);
    if (n > 1) assert.ok(staggerDelay(1, n) > 0, `пачка ${n}: строки идут по очереди`);
  }
  assert.ok(staggerDelay(1, 2) <= 50, 'на маленькой пачке шаг не растягивается');
});
