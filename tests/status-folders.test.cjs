/**
 * Папки статусов в браузере (assets/js/modules/status-folders.js) — чистая
 * логика: раскладка колонки, правки папок, группы для выбора статуса — и
 * заголовок «где я» с папками (viewTitle в assets/js/modules/sidebar.js).
 *
 * Запуск: node --test tests/status-folders.test.cjs
 *
 * Зачем: колонку при загрузке раскладывает сервер (SidebarModel::folderLayout),
 * а после правки папок — браузер. Разойдутся правила — после первой же правки
 * статусы перепрыгнут. Поэтому случаи раскладки и заголовка общие с
 * tests/test_sidebar_model.php: tests/fixtures/status_folders_layout.json.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function load(file) {
  const ctx = vm.createContext({ window: {}, console });
  vm.runInContext(fs.readFileSync(file, 'utf8'), ctx);
  return ctx.window;
}

const folders = () => load('assets/js/modules/status-folders.js').DashboardStatusFolders;
const logic = () => folders().logic;
const plain = (o) => JSON.parse(JSON.stringify(o));
const fx = JSON.parse(fs.readFileSync('tests/fixtures/status_folders_layout.json', 'utf8'));

test('модуль отдаёт get / change / suggest / logic', () => {
  const api = folders();
  for (const k of ['get', 'change', 'suggest', 'folderOf']) assert.equal(typeof api[k], 'function', k);
  assert.equal(api.SMALL_ID, '__small__');
});

test('раскладка: те же случаи, что у сервера', () => {
  const l = logic();
  for (const c of fx.layout) {
    const rows = c.rows.map(([name, count]) => ({ name, count }));
    const got = l.layout(rows, c.folders, c.open, c.small);
    const shaped = {
      folders: got.folders.map((f) => ({ id: f.id, name: f.name, count: f.count, rows: f.rows, open: f.open })),
      loose: got.loose,
      small: got.small ? { count: got.small.count, rows: got.small.rows, open: got.small.open } : null,
    };
    assert.deepEqual(plain(shaped), c.want, c.name);
  }
});

test('раскладка: мусор не роняет', () => {
  const l = logic();
  const got = plain(l.layout(null, 'x', null, true));
  assert.deepEqual(got, { folders: [], loose: [], small: null });
  const g2 = plain(l.layout([{ name: 'a', count: 'x' }, { name: 'b', count: 1 }], [{ id: 1, name: 'N' }, null], [], true));
  assert.deepEqual(g2.loose, [], 'число «x» — ноль, это тоже мелкий');
  assert.deepEqual(g2.small.rows, ['a', 'b']);
});

test('заголовок «где я» с папками: те же случаи, что у сервера', () => {
  const sb = load('assets/js/modules/sidebar.js').DashboardSidebar.logic;
  const t = fx.title;
  for (const [st, empty, title, count] of t.cases) {
    assert.deepEqual(plain(sb.viewTitle(st, empty, t.byStatus, t.total, t.groups)), { title, count }, JSON.stringify(st));
  }
  assert.deepEqual(plain(sb.viewTitle(['a', 'b'], false, { a: 1, b: 2 }, 3, null)), { title: 'a, b', count: 3 }, 'без папок — как раньше');
});

test('имя папки: чистка и проверки как на сервере', () => {
  const l = logic();
  assert.equal(l.cleanName('  Мои\t\tфермы \n'), 'Мои фермы');
  assert.equal(l.cleanName('a\u0000b\u001Fc'), 'abc');
  const f = [{ id: 'a', name: 'Фермы', statuses: [] }];
  assert.equal(l.nameProblem(f, ''), 'Пустое имя');
  assert.equal(l.nameProblem(f, 'ФЕРМЫ'), 'Папка «ФЕРМЫ» уже есть');
  assert.equal(l.nameProblem(f, 'ФЕРМЫ', 'a'), null, 'своё имя при переименовании — можно');
  assert.equal(l.nameProblem(f, 'ж'.repeat(40)), null);
  assert.match(l.nameProblem(f, 'ж'.repeat(41)), /длиннее 40/);
});

test('правки: переложить, вынуть, новая, переименовать, удалить, сдвинуть', () => {
  const l = logic();
  const base = [
    { id: 'a', name: 'A', statuses: ['x', 'y'] },
    { id: 'b', name: 'B', statuses: ['z'] },
  ];
  assert.deepEqual(plain(l.moveStatuses(base, ['x'], 'b')), [
    { id: 'a', name: 'A', statuses: ['y'] },
    { id: 'b', name: 'B', statuses: ['z', 'x'] },
  ], 'статус уходит из старой папки и встаёт в конец новой');
  assert.deepEqual(plain(l.moveStatuses(base, 'z', null))[1].statuses, [], 'null — вынуть из папок');
  assert.deepEqual(plain(base)[0].statuses, ['x', 'y'], 'исходный список не меняется');

  const added = l.addFolder(base, '  Новая ', ['y', 'q'], 'n1');
  assert.equal(added.id, 'n1');
  assert.deepEqual(plain(added.folders), [
    { id: 'a', name: 'A', statuses: ['x'] },
    { id: 'b', name: 'B', statuses: ['z'] },
    { id: 'n1', name: 'Новая', statuses: ['y', 'q'] },
  ]);
  assert.match(l.addFolder(base, 'C').id, /^[a-z0-9_-]{1,32}$/, 'без id — выдаётся годный');

  assert.equal(plain(l.renameFolder(base, 'b', ' Бэ '))[1].name, 'Бэ');
  assert.deepEqual(plain(l.removeFolder(base, 'a')).map((f) => f.id), ['b']);
  assert.deepEqual(plain(l.moveFolder(base, 'b', -1)).map((f) => f.id), ['b', 'a']);
  assert.deepEqual(plain(l.moveFolder(base, 'a', -1)).map((f) => f.id), ['a', 'b'], 'выше первой — некуда');
  assert.deepEqual(plain(l.moveFolder(base, 'b', 1)).map((f) => f.id), ['a', 'b'], 'ниже последней — некуда');
  assert.equal(l.folderOf(base, 'z'), 'b');
  assert.equal(l.folderOf(base, 'нет'), null);
});

test('новый id не повторяет существующие', () => {
  const l = logic();
  let i = 0;
  const seq = [0.5, 0.5, 0.25];
  const rnd = () => seq[i++ % seq.length];
  const first = l.newId([], rnd);
  i = 0;
  const second = l.newId([{ id: first, name: 'x', statuses: [] }], rnd);
  assert.notEqual(first, second);
  assert.match(second, /^[a-z0-9_-]{1,32}$/);
});

test('принять предложение: новые папки и «добавить в существующую»', () => {
  const l = logic();
  const base = [{ id: 'mine', name: 'Setup', statuses: ['setup_1'] }];
  let n = 0;
  const rnd = () => (++n) / 1000;
  const out = plain(l.applySuggestion(base, [
    { name: 'setup', statuses: ['setup_2'], folder_id: 'mine' },
    { name: 'farm', statuses: ['farm_1', 'farm_2'], folder_id: null },
    { name: 'SETUP', statuses: ['setup_3'], folder_id: null },
    { name: '', statuses: ['x_1', 'x_2'] },
    { name: 'empty', statuses: [] },
  ], rnd));
  assert.equal(out.length, 2, JSON.stringify(out));
  assert.deepEqual(out[0], { id: 'mine', name: 'Setup', statuses: ['setup_1', 'setup_2', 'setup_3'] },
    'по folder_id и по совпадению имени без учёта регистра — в существующую');
  assert.equal(out[1].name, 'farm');
  assert.deepEqual(out[1].statuses, ['farm_1', 'farm_2']);
});

test('группы для выбора статуса: папки по порядку, потом остальные', () => {
  const l = logic();
  const f = [
    { id: 'b', name: 'B', statuses: ['z'] },
    { id: 'a', name: 'A', statuses: ['x', 'y'] },
    { id: 'e', name: 'Пустая', statuses: ['gone'] },
  ];
  assert.deepEqual(plain(l.pickerGroups(['y', 'q', 'x', 'z'], f)), [
    { name: 'B', id: 'b', statuses: ['z'] },
    { name: 'A', id: 'a', statuses: ['y', 'x'] },
    { name: null, id: null, statuses: ['q'] },
  ]);
  assert.deepEqual(plain(l.pickerGroups(['q'], [])), [{ name: null, id: null, statuses: ['q'] }]);
  assert.deepEqual(plain(l.pickerGroups([], f)), []);
});

test('раскрытые папки из cookie: только годные id', () => {
  const l = logic();
  assert.deepEqual(plain(l.openIdsFromCookie('a1,__small__,BAD,,x y,ok-2')), ['a1', '__small__', 'ok-2']);
  assert.deepEqual(plain(l.openIdsFromCookie(undefined)), []);
});

// ── Своя карточка на папку ──────────────────────────────────────────────
// Карточка хранит папку {id, name} и снимок её статусов на момент создания.
// Считает и фильтрует по ТЕКУЩИМ статусам папки: положили статус в папку —
// он попал в карточку сам. Папку удалили или опустошили — снимок: пустой
// список статусов у фильтра значит «статус не важен», и карточка вдруг
// стала бы считать всю таблицу.
test('карточка на папку: текущие статусы папки, иначе снимок', () => {
  const l = logic();
  const f = [{ id: 'farm', name: 'Фермы', statuses: ['farm_1', 'farm_2', 'farm_4'] }, { id: 'none', name: 'Пустая', statuses: [] }];
  const snap = ['farm_1', 'farm_2'];
  assert.deepEqual(plain(l.cardStatuses({ status: snap, status_folder: { id: 'farm', name: 'Фермы' } }, f)), ['farm_1', 'farm_2', 'farm_4']);
  assert.deepEqual(plain(l.cardStatuses({ status: snap, status_folder: { id: 'gone', name: 'Удалённая' } }, f)), snap, 'папку удалили — снимок');
  assert.deepEqual(plain(l.cardStatuses({ status: snap, status_folder: { id: 'none', name: 'Пустая' } }, f)), snap, 'папка пуста — снимок, а не «вся таблица»');
  assert.deepEqual(plain(l.cardStatuses({ status: snap }, f)), snap, 'без папки — как было');
  assert.deepEqual(plain(l.cardStatuses({ status: 'used' }, f)), ['used'], 'старая карточка со строкой');
  assert.deepEqual(plain(l.cardStatuses({}, f)), []);
  assert.deepEqual(plain(l.cardStatuses(null, f)), []);
  assert.deepEqual(plain(l.cardStatuses({ status: snap, status_folder: 'farm' }, f)), snap, 'мусор в status_folder не роняет');
});

test('карточка на папку: какая папка отмечена ровно (подпись «следит за папкой»)', () => {
  const l = logic();
  const f = [{ id: 'farm', name: 'Фермы', statuses: ['farm_1', 'farm_2'] }, { id: 'k', name: 'Кинги', statuses: ['king'] }];
  assert.equal(l.folderMatching(['farm_2', 'farm_1'], f), 'farm');
  assert.equal(l.folderMatching(['farm_1'], f), null);
  assert.equal(l.folderMatching(['farm_1', 'farm_2', 'king'], f), null);
  assert.equal(l.folderMatching([], f), null);
  // В списке галочек только статусы, где есть аккаунты: farm_2 сейчас пуст —
  // отмеченный farm_1 и есть «вся папка»
  assert.equal(l.folderMatching(['farm_1'], f, ['farm_1', 'king']), 'farm');
  assert.equal(l.folderMatching(['farm_1'], f, ['farm_1', 'farm_2']), null);
});
