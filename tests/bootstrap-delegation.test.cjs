/**
 * Bootstrap не перебирает всю страницу на каждый щелчок и каждую клавишу
 * (assets/vendor/bootstrap/bootstrap.bundle.min.js, обработчик «делегирования»).
 *
 * Запуск: node --test tests/bootstrap-delegation.test.cjs
 *
 * Жалоба владельца (07.12.2026): при отметке и переносе 200 аккаунтов «клики
 * долго, микрофризы». После разбора таблицы и обоев каждый щелчок на живой
 * панели всё ещё стоил ~20 мс работы скрипта. Профиль на стенде (30 щелчков
 * по пустому месту страницы): 406 мс — `querySelectorAll`, вызванный из
 * обработчика делегирования Bootstrap 5.3.3. Bootstrap вешает на document
 * десяток своих обработчиков «щелчок по [data-bs-toggle=…]», и КАЖДЫЙ на
 * КАЖДОЕ событие сначала собирает список всех подходящих элементов страницы
 * (`element.querySelectorAll(selector)`), а потом ищет в нём цель и её
 * предков. Цена растёт с размером страницы — на главной это 17–24 тысячи
 * элементов; на проде щелчок стоил 14–18 мс, клавиша — 3–4 мс. В последней версии Bootstrap (5.3.9, js/src/dom/event-handler.js)
 * код тот же, обновление не помогает.
 *
 * Правка: идём от цели вверх до элемента с обработчиком и спрашиваем у
 * каждого предка `matches(selector)`. Смысл тот же: срабатывает ближайший к
 * цели подходящий предок, сам элемент с обработчиком не в счёт (его нет и в
 * результате `querySelectorAll`), текстовые узлы пропускаются.
 *
 * Тест берёт настоящую функцию из файла Bootstrap и гоняет её на поддельных
 * узлах. Поведенческие проверки проходят и на старом коде — так видно, что
 * смысл не поменялся; проверка «не перебирает страницу» на старом коде падает.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const ROOT = path.join(__dirname, '..');
const FILE = path.join(ROOT, 'assets/vendor/bootstrap/bootstrap.bundle.min.js');
const SRC = fs.readFileSync(FILE, 'utf8');

/**
 * Вырезает из файла Bootstrap фабрику обработчика делегирования:
 * `function(t,e,i){return function n(s){…}}` — та, что стоит в
 * `u=o?<фабрика>(t,i,r):…` внутри addHandler.
 */
function extractFactory(src) {
  const start = src.indexOf('u=o?function(t,e,i){return function n(s){');
  assert.ok(start !== -1, 'фабрика делегирования на месте (u=o?function(t,e,i){…)');
  const from = start + 'u=o?'.length;
  const end = src.indexOf('}(t,i,r):function(t,e){', from);
  assert.ok(end !== -1, 'конец фабрики найден');
  return src.slice(from, end + 1);
}

function load(src) {
  const calls = { off: [] };
  const context = {
    // P — hydrateObj Bootstrap: дописывает поля в событие
    P: (obj, extra) => Object.assign(obj, extra),
    N: { off: (...a) => calls.off.push(a) },
  };
  const factory = vm.runInNewContext('(' + extractFactory(src) + ')', context);
  return { factory, calls };
}

/** Поддельное дерево: корень (document), в нём узлы с набором «селекторов». */
function tree() {
  const qsa = [];
  const all = [];
  const root = {
    nodeType: 9, parentNode: null, name: 'root',
    querySelectorAll(sel) {
      qsa.push(sel);
      return all.filter((n) => n.nodeType === 1 && n.sels.has(sel));
    },
  };
  function node(name, parent, sels, nodeType) {
    const n = {
      name, parentNode: parent, nodeType: nodeType || 1, sels: new Set(sels || []),
      matches(sel) { return this.sels.has(sel); },
    };
    all.push(n);
    return n;
  }
  return { root, node, qsa };
}

const SEL = '[data-bs-toggle="modal"]';

function run(src, build) {
  const { factory, calls } = load(src);
  const t = tree();
  const nodes = build(t);
  const seen = [];
  const handler = function (ev) { seen.push({ self: this, ev }); return 'handled'; };
  const listener = factory(t.root, SEL, handler);
  return { t, nodes, seen, calls, listener, handler };
}

