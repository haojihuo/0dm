import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { Script } from 'node:vm';
import ts from 'typescript';
import type { FieldSchema } from '../types/schema';

const nodeRequire = createRequire(import.meta.url);
const srcRoot = resolve(dirname(fileURLToPath(import.meta.url)), '../../..');

const displayItems: Array<{
  field_id: string;
  code: string;
  label: string;
  type: string;
  selectable: boolean;
  display_path: string;
  subform_field_id?: string;
}> = [
  {
    field_id: 'source_text',
    code: 'text',
    label: '单行文本',
    type: 'input_text',
    selectable: true,
    display_path: '单行文本',
  },
  {
    field_id: 'source_num',
    code: 'num',
    label: '数字',
    type: 'number',
    selectable: true,
    display_path: '数字',
  },
];

type PageResult = {
  items: Array<Record<string, unknown>>;
  total: number;
  pagination?: { total: number; last_page: number };
};

let pageImpl: (body?: Record<string, unknown>) => Promise<PageResult> = async () => ({
  items: [],
  total: 0,
});

const apiMock = {
  async getFormDesignerDisplayFields() {
    return { definition_id: 10, items: displayItems.map((item) => ({ ...item })) };
  },
  getFormInstancePage(body?: Record<string, unknown>) {
    return pageImpl(body);
  },
  queryFormInstances(body?: Record<string, unknown>) {
    return pageImpl(body);
  },
  async getFormInstanceDetail() {
    return {
      index_id: 1,
      mongo_instance_id: 'mongo_num',
      definition_id: 10,
      status: 'active',
      created_by: 'u1',
      created_at: '2026-01-01',
      updated_at: '2026-01-01',
      root_values: {},
      subform_values: {},
    };
  },
};

function loadTs(absFile: string, cache = new Map<string, Record<string, unknown>>()) {
  const cached = cache.get(absFile);
  if (cached) return cached;
  const exportsObject: Record<string, unknown> = {};
  const module = { exports: exportsObject };
  cache.set(absFile, exportsObject);
  const code = ts.transpileModule(readFileSync(absFile, 'utf8'), {
    compilerOptions: {
      module: ts.ModuleKind.CommonJS,
      target: ts.ScriptTarget.ES2022,
      esModuleInterop: true,
    },
    fileName: absFile,
  }).outputText;
  const dir = dirname(absFile);
  const localRequire = (request: string) => {
    if (request === '@/service/api/form-designer') return apiMock;
    if (request === './default-value-formula-runtime') {
      return { applyDefaultFormulasToDialogModel: async () => {} };
    }
    if (request.startsWith('.')) {
      const base = resolve(dir, request);
      return loadTs(base.endsWith('.ts') ? base : `${base}.ts`, cache);
    }
    if (request.startsWith('@/')) {
      const base = resolve(srcRoot, request.slice(2));
      return loadTs(base.endsWith('.ts') ? base : `${base}.ts`, cache);
    }
    return nodeRequire(request);
  };
  const runner = new Script(`(function(require, module, exports) { ${code}\n })`);
  runner.runInThisContext()(localRequire, module, exportsObject);
  return module.exports;
}

const utilityCache = new Map<string, Record<string, unknown>>();
const runtime = loadTs(
  resolve(dirname(fileURLToPath(import.meta.url)), 'default-value-runtime-utils.ts'),
  utilityCache,
) as {
  applyDefaultLinkagesToRuntimeModel(
    fields: FieldSchema[],
    model: Record<string, unknown>,
    options?: {
      changedTargets?: ReadonlySet<string>;
      getCurrentModel?: () => Record<string, unknown> | undefined;
    },
  ): Promise<void>;
  applyDefaultLinkagesToDialogModel(input: {
    dialogFields: Array<Record<string, unknown>>;
    model: Record<string, unknown>;
  }): Promise<void>;
};
const { preserveSubformRowId } = loadTs(
  resolve(dirname(fileURLToPath(import.meta.url)), 'subform-row-identity.ts'),
  utilityCache,
) as typeof import('./subform-row-identity');

function record(text: string, num: unknown): Record<string, unknown> {
  return {
    index_id: 1,
    mongo_instance_id: 'mongo_num',
    definition_id: 10,
    status: 'active',
    created_by: 'u1',
    created_at: '2026-01-01',
    updated_at: '2026-01-01',
    root_values: { text, num },
  };
}

