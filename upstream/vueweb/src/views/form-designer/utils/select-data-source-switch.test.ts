import assert from 'node:assert/strict';
import { test } from 'node:test';
import { selectDataSettingsClearedOnSourceChange } from './select-data-source-switch';

test('switching source drops a sort field that belongs to the previous source', () => {
  const next = {
    sourceFormName: '薪酬核算-虚构-183314',
    sortField: '客户名称',
    sortOrder: 'desc',
    filters: [{ sourceDisplayPath: '客户名称' }],
    mappingRules: [{ sourceDisplayPath: '客户来源' }],
    ...selectDataSettingsClearedOnSourceChange(),
  };

  assert.equal(next.sourceFormName, '薪酬核算-虚构-183314');
  assert.equal(next.sortField, '');
  assert.equal(next.sortOrder, 'asc');
  assert.deepEqual(next.filters, []);
  assert.deepEqual(next.mappingRules, []);
});
