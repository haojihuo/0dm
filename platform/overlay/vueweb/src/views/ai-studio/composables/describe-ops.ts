/**
 * 把 AI 返回的操作集翻译成人话。
 *
 * 操作集是后端刻意选定的输出格式（见 ai-service 的 ModifyOps）：模型只说
 * 「改哪个对象、怎么改」，不重写整份蓝图。好处之一就是能原样摊给用户看
 * 「这次到底改了什么」—— 但 `{"op":"update_field","formKey":"frm_3",...}`
 * 不是人话，所以在这里过一道。
 *
 * 认不出来的操作照原样显示 op 名，而不是丢掉：宁可让用户看到一个陌生的词，
 * 也不能让他以为这次改动比实际更小。
 */

interface Op {
  op?: string;
  key?: string;
  name?: string;
  formKey?: string;
  fieldId?: string;
  nodeId?: string;
  fieldIds?: string[];
  field?: { label?: string; key?: string };
  set?: Record<string, unknown>;
  patternCode?: string;
  flowCode?: string;
  [key: string]: unknown;
}

/** 字段名优先取标签，没有标签才退回 id / key —— 用户认得的是标签 */
function fieldName(op: Op): string {
  return op.field?.label || op.field?.key || op.fieldId || '字段';
}

const SET_LABELS: Record<string, string> = {
  label: '名称',
  required: '必填',
  readonly: '只读',
  description: '说明',
  type: '类型',
  options: '选项',
  span: '宽度',
};

function describeSet(set: Record<string, unknown> | undefined): string {
  const keys = Object.keys(set ?? {});
  if (!keys.length) return '';
  return keys.map((key) => SET_LABELS[key] ?? key).join('、');
}

/**
 * 每种操作怎么说。
 *
 * 写成查表而不是一长串 switch，是因为这张表要跟着 ai-service 的 ModifyOps
 * 一起长：新增一种操作时改这里一行，比在分支里找位置插进去更难漏。
 *
 * `inForm` 是「在某张表单里」那半句，栏目级操作不带它。
 */
const DESCRIBERS: Record<
  string,
  (op: Op, inForm: string, names: Record<string, string>) => string
> = {
  add_group: (op) => `新建分组「${op.name ?? ''}」`,
  add_form: (op) => `新建表单「${op.name ?? ''}」`,
  rename_column: (op) => `栏目改名为「${op.name ?? ''}」`,
  move_column: (op, _inForm, names) => `移动栏目「${names[op.key ?? ''] ?? op.key ?? ''}」`,
  remove_column: (op, _inForm, names) => `删除栏目「${names[op.key ?? ''] ?? op.key ?? ''}」`,

  add_field: (op, inForm) => `${inForm}新增字段「${fieldName(op)}」`,
  add_subform: (op, inForm) => `${inForm}新增明细表「${fieldName(op)}」`,
  update_field: (op, inForm) => {
    const changed = describeSet(op.set);
    return `${inForm}调整字段${changed ? `的${changed}` : ''}`;
  },
  remove_field: (_op, inForm) => `${inForm}删除字段`,
  reorder_fields: (op, inForm) => `${inForm}调整了 ${op.fieldIds?.length ?? 0} 个字段的顺序`,

  set_pattern: (_op, inForm) => `${inForm}换了一套审批走法`,
  update_node_approver: (_op, inForm) => `${inForm}改了审批节点的审批人`,
  rename_node: (op, inForm) => `${inForm}审批节点改名为「${op.name ?? ''}」`,
  insert_node: (op, inForm) => `${inForm}新增审批节点「${op.name ?? ''}」`,
  remove_node: (_op, inForm) => `${inForm}删除一个审批节点`,

  regenerate_print: (_op, inForm) => `${inForm}重做了打印模板`,

  // 数据工厂的报表名多半和 flowCode 对不上（code 是版式的），能说名字就说名字
  regenerate_data_flow: (op) => `重做了数据工厂报表「${op.name ?? op.flowCode ?? ''}」`,
  remove_data_flow: (op) => `删除数据工厂报表「${op.name ?? op.flowCode ?? ''}」`,

  // AI 小工具挂载：工具名在 op 里没有（只有 toolId），后端 notes 里会有完整一句；这里说清挂到哪、怎么触发
  bind_ai_tool: (op, inForm) => {
    const how = op.trigger === 'button' ? '点按钮运行' : '上传后自动运行';
    const outputs = Array.isArray(op.outputs) ? op.outputs.length : 0;
    // hostLabel 只是候选名：后端先找同名字段，找不到才新建，所以这里不能说死「新建」
    let host = '字段';
    if (typeof op.hostLabel === 'string' && op.hostLabel) host = `字段「${op.hostLabel}」`;
    else if (op.hostFieldId) host = '已有字段';
    return `${inForm}把 AI 小工具 #${op.toolId ?? ''} 挂到${host}上，${how}${outputs ? `，回填 ${outputs} 个字段` : '，回填全部出参'}`;
  },
  unbind_ai_tool: (op, inForm) => `${inForm}摘掉 AI 小工具${op.toolId ? ` #${op.toolId}` : ''}的绑定`,
};

/**
 * 一条操作一句话。
 *
 * @param formNames 栏目 key → 栏目名，用来把 `frm_3` 说成「合同台账」
 */
export function describeOp(
  raw: Record<string, unknown>,
  formNames: Record<string, string>,
): string {
  const op = raw as Op;
  const form = op.formKey ? (formNames[op.formKey] ?? op.formKey) : '';
  const inForm = form ? `「${form}」` : '';

  const describe = DESCRIBERS[op.op ?? ''];

  return describe ? describe(op, inForm, formNames) : `${inForm}${op.op ?? '未知操作'}`;
}

export function describeOps(
  ops: Array<Record<string, unknown>> | null | undefined,
  formNames: Record<string, string>,
): string[] {
  return (ops ?? []).map((op) => describeOp(op, formNames));
}