function usePage(text: string, num: unknown): void {
  pageImpl = async () => ({ items: [record(text, num)], total: 1 });
}

function textField(): FieldSchema {
  return {
    id: 'field_text',
    label: '单行文本01',
    type: 'input_text',
    span: '1/3',
    spanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {},
    children: [],
  };
}

function numberField(): FieldSchema {
  return {
    id: 'field_num',
    label: '数字01',
    type: 'number',
    span: '1/3',
    spanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {
      defaultMode: 'linkage',
      defaultLinkage: {
        sourceFormName: '源表',
        sourceSystemId: 1,
        sourceColumnId: 2,
        sourceDefinitionId: 10,
        filterMatchMode: 'all',
        filters: [
          {
            id: 'f1',
            sourceFieldId: 'source_text',
            sourceDisplayPath: '单行文本',
            operator: 'eq',
            valueType: 'form_field',
            targetFieldId: 'field_text',
            targetFieldLabel: '单行文本01',
            staticValue: '',
          },
        ],
        sourceFieldId: 'source_num',
        sourceDisplayPath: '数字',
      },
    },
    children: [],
  };
}

test('successful queries clear, restore, and keep zero or empty source values', async () => {
  const fields = [textField(), numberField()];
  const other: FieldSchema = { ...textField(), id: 'field_other', label: '其他' };
  const model: Record<string, unknown> = {
    field_text: 'duohangwenben',
    field_num: '',
    field_other: '保留',
  };

  usePage('duohangwenben', 1102);
  await runtime.applyDefaultLinkagesToRuntimeModel([...fields, other], model);
  assert.equal(model.field_num, 1102);
  assert.equal(model.field_other, '保留');

  model.field_text = 'duohangwenben22';
  await runtime.applyDefaultLinkagesToRuntimeModel([...fields, other], model);
  assert.equal(model.field_num, '');
  assert.equal(model.field_other, '保留');

  model.field_text = 'duohangwenben';
  await runtime.applyDefaultLinkagesToRuntimeModel([...fields, other], model);
  assert.equal(model.field_num, 1102);

  usePage('duohangwenben', null);
  await runtime.applyDefaultLinkagesToRuntimeModel(fields, model);
  assert.equal(model.field_num, '');

  usePage('duohangwenben', 0);
  await runtime.applyDefaultLinkagesToRuntimeModel(fields, model);
  assert.equal(model.field_num, 0);
});

test('invalid config, a missing source field, and a failed request do not clear', async () => {
  const invalid = numberField();
  invalid.specialSettings = {
    defaultMode: 'linkage',
    defaultLinkage: {
      sourceSystemId: 0,
      sourceColumnId: 0,
      sourceFieldId: '',
      sourceDisplayPath: '',
      filters: [],
    },
  };
  const invalidModel: Record<string, unknown> = { field_text: 'duohangwenben22', field_num: 1102 };
  await runtime.applyDefaultLinkagesToRuntimeModel([textField(), invalid], invalidModel);
  assert.equal(invalidModel.field_num, 1102);

  const savedNum = displayItems.find((item) => item.field_id === 'source_num');
  const numIndex = displayItems.findIndex((item) => item.field_id === 'source_num');
  displayItems.splice(numIndex, 1);
  const missingModel: Record<string, unknown> = { field_text: 'duohangwenben', field_num: 1102 };
  try {
    await runtime.applyDefaultLinkagesToRuntimeModel([textField(), numberField()], missingModel);
    assert.equal(missingModel.field_num, 1102);
  } finally {
    if (savedNum) displayItems.splice(numIndex, 0, savedNum);
  }

  pageImpl = async () => {
    throw new Error('network');
  };
  const failedModel: Record<string, unknown> = { field_text: 'duohangwenben22', field_num: 1102 };
  await assert.rejects(
    runtime.applyDefaultLinkagesToRuntimeModel([textField(), numberField()], failedModel),
    /network/,
  );
  assert.equal(failedModel.field_num, 1102);
});

