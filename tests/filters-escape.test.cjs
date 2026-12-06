/**
 * Экранирование значений фильтров в чипах «Активные фильтры»
 * (assets/js/filters-modern.js, escapeHtml).
 *
 * Запуск: node --test tests/filters-escape.test.cjs
 *
 * Зачем (06.12.2026, разбор блока «Активные фильтры»). Чип статуса после
 * обновления таблицы собирается строкой, и значение из адреса страницы
 * встаёт В АТРИБУТ: data-status-value="…". Прежний escapeHtml делал
 * textContent → innerHTML, а браузер так экранирует только & < >, но НЕ
 * кавычки. Ссылка вида ?status[]=x" onmouseover="…" после снятия любого
 * другого фильтра давала чип с чужим обработчиком — на стенде код из ссылки
 * выполнился при наведении мыши (защита страницы его не остановила: в ней
 * разрешён 'unsafe-inline'). Сервер при первой отрисовке экранирует
 * правильно (e() в PHP), дыра была только в перерисовке скриптом.
 *
 * Тест гоняет функцию из файла как есть, с подставным document, который
 * ведёт себя как браузер (innerHTML экранирует только & < >): на старой
 * версии он красный.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function loadEscape() {
  const src = fs.readFileSync('assets/js/filters-modern.js', 'utf8');
  const m = src.match(/function escapeHtml\(str\) \{[\s\S]*?\n\}/);
  assert.ok(m, 'в filters-modern.js должна быть function escapeHtml(str)');
  // Как браузер: textContent → innerHTML экранирует только & < >
  const document = {
    createElement() {
      let t = '';
      return {
        set textContent(v) { t = String(v); },
        get innerHTML() { return t.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); }
      };
    }
  };
  const ctx = vm.createContext({ document });
  vm.runInContext(m[0] + '\nthis.escapeHtml = escapeHtml;', ctx);
  return ctx.escapeHtml;
}

test('кавычки экранируются — значение не может выйти из атрибута', () => {
  const esc = loadEscape();
  const out = esc('x" onmouseover="alert(1)');
  assert.ok(!out.includes('"'), 'двойная кавычка осталась: ' + out);
  assert.ok(!esc("x' onmouseover='a").includes("'"), 'одинарная кавычка осталась');
});

test('& < > экранируются, обычный текст не портится', () => {
  const esc = loadEscape();
  assert.equal(esc('<b>&</b>'), '&lt;b&gt;&amp;&lt;/b&gt;');
  assert.equal(esc('1_day_eu'), '1_day_eu');
  assert.equal(esc('Активен'), 'Активен');
});

test('пустые значения — пустая строка', () => {
  const esc = loadEscape();
  assert.equal(esc(null), '');
  assert.equal(esc(undefined), '');
  assert.equal(esc(0), '0');
});
