/**
 * Перенос групп после проверки на валидность (assets/js/modules/dashboard-validate.js).
 *
 * Запуск: node --test tests/validate-move.test.cjs
 *
 * Проверяется чистая логика без браузера: как режется список id, как
 * складываются расчёты частей, что написано на кнопке и под полем. Главное,
 * что стережёт тест, — чтобы человек видел, КАКУЮ группу и СКОЛЬКО он
 * переносит: на кнопке всегда группа и число, а «менять нечего» запрещает
 * перенос. Поведение окна (расчёт, 409, повторное нажатие) проверяется на
 * стенде в браузере.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

/** Загрузить модуль как на странице, но без DOM: при загрузке он не должен его трогать. */
function load() {
  const ctx = vm.createContext({ window: {}, console });
  vm.runInContext(fs.readFileSync('assets/js/modules/dashboard-validate.js', 'utf8'), ctx);
  const api = ctx.window.DashboardValidate;
  assert.ok(api && api.logic, 'модуль должен объявить window.DashboardValidate.logic');
  return api.logic;
}

// Объекты из vm-контекста — другого «мира»: сравниваем как данные
const plain = (o) => JSON.parse(JSON.stringify(o));
const NB = ' ';

test('числа по-русски, мусор — ноль', () => {
  const { fmt } = load();
  assert.equal(fmt(0), '0');
  assert.equal(fmt(999), '999');
  assert.equal(fmt(1234), '1' + NB + '234');
  assert.equal(fmt(1234567), '1' + NB + '234' + NB + '567');
  assert.equal(fmt(-5), '0');
  assert.equal(fmt('x'), '0');
  assert.equal(fmt(12.9), '12');
});

test('список id режется по потолку сервера, обычно — одна часть', () => {
  const { chunkIds } = load();
  assert.deepEqual(plain(chunkIds([1, 2, 3], 50000)), [[1, 2, 3]]);
  assert.deepEqual(plain(chunkIds([1, 2, 3, 4, 5], 2)), [[1, 2], [3, 4], [5]]);
  assert.deepEqual(plain(chunkIds([], 50000)), [], 'пусто — ни одного запроса');
  assert.deepEqual(plain(chunkIds(null, 10)), []);
  assert.deepEqual(plain(chunkIds([1, 2], 0)), [[1, 2]], 'кривой размер — одной частью, а не бесконечным циклом');
  const big = Array.from({ length: 120001 }, (_, i) => i + 1);
  const parts = chunkIds(big, 50000);
  assert.deepEqual(plain(parts.map((p) => p.length)), [50000, 50000, 20001]);
  assert.equal(parts[2][20000], 120001, 'последний id не потерян');
});

test('расчёты частей складываются, «откуда» — по убыванию', () => {
  const { mergeSummaries } = load();
  const out = plain(mergeSummaries([
    { requested: 50000, found: 49990, missing: 10, already: 100, change: 49890, fingerprint: 'a',
      from: [{ status: 'new', count: 40000 }, { status: 'ban', count: 9890 }] },
    { requested: 300, found: 300, missing: 0, already: 0, change: 300, fingerprint: 'b',
      from: [{ status: 'ban', count: 200 }, { status: '', count: 100 }] }
  ]));
  assert.equal(out.requested, 50300);
  assert.equal(out.found, 50290);
  assert.equal(out.missing, 10);
  assert.equal(out.already, 100);
  assert.equal(out.change, 50190);
  assert.deepEqual(out.from, [
    { status: 'new', count: 40000 },
    { status: 'ban', count: 10090 },
    { status: '', count: 100 }
  ]);
  assert.deepEqual(plain(mergeSummaries([])), { requested: 0, found: 0, missing: 0, already: 0, change: 0, from: [] });
  assert.equal(mergeSummaries([null, { change: 'x' }]).change, 0, 'мусор в ответе — не число');
});

test('на кнопке — группа и число, с правильным окончанием', () => {
  const { moveLabel, groupWord } = load();
  assert.equal(moveLabel('valid', 1), 'Перенести 1 валидный');
  assert.equal(moveLabel('valid', 2), 'Перенести 2 валидных');
  assert.equal(moveLabel('valid', 11), 'Перенести 11 валидных');
  assert.equal(moveLabel('valid', 21), 'Перенести 21 валидный');
  assert.equal(moveLabel('invalid', 1234), 'Перенести 1' + NB + '234 невалидных');
  assert.equal(moveLabel('invalid', 101), 'Перенести 101 невалидный');
  assert.equal(moveLabel('invalid', 111), 'Перенести 111 невалидных');
  assert.equal(groupWord('valid', 0), 'валидных');
});

