/**
 * Время в журнале действий (assets/js/modules/action-journal.js).
 *
 * Запуск: node --test tests/action-journal.test.cjs
 *
 * Зачем: created_at пишется часами базы, а у базы свой пояс. На рабочей
 * панели 05.12.2026 база жила в UTC+2, браузер владельца — в UTC+7, и
 * журнал писал «сегодня в 06:27» про операцию, которая по часам владельца
 * была в 11:27. «N мин назад» при этом верное — оно считается от времени
 * базы (server_now) и от пояса не зависит. Часы на экране обязаны быть
 * часами человека.
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function logic() {
  const ctx = vm.createContext({ window: {}, console });
  vm.runInContext(fs.readFileSync('assets/js/modules/action-journal.js', 'utf8'), ctx);
  const api = ctx.window.DashboardActionJournal;
  assert.ok(api && api.logic, 'модуль должен отдавать window.DashboardActionJournal.logic');
  return api.logic;
}

/** «Настенное» время браузера как миллисекунды UTC (так считает модуль). */
function wall(y, mo, d, h, mi) {
  return Date.UTC(y, mo - 1, d, h, mi, 0);
}

test('часы — по поясу браузера, а не базы (база UTC+2, браузер UTC+7)', () => {
  const l = logic();
  // В базе 09:35, у человека 14:35; операция в 06:27 по базе = 11:27 у человека
  const s = l.formatWhen('2026-12-05 06:27:59', '2026-12-05 09:35:56', wall(2026, 12, 5, 14, 35));
  assert.equal(s, 'сегодня в 11:27');
});

test('«N мин назад» не зависит от пояса', () => {
  const l = logic();
  const s = l.formatWhen('2026-12-05 09:20:00', '2026-12-05 09:35:56', wall(2026, 12, 5, 14, 35));
  assert.equal(s, '15 мин назад');
});

test('«только что» — меньше минуты', () => {
  const l = logic();
  assert.equal(l.formatWhen('2026-12-05 09:35:30', '2026-12-05 09:35:56', wall(2026, 12, 5, 14, 35)), 'только что');
});

test('«вчера» считается по дате человека: у базы ещё вчера, у человека уже сегодня', () => {
  const l = logic();
  // База 23:10 4-го, у человека 04:10 5-го; операция 22:00 4-го по базе = 03:00 5-го у человека
  const s = l.formatWhen('2026-12-04 22:00:00', '2026-12-04 23:10:00', wall(2026, 12, 5, 4, 10));
  assert.equal(s, 'сегодня в 03:00');
});

test('вчера и раньше — дата', () => {
  const l = logic();
  const now = wall(2026, 12, 5, 14, 35);
  assert.equal(l.formatWhen('2026-12-04 10:00:00', '2026-12-05 09:35:56', now), 'вчера в 15:00');
  assert.equal(l.formatWhen('2026-12-01 10:00:00', '2026-12-05 09:35:56', now), '01.12 в 15:00');
  assert.equal(l.formatWhen('2025-11-01 10:00:00', '2026-12-05 09:35:56', now), '01.11.2025 в 15:00');
});

test('мелкий разнобой часов (секунды) не сдвигает время на экране', () => {
  const l = logic();
  // Часы браузера отстают от базы на 40 с — пояс тот же, сдвиг округляется до 0
  const s = l.formatWhen('2026-12-05 08:00:00', '2026-12-05 09:35:56', wall(2026, 12, 5, 9, 35) + 16 * 1000);
  assert.equal(s, 'сегодня в 08:00');
});

test('без времени базы — дата как записана', () => {
  const l = logic();
  assert.equal(l.formatWhen('2026-12-05 06:27:59', null, wall(2026, 12, 5, 14, 35)), '05.12.2026 в 06:27');
});
