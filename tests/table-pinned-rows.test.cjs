/**
 * Закреплённые ячейки залипают только у строк рядом с экраном
 * (assets/js/modules/table-pinned-rows.js + правило в core-tables.css).
 *
 * Запуск: node --test tests/table-pinned-rows.test.cjs
 *
 * Жалоба владельца (07.12.2026): при отметке 200 аккаунтов и смене статуса
 * «клики долго работают, сайт тупит, микрофризы». Замер на стенде (200 строк,
 * 176 колонок, как на проде): каждая залипающая ячейка (галочка слева,
 * «Открыть» справа) внутри прокручиваемой вбок таблицы — отдельный слой у
 * браузера, 446 слоёв на страницу. На каждое наведение, щелчок и прокрутку
 * браузер заново раскладывает их по слоям: 4 щелчка — 483–534 мс только на
 * эту раскладку, 20 движений мыши — 433–446 мс. Строкам далеко за экраном
 * залипание не нужно — их не видно. С пометкой «далеко» слоёв 68,
 * раскладка на тех же щелчках 101–106 мс, на наведении 94–98 мс.
 *
 * Тест стережёт:
 *   1) пока наблюдатель не ответил, всё залипает как раньше — ни одна строка
 *      не теряет закрепление «на всякий случай»;
 *   2) строка за экраном получает is-far, вернувшаяся — теряет;
 *   3) новые строки (обновление таблицы, виртуализация) наблюдаются, ушедшие
 *      забываются и не уносят is-far с собой;
 *   4) без IntersectionObserver модуль ничего не ломает;
 *   5) в стилях есть правило, снимающее залипание с is-far, и оно сильнее
 *      телефонного `position: sticky !important`;
 *   6) запас дотягивается и за край рамки таблицы (scrollMargin), а браузер
 *      без этого умения не получает пометок вовсе.
 *
 * Про п. 6. Таблица прокручивается внутри своей рамки (max-height у
 * .table-wrap), а запас вокруг экрана (rootMargin) рамка обрезает: на стенде
 * 07.12.2026 строки сразу под краем рамки (верх 816 при экране 900) ходили с
 * is-far, «близкими» были только 9 видимых. При прокрутке рамки новая строка
 * закреплялась лишь кадром позже — у сдвинутой вбок таблицы галочка мелькала
 * не на месте. scrollMargin растягивает и обрезку рамки.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const SRC = path.join(__dirname, '../assets/js/modules/table-pinned-rows.js');
const CSS = path.join(__dirname, '../assets/css/core-tables.css');

class Row {
  constructor(id) {
    this.nodeName = 'TR';
    this.id = id;
    const cls = new Set();
    this.cls = cls;
    this.classList = {
      toggle(c, on) { if (on === undefined) on = !cls.has(c); if (on) cls.add(c); else cls.delete(c); return on; },
      add(c) { cls.add(c); },
      remove(c) { cls.delete(c); },
      contains(c) { return cls.has(c); },
    };
  }
}

function fixture(opts) {
  const withIO = !opts || opts.withIO !== false;
  const withScrollMargin = !opts || opts.scrollMargin !== false;
  const rows = [new Row(1), new Row(2), new Row(3)];
  const body = { rows };
  const table = { tBodies: [body] };
  const observed = new Set();
  const state = { io: 0, ioCb: null, ioOpts: null, moCb: null, moTarget: null, moOpts: null };
  class IO {
    constructor(cb, o) { state.io++; state.ioCb = cb; state.ioOpts = o; }
    observe(t) { observed.add(t); }
    unobserve(t) { observed.delete(t); }
    disconnect() { observed.clear(); }
  }
  if (withScrollMargin) Object.defineProperty(IO.prototype, 'scrollMargin', { get() { return '0px'; } });
  class MO {
    constructor(cb) { state.moCb = cb; }
    observe(t, o) { state.moTarget = t; state.moOpts = o; }
    disconnect() {}
  }
  const window = {};
  const ctx = {
    window,
    document: { getElementById: (id) => (id === 'accountsTable' ? table : null) },
    MutationObserver: MO,
  };
  if (withIO) { ctx.IntersectionObserver = IO; window.IntersectionObserver = IO; }
  vm.runInNewContext(fs.readFileSync(SRC, 'utf8'), ctx);
  const api = window.DashboardPinnedRows;
  assert.ok(api && typeof api.init === 'function', 'нужен window.DashboardPinnedRows.init');
  return {
    api, rows, body, observed, state,
    report(pairs) { state.ioCb(pairs.map(([t, on]) => ({ target: t, isIntersecting: on }))); },
    mutate(added, removed) { state.moCb([{ addedNodes: added || [], removedNodes: removed || [] }]); },
  };
}

test('пока наблюдатель не ответил, все строки залипают как раньше', () => {
  const f = fixture();
  f.api.init();
  assert.equal(f.state.io, 1);
  for (const r of f.rows) {
    assert.ok(f.observed.has(r), 'каждая строка под наблюдением');
    assert.equal(r.classList.contains('is-far'), false, 'без ответа наблюдателя строка остаётся закреплённой');
  }
  // запас по высоте — чтобы строка успела закрепиться до появления на экране
  const m = /^(\d+)px/.exec(String(f.state.ioOpts && f.state.ioOpts.rootMargin));
  assert.ok(m && Number(m[1]) >= 600, 'запас сверху/снизу не меньше 600px: ' + (f.state.ioOpts && f.state.ioOpts.rootMargin));
  const sm = /^(\d+)px/.exec(String(f.state.ioOpts && f.state.ioOpts.scrollMargin));
  assert.ok(sm && Number(sm[1]) >= 600,
    'тот же запас за краем рамки таблицы (scrollMargin), иначе рамка его обрезает: ' + (f.state.ioOpts && f.state.ioOpts.scrollMargin));
  assert.equal(f.state.moTarget, f.body, 'следим за самим tbody');
  assert.equal(f.state.moOpts && f.state.moOpts.childList, true);
});

test('строка за экраном теряет залипание, вернувшаяся — получает обратно', () => {
  const f = fixture();
  f.api.init();
  f.report([[f.rows[0], true], [f.rows[1], true], [f.rows[2], false]]);
  assert.deepEqual(f.rows.map((r) => r.classList.contains('is-far')), [false, false, true]);
  f.report([[f.rows[2], true], [f.rows[0], false]]);
  assert.deepEqual(f.rows.map((r) => r.classList.contains('is-far')), [true, false, false]);
});

test('новые строки наблюдаются, ушедшие забываются и не уносят is-far', () => {
  const f = fixture();
  f.api.init();
  f.report([[f.rows[2], false]]);
  const fresh = new Row(4);
  const notRow = { nodeName: '#text' };
  f.mutate([fresh, notRow], [f.rows[2]]);
  assert.ok(f.observed.has(fresh), 'новая строка под наблюдением');
  assert.equal(f.observed.has(f.rows[2]), false, 'убранная строка снята с наблюдения');
  assert.equal(f.rows[2].classList.contains('is-far'), false,
    'виртуализация возвращает ту же строку обратно — она должна прийти закреплённой');
});

test('повторный init не заводит второй наблюдатель', () => {
  const f = fixture();
  f.api.init();
  f.api.init();
  assert.equal(f.state.io, 1);
});

test('без IntersectionObserver модуль молчит и ничего не ломает', () => {
  const f = fixture({ withIO: false });
  assert.doesNotThrow(() => f.api.init());
  for (const r of f.rows) assert.equal(r.classList.contains('is-far'), false);
});

test('браузер без scrollMargin не получает пометок: всё залипает как раньше', () => {
  const f = fixture({ scrollMargin: false });
  f.api.init();
  assert.equal(f.state.io, 0, 'без запаса за краем рамки строка под её краем закреплялась бы с опозданием на кадр');
  for (const r of f.rows) assert.equal(r.classList.contains('is-far'), false);
});

test('в стилях is-far снимает залипание с галочки, «Открыть» и номера', () => {
  const css = fs.readFileSync(CSS, 'utf8');
  for (const cell of ['ac-cell--checkbox', 'ac-cell--actions', 'ac-cell--id']) {
    const re = new RegExp('#accountsTable\\s+tbody\\s+tr\\.is-far\\s*>\\s*td\\.' + cell + '[^{]*\\{[^}]*position:\\s*static\\s*!important', 's');
    const sel = new RegExp('#accountsTable\\s+tbody\\s+tr\\.is-far\\s*>\\s*td\\.' + cell + '\\b');
    assert.ok(sel.test(css), 'нет правила для ' + cell);
    // правило с position: static !important стоит в том же блоке
    const block = css.slice(css.search(sel));
    assert.ok(re.test(block), 'у ' + cell + ' в строке is-far должно быть position: static !important');
  }
});
