import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  dedupeUnionResultFieldsByKey,
  nodeConfigToNormRows,
  unionMapsKeyedByOutputKey,
  unionMapsKeyedByRowId,
} from './unionNodeConfig';

describe('union empty result column name', () => {
  it('keeps an empty result key and restores mappings from branch_fields', () => {
    const rows = nodeConfigToNormRows(
      {
        result_fields: [
          { id: 'title', key: '', branch_fields: ['field_2', 'field_2'] },
          { id: 'num', key: 'D28_NUM' },
        ],
        source_mappings: [
          { branch_index: 0, field_map: { D28_NUM: 'field_3' } },
          { branch_index: 1, field_map: { D28_NUM: 'field_3' } },
        ],
      },
      2,
    );
    assert.equal(rows.length, 2);
    assert.equal(rows[0]?.output_key, '');
    assert.deepEqual(rows[0]?.branch_fields, ['field_2', 'field_2']);
    assert.equal(rows[1]?.output_key, 'D28_NUM');
    assert.deepEqual(rows[1]?.branch_fields, ['field_3', 'field_3']);
  });

  it('keeps id-keyed mappings when the column name is cleared or duplicated', () => {
    const deduped = dedupeUnionResultFieldsByKey(
      [
        { id: 'title', key: '' },
        { id: 'num', key: 'D28_NUM' },
        { id: 'dup', key: 'D28_NUM' },
      ],
      [
        { title: 'field_2', num: 'field_3', dup: 'gone', D28_NUM: 'stale' },
        { title: 'field_2', num: 'field_3' },
      ],
    );
    assert.deepEqual(
      deduped.resultFields.map((row) => row.id),
      ['title', 'num'],
    );
    assert.deepEqual(deduped.branchMaps[0], { title: 'field_2', num: 'field_3', D28_NUM: 'stale' });
    assert.equal(deduped.branchMaps[0]?.dup, undefined);
  });

  it('projects named rows by output key and projects them back by row id', () => {
    const fields = [
      { id: 'title', key: 'D28_TITLE' },
      { id: 'blank', key: '' },
    ];
    const byId = [{ title: 'field_2', blank: 'field_1' }];
    assert.deepEqual(unionMapsKeyedByOutputKey(fields, byId), [{ D28_TITLE: 'field_2' }]);
    assert.deepEqual(
      unionMapsKeyedByRowId([{ id: 'title', key: 'D28_TITLE' }], [{ D28_TITLE: 'field_2' }]),
      [{ title: 'field_2' }],
    );
  });
});
