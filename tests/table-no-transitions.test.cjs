/**
 * Внутри таблицы аккаунтов ничего не «перетекает» плавно
 * (assets/css/core-tables.css, правило у закреплённых ячеек).
 *
 * Запуск: node --test tests/table-no-transitions.test.cjs
 *
 * Жалоба владельца (07.12.2026): при отметке и переносе 200 аккаунтов
 * «клики долго работают, микрофризы». Таблица у браузера — один большой
 * холст: любая плавная смена цвета внутри неё перерисовывает его целиком
 * на КАЖДОМ кадре перехода. Галочка строки плавно заливалась 0,14–0,24 с —
 * это ~15 полных перерисовок таблицы на один щелчок; «Выбрать все» запускало
 * то же самое у 200 галочек сразу; кнопки всплывающей панельки ячейки
 * плавно меняли цвет под курсором — то же на каждом движении мыши.
 * Замер на стенде (200 строк, 21 видимая колонка, 1707×1100, плотность 2):
 *   4 щелчка по строкам — 729 → 177–200 мс работы браузера;
 *   «Выбрать все»       — 318 → 59–70 мс;
 *   проводка мыши        — 500–602 → 137–163 мс.
 * Переходы, найденные перебором computed-стилей внутри таблицы: галочки
 * (строк и «Выбрать все»), полоска статуса у ячейки галочки, звёздочка,
 * «Открыть», ссылки-значения, кнопки панельки. Все они меняются теперь
 * мгновенно — цвета и состояния те же.
 *
 * !important нужен: core-theme.css задаёт переход кнопкам (.btn) и полям
 * ввода (редактор в ячейке) с !important.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.join(__dirname, '..');
const css = fs.readFileSync(path.join(ROOT, 'assets/css/core-tables.css'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');

function rulesWith(re) {
  const out = [];
  const rx = /([^{}]+)\{([^{}]*)\}/g;
  let m;
  while ((m = rx.exec(css))) {
    if (re.test(m[2])) out.push({ selectors: m[1].split(',').map((s) => s.trim()), body: m[2] });
  }
  return out;
}

test('в строках таблицы переходы выключены — у всего, что внутри', () => {
  const calm = rulesWith(/transition\s*:\s*none\s*!important/);
  const sels = calm.flatMap((r) => r.selectors);
  assert.ok(sels.includes('#accountsTable tbody *'),
    'нужно правило «#accountsTable tbody * { transition: none !important }», есть: ' + JSON.stringify(sels));
});

test('галочка «Выбрать все» в шапке — тоже без перехода', () => {
  const sels = rulesWith(/transition\s*:\s*none\s*!important/).flatMap((r) => r.selectors);
  assert.ok(sels.some((s) => /^#accountsTable thead\b.*(input|form-check-input|#selectAll)/.test(s)),
    'одним щелчком она отмечает 200 строк, её переход — ещё один кадр перерисовки: ' + JSON.stringify(sels));
});

test('правило не перебивает ничего важного: анимации (крутилка сохранения) остаются', () => {
  const calm = rulesWith(/transition\s*:\s*none\s*!important/).filter((r) => r.selectors.includes('#accountsTable tbody *'));
  for (const r of calm) {
    assert.doesNotMatch(r.body, /animation\s*:/, 'анимации внутри таблицы (fa-spin при сохранении) нужны — их не гасим');
  }
});
