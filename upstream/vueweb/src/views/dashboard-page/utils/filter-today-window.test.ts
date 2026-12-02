import assert from 'node:assert/strict';
import { test } from 'node:test';
import { matchesDashboardFilter } from './filter';

const dawn = new Date(Date.UTC(2026, 10, 8, 17, 30, 0));
const rows = [
  { id: 'yesterday-end', raw: '2026-11-08 23:59:59' },
  { id: 'today-start', raw: '2026-11-09 00:00:00' },
  { id: 'today-end', raw: '2026-11-09 23:59:59' },
  { id: 'tomorrow-start', raw: '2026-11-10 00:00:00' },
  { id: 'z-today', raw: '2026-11-08T16:00:00Z' },
  { id: 'z-yesterday', raw: '2026-11-08T15:59:59Z' },
  { id: 'offset-today', raw: '2026-11-09T00:00:00+08:00' },
  { id: 'empty', raw: null },
];

function matched(operator: string): string[] {
  return rows
    .filter((row) =>
      matchesDashboardFilter({
        raw: row.raw,
        fieldType: 'datetime',
        filter: { fieldId: 'day', operator },
        now: dawn,
      }),
    )
    .map((row) => row.id);
}

test('上海凌晨且UTC仍是前一天时，今天昨天按业务日归属', () => {
  assert.equal(dawn.toISOString(), '2026-11-08T17:30:00.000Z');
  assert.deepEqual(matched('today'), ['today-start', 'today-end', 'z-today', 'offset-today']);
  assert.deepEqual(matched('yesterday'), ['yesterday-end', 'z-yesterday']);
});

test('四个自然日边界和空日期', () => {
  const boundaries = ['yesterday-end', 'today-start', 'today-end', 'tomorrow-start', 'empty'];
  const today = matched('today').filter((id) => boundaries.includes(id));
  const yesterday = matched('yesterday').filter((id) => boundaries.includes(id));
  assert.deepEqual(today, ['today-start', 'today-end']);
  assert.deepEqual(yesterday, ['yesterday-end']);
  assert.equal(matched('today').includes('empty'), false);
  assert.equal(matched('yesterday').includes('empty'), false);
  assert.equal(matched('today').includes('tomorrow-start'), false);
  assert.equal(matched('yesterday').includes('today-start'), false);
});