test('переносить есть кого — под полем ничего (число и так на кнопке)', () => {
  // До 07.12.2026 тут были «Переедут 1 200 → «sold»», «Сейчас: …» и «уже
  // там: …». Владелец попросил убрать: появляясь на каждый выбор статуса,
  // строки двигали окно, а число уже стоит на кнопке «Перенести N …».
  const { planText } = load();
  const t = plain(planText({ change: 1200, already: 30, missing: 4,
    from: [{ status: 'new', count: 700 }, { status: 'ban', count: 300 }, { status: '', count: 150 }, { status: 'x', count: 50 }] }, 'sold'));
  assert.equal(t.head, '');
  assert.equal(t.from, '');
  assert.equal(t.meta, '');
  assert.equal(t.canApply, true);
});

test('менять нечего — перенос запрещён', () => {
  const { planText } = load();
  const all = plain(planText({ change: 0, already: 37, missing: 0, from: [] }, 'sold'));
  assert.equal(all.head, 'Менять нечего — все найденные уже в «sold»');
  assert.equal(all.canApply, false);
  assert.equal(all.from, '');
  assert.equal(all.meta, '', '«уже там» при нуле переездов не дублируется');
  const none = plain(planText({ change: 0, already: 0, missing: 5, from: [] }, 'sold'));
  assert.equal(none.head, 'Менять нечего — ни одного аккаунта не нашлось (удалены или в корзине)');
  assert.equal(none.meta, '', 'причина уже в первой строке');
  assert.equal(none.canApply, false);
  assert.equal(planText(null, 'sold').canApply, false, 'нет расчёта — нечего применять');
});

test('итог переноса: группа, число, что не тронули и где отменить', () => {
  const { resultText } = load();
  assert.equal(
    resultText('valid', 'sold', 35, { change: 35, already: 2, missing: 0 }, false),
    'Перенесено в «sold»: 35 валидных (уже были там: 2). Отменить можно в «Журнале» над таблицей.'
  );
  assert.equal(
    resultText('invalid', 'dead_06_12', 1, { change: 1, already: 0, missing: 0 }, true),
    'Создан статус «dead_06_12», перенесено 1 невалидный. Отменить можно в «Журнале» над таблицей.'
  );
  assert.match(
    resultText('valid', 'sold', 8, { change: 10, already: 0, missing: 0 }, false),
    /успели измениться без нас: 2/
  );
});

test('подпись хода: «аккаунт / аккаунта / аккаунтов»', () => {
  const { accountsWord } = load();
  const cases = { 1: 'аккаунт', 2: 'аккаунта', 4: 'аккаунта', 5: 'аккаунтов', 11: 'аккаунтов', 12: 'аккаунтов',
    14: 'аккаунтов', 21: 'аккаунт', 22: 'аккаунта', 112: 'аккаунтов', 175: 'аккаунтов', 1001: 'аккаунт', 0: 'аккаунтов' };
  Object.keys(cases).forEach((n) => assert.equal(accountsWord(+n), cases[n], 'n=' + n));
});

test('счётчик итога не уходит в минус и не перелетает цель', () => {
  // Метка кадра браузера бывает РАНЬШЕ момента запуска счётчика: первый
  // кадр приходит с отрицательным «прошло». Старый расчёт давал на этом
  // кадре «-7» вместо 0 у сотни валидных (видно на снимке стенда 06.12.2026).
  const { countFrame } = load();
  assert.equal(typeof countFrame, 'function', 'расчёт кадра счётчика — чистая функция');
  assert.equal(countFrame(0, 100, -16, 600), 0, 'кадр «до начала» — исходное число');
  assert.equal(countFrame(0, 100, 0, 600), 0);
  assert.equal(countFrame(0, 100, 600, 600), 100);
  assert.equal(countFrame(0, 100, 5000, 600), 100, 'после конца — ровно цель');
  assert.equal(countFrame(50, 10, -30, 600), 50, 'вниз — тоже без вылета за край');
  assert.equal(countFrame(50, 10, 600, 600), 10);
  let prev = -1;
  for (let t = -50; t <= 700; t += 10) {
    const v = countFrame(0, 4198, t, 600);
    assert.ok(v >= prev && v >= 0 && v <= 4198, 't=' + t + ' → ' + v);
    prev = v;
  }
  assert.equal(countFrame(0, 7, 300, 0), 7, 'нулевая длительность — сразу цель');
});