test('refreshing one linkage does not clear another unmatched linkage', async () => {
  const other = { ...numberField(), id: 'field_other_num' };
  usePage('different record', 7);
  const model = { field_text: 'no match', field_num: 1102, field_other_num: 888 };
  await runtime.applyDefaultLinkagesToRuntimeModel([textField(), numberField(), other], model, {
    changedTargets: new Set(['["root","field_num"]']),
  });
  assert.equal(model.field_num, '');
  assert.equal(model.field_other_num, 888);
});

test('multiple matches use the sorted query row instead of list order', async () => {
  const requests: Array<Record<string, unknown>> = [];
  pageImpl = async (body) => {
    requests.push(body ?? {});
    const older = { ...record('duohangwenben', 1), created_at: '2026-10-29T00:00:00Z' };
    const newer = { ...record('duohangwenben', 2), created_at: '2026-10-30T00:00:00Z' };
    const rows = [older, newer].sort((left, right) =>
      String(right.created_at).localeCompare(String(left.created_at)),
    );
    if (body?.sort_order === 'asc') rows.reverse();
    return { items: rows.slice(0, 1), total: rows.length };
  };

  const fields = [textField(), numberField()];
  const model = { field_text: 'duohangwenben', field_num: 0 };
  await runtime.applyDefaultLinkagesToRuntimeModel(fields, model);
  assert.equal(model.field_num, 2);
  assert.equal(requests[0]?.sort_field, 'created_at');
  assert.equal(requests[0]?.sort_order, 'desc');
  assert.equal(requests[0]?.per_page, 1);

  const ascending = numberField();
  const linkage = ascending.specialSettings.defaultLinkage as Record<string, unknown>;
  linkage.sortOrder = 'asc';
  const ascendingModel = { field_text: 'duohangwenben', field_num: 0 };
  await runtime.applyDefaultLinkagesToRuntimeModel([textField(), ascending], ascendingModel);
  assert.equal(ascendingModel.field_num, 1);
  assert.equal(requests[1]?.sort_order, 'asc');
});

test('a configured sort field is sent and a subform value comes from the query row', async (t) => {
  const sourceNumber = displayItems.find((item) => item.field_id === 'source_num');
  assert.ok(sourceNumber);
  sourceNumber.subform_field_id = 'source_subform';
  sourceNumber.display_path = '明细.数字';
  t.after(() => {
    delete sourceNumber.subform_field_id;
    sourceNumber.display_path = '数字';
  });
  const requests: Array<Record<string, unknown>> = [];
  pageImpl = async (body) => {
    requests.push(body ?? {});
    return {
      items: [
        {
          ...record('duohangwenben', ''),
          subform_values: { source_subform: [{ num: 42 }] },
        },
      ],
      total: 40,
    };
  };
  let detailCalls = 0;
  t.mock.method(apiMock, 'getFormInstanceDetail', async () => {
    detailCalls += 1;
    throw new Error('detail request failed');
  });

  const field = numberField();
  const linkage = field.specialSettings.defaultLinkage as Record<string, unknown>;
  linkage.sortField = '单行文本';
  linkage.sortOrder = 'asc';
  const model = { field_text: 'duohangwenben', field_num: 1102 };
  await runtime.applyDefaultLinkagesToRuntimeModel([textField(), field], model);
  assert.equal(model.field_num, 42);
  assert.equal(detailCalls, 0);
  assert.equal(requests[0]?.sort_field, 'text');
  assert.equal(requests[0]?.sort_order, 'asc');
  assert.equal(requests[0]?.per_page, 1);
});

