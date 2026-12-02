import assert from 'node:assert/strict';
import { test } from 'node:test';
import { isFilterActive, matchesDashboardFilter } from './filter';

const rows = [
  { id: 'empty', raw: null },
  { id: 'blank', raw: '' },
  { id: 'on', raw: '2026-02-28' },
  { id: 'after', raw: '2026-03-01' },
];

function matched(operator: string, value: unknown): string[] {
  return rows
    .filter((row) =>
      matchesDashboardFilter({
        raw: row.raw,
        fieldType: 'date',
        filter: { fieldId: 'day', operator, value },
      }),
    )
    .map((row) => row.id);
}

test('日期范围和大小比较排除空日期', () => {
  assert.deepEqual(matched('lte', ['2026-02-28']), ['on']);
  assert.deepEqual(matched('lt', ['2026-03-01']), ['on']);
  assert.deepEqual(matched('gte', ['2026-03-01']), ['after']);
  assert.deepEqual(matched('gt', ['2026-02-28']), ['after']);
  assert.deepEqual(matched('between', ['', '2026-02-28']), ['on']);
  assert.deepEqual(matched('between', ['2026-03-01', '']), ['after']);
  assert.deepEqual(matched('between', ['2026-02-01', '2026-02-28']), ['on']);
});

test('为空不为空和清空筛选保持原语义', () => {
  assert.deepEqual(matched('is_empty', []), ['empty', 'blank']);
  assert.deepEqual(matched('is_not_empty', []), ['on', 'after']);
  assert.equal(isFilterActive({ fieldId: 'day', operator: 'lte', value: [''] }), false);
  assert.deepEqual(matched('lte', ['']), ['empty', 'blank', 'on', 'after']);
  assert.deepEqual(matched('between', ['', '']), ['empty', 'blank', 'on', 'after']);
});