test('срабатывает ближайший к цели подходящий предок, с delegateTarget', () => {
  const r = run(SRC, ({ root, node }) => {
    const outer = node('outer', root, [SEL]);
    const btn = node('btn', outer, [SEL]);
    const icon = node('icon', btn, []);
    return { outer, btn, icon };
  });
  const ev = { target: r.nodes.icon, type: 'click' };
  const out = r.listener.call(r.t.root, ev);
  assert.equal(out, 'handled');
  assert.equal(r.seen.length, 1, 'обработчик зовётся один раз');
  assert.equal(r.seen[0].self, r.nodes.btn, 'this — ближайший подходящий предок, а не внешний');
  assert.equal(ev.delegateTarget, r.nodes.btn);
});

test('цель без подходящих предков — обработчик не зовётся', () => {
  const r = run(SRC, ({ root, node }) => {
    const row = node('row', root, ['tr']);
    const cell = node('cell', row, []);
    return { cell };
  });
  const out = r.listener.call(r.t.root, { target: r.nodes.cell, type: 'click' });
  assert.equal(out, undefined);
  assert.equal(r.seen.length, 0);
});

test('сам элемент с обработчиком не в счёт, выше него не идём', () => {
  // Обработчик висит на panel (как Bootstrap вешает на элемент компонента).
  const { factory } = load(SRC);
  const t = tree();
  const top = t.node('top', t.root, [SEL]);
  const panel = t.node('panel', top, [SEL]);
  // querySelectorAll на элементе — только его потомки
  panel.querySelectorAll = (sel) => [];
  const inner = t.node('inner', panel, []);
  const seen = [];
  const listener = factory(panel, SEL, function () { seen.push(this); });
  listener.call(panel, { target: inner, type: 'click' });
  assert.equal(seen.length, 0, 'ни panel, ни top не подходят: panel — сам владелец, top — снаружи');
});

test('текстовый узел-цель пропускается, срабатывает его родитель', () => {
  const r = run(SRC, ({ root, node }) => {
    const btn = node('btn', root, [SEL]);
    const text = node('#text', btn, [], 3);
    text.matches = () => { throw new Error('у текстового узла нет matches'); };
    return { btn, text };
  });
  r.listener.call(r.t.root, { target: r.nodes.text, type: 'click' });
  assert.equal(r.seen.length, 1);
  assert.equal(r.seen[0].self, r.nodes.btn);
});

test('одноразовый обработчик снимается после срабатывания', () => {
  const r = run(SRC, ({ root, node }) => ({ btn: node('btn', root, [SEL]) }));
  r.listener.oneOff = true;
  r.listener.call(r.t.root, { target: r.nodes.btn, type: 'click' });
  assert.equal(r.calls.off.length, 1);
  assert.equal(r.calls.off[0][0], r.t.root);
  assert.equal(r.calls.off[0][1], 'click');
  assert.equal(r.calls.off[0][2], SEL);
  assert.equal(r.calls.off[0][3], r.handler);
});

test('на событие НЕ собирается список всех подходящих элементов страницы', () => {
  const r = run(SRC, ({ root, node }) => {
    const row = node('row', root, []);
    return { cell: node('cell', row, []) };
  });
  for (let i = 0; i < 5; i++) r.listener.call(r.t.root, { target: r.nodes.cell, type: 'click' });
  assert.deepEqual(r.t.qsa, [],
    'querySelectorAll по всей странице на каждое событие — 14–18 мс на щелчок на проде');
});

test('у правки в файле Bootstrap есть пояснение', () => {
  const head = SRC.slice(0, 2000);
  assert.match(head, /Bootstrap v5\.3\.3/);
  assert.match(head, /tests\/bootstrap-delegation\.test\.cjs/,
    'в шапке файла сказано, что он поправлен и где это стережётся — иначе обновление молча вернёт старое');
});

test('файл Bootstrap подключается с номером версии, иначе браузер и Cloudflare отдадут старый', () => {
  const pages = ['templates/dashboard.php', 'templates/favorites.php', 'templates/trash.php',
    'admin_logs.php', 'history.php', 'view.php'];
  let found = 0;
  for (const p of pages) {
    const html = fs.readFileSync(path.join(ROOT, p), 'utf8');
    const tags = html.match(/<script[^>]*bootstrap\.bundle\.min\.js[^>]*>/g) || [];
    for (const tag of tags) {
      found++;
      assert.match(tag, /bootstrap\.bundle\.min\.js\?v=<\?=/, p + ': ' + tag);
    }
  }
  assert.ok(found >= 6, 'страниц с Bootstrap найдено ' + found);
});
