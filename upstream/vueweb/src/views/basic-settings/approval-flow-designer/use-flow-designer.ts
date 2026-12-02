import {
  type ComputedRef,
  type InjectionKey,
  type Ref,
  computed,
  inject,
  reactive,
  ref,
} from 'vue';
import type {
  ApprovalNode,
  CcConfig,
  ConditionBranch,
  ConditionNode,
  ConditionRule,
  FlowModel,
  FlowNode,
  FlowNodeType,
  SelectedTarget,
} from './types';
import { pruneBrokenFlowNodes } from './utils/flow-nodes';

/** 唯一 id 生成（应用运行时可用 Date.now，非 Workflow 沙箱） */
let seq = 0;
function uid(prefix: string): string {
  seq += 1;
  return `${prefix}_${Date.now().toString(36)}_${seq}`;
}

function defaultCcConfig(): CcConfig {
  return {
    mode: 'member',
    members: [],
    roles: [],
    memberFieldId: '',
    memberFieldLabel: '',
    memberFieldMulti: false,
    deptLeaderLevel: 1,
  };
}

export function createApprovalNode(): ApprovalNode {
  return {
    id: uid('appr'),
    type: 'approval',
    name: '审核节点',
    approver: {
      mode: 'member',
      members: [],
      roles: [],
      memberFieldId: '',
      memberFieldLabel: '',
      memberFieldMulti: false,
      deptLeaderLevel: 1,
      strategy: 'all',
    },
    cc: defaultCcConfig(),
    fields: [],
    buttons: [
      { key: 'approve', name: '同意', label: '同意', enabled: true },
      { key: 'reject', name: '拒绝', label: '拒绝', enabled: true },
      { key: 'transfer', name: '转交', label: '转交', enabled: false, candidates: [] },
      { key: 'addSign', name: '加签', label: '加签', enabled: false, candidates: [] },
      {
        key: 'rollback',
        name: '退回',
        label: '退回',
        enabled: false,
        scope: 'all_before',
        resumeMode: 'restart',
        commentRequired: true,
      },
    ],
    advanced: { autoApprove: [], emptyPolicy: 'skip', emptyPolicyMembers: [] },
    signature: { enabled: false, required: false },
  };
}

export function createConditionRule(): ConditionRule {
  return {
    id: uid('rule'),
    fieldId: '',
    fieldLabel: '',
    fieldType: '',
    isSubfield: false,
    operator: 'eq',
    value: '',
    value2: '',
    valueRefs: [],
    includeEmpty: false,
    includeSubDepts: false,
  };
}

function createBranch(index: number, isDefault = false): ConditionBranch {
  return {
    id: uid('branch'),
    name: isDefault ? '其它情况' : `条件${index}`,
    priority: index,
    isDefault,
    condition: { logic: 'all', rules: [] },
    children: [],
  };
}

export function createConditionNode(): ConditionNode {
  return {
    id: uid('cond'),
    type: 'condition',
    name: '条件分支',
    branches: [createBranch(1), createBranch(2)],
  };
}

function createNode(type: FlowNodeType): FlowNode {
  return type === 'approval' ? createApprovalNode() : createConditionNode();
}

export interface FlowDesignerContext {
  flow: FlowModel;
  /** 只读态（启用中的版本不可增删节点） */
  readonly: Ref<boolean>;
  selected: Ref<SelectedTarget | null>;
  selectedId: ComputedRef<string | null>;
  selectNode: (node: FlowNode) => void;
  selectBranch: (branch: ConditionBranch) => void;
  clearSelection: () => void;
  insertNode: (chain: FlowNode[], index: number, type: FlowNodeType) => void;
  removeNode: (chain: FlowNode[], node: FlowNode) => void;
  addBranch: (node: ConditionNode) => void;
  removeBranch: (node: ConditionNode, branch: ConditionBranch) => void;
}

export const flowDesignerKey: InjectionKey<FlowDesignerContext> = Symbol('flowDesigner');

export function createFlowDesigner(initial: FlowModel): FlowDesignerContext {
  const flow = reactive(initial) as FlowModel;
  const readonly = ref(false);
  const selected = ref<SelectedTarget | null>(null);

  const selectedId = computed<string | null>(() => selected.value?.data.id ?? null);

  function selectNode(node: FlowNode): void {
    selected.value = { kind: 'node', data: node };
  }

  function selectBranch(branch: ConditionBranch): void {
    selected.value = { kind: 'branch', data: branch };
  }

  function clearSelection(): void {
    selected.value = null;
  }

  function insertNode(chain: FlowNode[], index: number, type: FlowNodeType): void {
    if (readonly.value) return;
    const node = createNode(type);
    chain.splice(index, 0, node);
    // 条件分支不自动选中（其分支头才是配置入口）；其余节点插入后选中
    if (node.type !== 'condition') selectNode(node);
  }

  function removeNode(chain: FlowNode[], node: FlowNode): void {
    if (readonly.value) return;
    const idx = chain.findIndex((n) => n.id === node.id);
    if (idx === -1) return;
    chain.splice(idx, 1);
    pruneBrokenFlowNodes(chain);
    if (selected.value && isDescendantSelected(node, selected.value)) clearSelection();
  }

  function addBranch(node: ConditionNode): void {
    if (readonly.value) return;
    const nextIndex = node.branches.length + 1;
    node.branches.push(createBranch(nextIndex));
  }

  function removeBranch(node: ConditionNode, branch: ConditionBranch): void {
    if (readonly.value) return;
    if (node.branches.length <= 2) return; // 条件分支至少保留 2 条
    const idx = node.branches.findIndex((b) => b.id === branch.id);
    if (idx === -1) return;
    node.branches.splice(idx, 1);
    if (selected.value?.data.id === branch.id) clearSelection();
  }

  return {
    readonly,
    flow,
    selected,
    selectedId,
    selectNode,
    selectBranch,
    clearSelection,
    insertNode,
    removeNode,
    addBranch,
    removeBranch,
  };
}

/** 判断被删节点子树是否包含当前选中目标（删条件节点时连带清空选中） */
function isDescendantSelected(node: FlowNode, sel: SelectedTarget): boolean {
  if (node.id === sel.data.id) return true;
  if (node.type === 'condition') {
    return node.branches.some(
      (b) => b.id === sel.data.id || b.children.some((c) => isDescendantSelected(c, sel)),
    );
  }
  return false;
}

export function useFlowDesigner(): FlowDesignerContext {
  const ctx = inject(flowDesignerKey);
  if (!ctx) throw new Error('useFlowDesigner must be used within the approval flow designer');
  return ctx;
}
