import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { buildCleanPreviewShape } from './cleanNodePreview';
import { castWarningMessages, getRunStatusDisplay } from './flowRunStatusDisplay';

const titles = ['H24-DF-BLANK-0338', 'H24-DF-ONE-0338', 'H24-DF-NEG-0338', 'H24-DF-ZERO-0338'];

describe('clean cast warnings', () => {
  it('nulls four non-numeric titles and reports 4/4', () => {
    const out = buildCleanPreviewShape(
      ['field_2', 'field_3'],
      [
        { field_2: titles[0], field_3: null },
        { field_2: titles[1], field_3: '1' },
        { field_2: titles[2], field_3: '-1' },
        { field_2: titles[3], field_3: '0' },
      ],
      {
        selected_fields: [
          {
            field_code: 'field_3',
            name: 'D31_NUM',
            type: 'string',
            enabled: true,
            source_column: 'field_3',
          },
          {
            field_code: 'field_2',
            name: 'D31_TITLE',
            type: 'integer',
            enabled: true,
            source_column: 'field_2',
          },
        ],
      },
    );
    assert.deepEqual(
      out.rows.map((row) => row.D31_TITLE),
      [null, null, null, null],
    );
    assert.deepEqual(
      out.rows.map((row) => row.D31_NUM),
      [null, '1', '-1', '0'],
    );
    assert.equal(out.castWarnings.length, 1);
    assert.equal(out.castWarnings[0]?.failed, 4);
    assert.equal(out.castWarnings[0]?.total, 4);
    assert.equal(
      out.castWarnings[0]?.message,
      '\u5B57\u6BB5D31_TITLE\u8F6C\u6574\u6570\uFF1A4/4\u884C\u5931\u8D25\u7F6E\u7A7A',
    );
  });

  it('does not count a blank source, and keeps numeric integers', () => {
    const out = buildCleanPreviewShape(
      ['title'],
      [
        { title: null },
        { title: '' },
        { title: '   ' },
        { title: '1' },
        { title: '-1' },
        { title: '0' },
        { title: 'bad' },
      ],
      {
        selected_fields: [
          {
            field_code: 'title',
            name: 'title',
            type: 'integer',
            enabled: true,
            source_column: 'title',
          },
        ],
      },
    );
    assert.deepEqual(
      out.rows.map((row) => row.title),
      [null, 0, 0, 1, -1, 0, null],
    );
    assert.equal(out.castWarnings[0]?.failed, 1);
    assert.equal(out.castWarnings[0]?.total, 7);
  });

  it('shows a warning label only when a successful run has cast warnings', () => {
    const summary = {
      cast_warnings: [
        {
          message: '\u5B57\u6BB5D31_TITLE\u8F6C\u6574\u6570\uFF1A4/4\u884C\u5931\u8D25\u7F6E\u7A7A',
        },
      ],
    };
    assert.deepEqual(castWarningMessages(summary), [
      '\u5B57\u6BB5D31_TITLE\u8F6C\u6574\u6570\uFF1A4/4\u884C\u5931\u8D25\u7F6E\u7A7A',
    ]);
    assert.equal(
      getRunStatusDisplay('success', summary).label,
      '\u6210\u529F\uFF08\u6709\u8B66\u544A\uFF09',
    );
    assert.equal(getRunStatusDisplay('success', summary).type, 'warning');
    assert.equal(getRunStatusDisplay('success').label, '\u6210\u529F');
    assert.equal(getRunStatusDisplay('failed').label, '\u5931\u8D25');
  });
});