test('tabs, subform rows, and the dialog entry clear only the unmatched target', async () => {
  usePage('duohangwenben', 1102);
  const tabs: FieldSchema = {
    ...textField(),
    id: 'field_tabs',
    label: '标签页',
    type: 'tabs',
    children: [textField(), numberField()],
  };
  const tabModel: Record<string, unknown> = {
    field_text: 'duohangwenben22',
    field_num: 1102,
    field_outside: '不动',
  };
  await runtime.applyDefaultLinkagesToRuntimeModel([tabs], tabModel);
  assert.equal(tabModel.field_num, '');
  assert.equal(tabModel.field_outside, '不动');

  const subform: FieldSchema = {
    ...textField(),
    id: 'field_subform',
    label: '子表',
    type: 'subform',
    children: [textField(), numberField()],
  };
  const rows = [
    { field_text: 'duohangwenben', field_num: '', field_note: '第一行' },
    { field_text: 'duohangwenben22', field_num: 1102, field_note: '第二行' },
  ];
  await runtime.applyDefaultLinkagesToRuntimeModel([subform], { field_subform: rows });
  assert.equal(rows[0]?.field_num, 1102);
  assert.equal(rows[0]?.field_note, '第一行');
  assert.equal(rows[1]?.field_num, '');
  assert.equal(rows[1]?.field_text, 'duohangwenben22');
  assert.equal(rows[1]?.field_note, '第二行');

  const dialogModel: Record<string, unknown> = { field_text: 'duohangwenben22', field_num: 1102 };
  await runtime.applyDefaultLinkagesToDialogModel({
    dialogFields: [
      { key: 'field_text', schemaFieldId: 'field_text', type: 'input_text', specialSettings: {} },
      {
        key: 'field_num',
        schemaFieldId: 'field_num',
        type: 'number',
        specialSettings: numberField().specialSettings,
      },
    ],
    model: dialogModel,
  });
  assert.equal(dialogModel.field_num, '');
  assert.equal(dialogModel.field_text, 'duohangwenben22');
});

test('an older request does not overwrite a newer no-match clear', async () => {
  const fields = [textField(), numberField()];
  const model: Record<string, unknown> = { field_text: 'duohangwenben', field_num: 1102 };
  let pageCalls = 0;
  let resolveSlow: ((value: PageResult) => void) | undefined;
  pageImpl = () => {
    pageCalls += 1;
    if (pageCalls === 1) {
      return new Promise<PageResult>((finish) => {
        resolveSlow = finish;
      });
    }
    return Promise.resolve({ items: [record('duohangwenben', 1102)], total: 1 });
  };

  const slow = runtime.applyDefaultLinkagesToRuntimeModel(fields, model);
  await new Promise((done) => {
    setImmediate(done);
  });
  assert.equal(pageCalls, 1);
  model.field_text = 'duohangwenben22';
  const latest = runtime.applyDefaultLinkagesToRuntimeModel(fields, model);
  await latest;
  assert.equal(model.field_num, '');
  resolveSlow?.({ items: [record('duohangwenben', 9999)], total: 1 });
  await slow;
  assert.equal(model.field_num, '');
});

test('pending linkage writes to the replacement model when its filters still match', async () => {
  const fields = [textField(), numberField()];
  const original = { field_text: 'no match', field_num: 1102 };
  let current = { ...original, note: '' };
  let finish!: (result: PageResult) => void;
  pageImpl = () =>
    new Promise<PageResult>((done) => {
      finish = done;
    });
  const refresh = runtime.applyDefaultLinkagesToRuntimeModel(fields, current, {
    getCurrentModel: () => current,
  });
  await new Promise((done) => {
    setImmediate(done);
  });
  const previous = current;
  current = { ...previous, note: 'kept' };
  finish({ items: [], total: 0 });
  await refresh;
  assert.deepEqual(current, { field_text: 'no match', field_num: '', note: 'kept' });
  assert.equal(previous.field_num, 1102);
});

test('pending subform linkage follows the same row after deletion and an unrelated edit', async () => {
  const subform: FieldSchema = {
    ...textField(),
    id: 'rows',
    type: 'subform',
    children: [textField(), numberField()],
  };
  const removed = { field_text: 'no match', field_num: 77, note: '' };
  const remaining = { field_text: 'no match', field_num: 1102, note: '' };
  let current = { rows: [removed, remaining] };
  let finish!: (result: PageResult) => void;
  pageImpl = () =>
    new Promise<PageResult>((done) => {
      finish = done;
    });
  const refresh = runtime.applyDefaultLinkagesToRuntimeModel([subform], current, {
    getCurrentModel: () => current,
  });
  await new Promise((done) => {
    setImmediate(done);
  });
  const edited = preserveSubformRowId(remaining, { ...remaining, note: 'kept' });
  current = { rows: [edited] };
  finish({ items: [], total: 0 });
  await refresh;
  assert.deepEqual(current.rows, [{ field_text: 'no match', field_num: '', note: 'kept' }]);
  assert.equal(removed.field_num, 77);
  assert.equal(remaining.field_num, 1102);
});
