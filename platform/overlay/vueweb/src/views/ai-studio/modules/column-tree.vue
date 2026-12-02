<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElIcon, ElTag, ElTree } from 'element-plus';
import { CircleCheckFilled, DataAnalysis, Document, Folder, Grid, Promotion } from '@element-plus/icons-vue';
import type { AiColumn } from '@/service/api/ai-generator';

defineOptions({ name: 'AiStudioColumnTree' });

const props = defineProps<{
  columns: AiColumn[];
  activeKey: string;
  /** 这些栏目的字段还没生成出来，树上给个提示 */
  failedKeys: string[];
  /** 被用户圈成「改动范围」的栏目；分组圈住就等于圈住底下全部 */
  scopedKeys?: string[];
  /** 这一趟生成里已经做好的表单：流水线跑着的时候在树上打勾 */
  doneKeys?: string[];
  /** 刚刚做好的那一张：亮一下，让视线跟过去 */
  freshKey?: string;
  /** 蜂群看板里正在被哪个 worker 画：栏目 key → 那个 worker 的颜色，行前点一个色点 */
  workingKeys?: Record<string, string>;
}>();

const scoped = computed(() => new Set(props.scopedKeys ?? []));
const done = computed(() => new Set(props.doneKeys ?? []));

const rootRef = ref<HTMLElement>();
const scrollRef = ref<HTMLElement>();

function rowEl(key: string): HTMLElement | null {
  return rootRef.value?.querySelector<HTMLElement>(`[data-col-key="${CSS.escape(key)}"]`) ?? null;
}

/**
 * 光标层问：这个栏目那一行现在在哪。还没渲染、或者收在折起来的分组里就回 null。
 *
 * 行滚出了可视区时回它贴着上沿 / 下沿的位置：一百张表单的树很长，光标应该点在
 * 树的边上，而不是飞到画布外面去。
 */
function rowRect(key: string): DOMRect | null {
  const rect = rowEl(key)?.getBoundingClientRect();
  if (!rect || (!rect.width && !rect.height)) return null;

  const box = scrollRef.value?.getBoundingClientRect();
  if (!box) return rect;
  const top = Math.min(Math.max(rect.top, box.top), Math.max(box.top, box.bottom - rect.height));
  return top === rect.top ? rect : new DOMRect(rect.left, top, rect.width, rect.height);
}

/** 光标要来点这一行了：不在可视区就把它滚进来 */
function reveal(key: string) {
  const el = rowEl(key);
  const box = scrollRef.value?.getBoundingClientRect();
  if (!el || !box) return;
  const rect = el.getBoundingClientRect();
  if (!rect.width && !rect.height) return;
  if (rect.top < box.top || rect.bottom > box.bottom) el.scrollIntoView({ block: 'nearest' });
}

defineExpose({ rowRect, reveal });

const emit = defineEmits<{
  (e: 'pick', columnKey: string): void;
}>();

interface TreeNode {
  key: string;
  name: string;
  nodeType: AiColumn['node_type'];
  failed: boolean;
  /** 这个分组底下一共有几张表单（含更深层），只有分组节点用得上 */
  formCount: number;
  children: TreeNode[];
}

/**
 * 蓝图里的栏目是摊平的（key + parent_key），树形结构在这里拼。
 *
 * 父节点找不到的孤儿挂到根上而不是丢掉：那通常意味着 AI 刚加了一个栏目但还
 * 没来得及建分组，让用户看得见才有机会说「把它放到 XX 下面」。
 */
const tree = computed<TreeNode[]>(() => {
  const failed = new Set(props.failedKeys);
  const nodes = new Map<string, TreeNode>();

  props.columns.forEach((column) => {
    nodes.set(column.key, {
      key: column.key,
      name: column.name,
      nodeType: column.node_type,
      failed: failed.has(column.key),
      formCount: 0,
      children: [],
    });
  });

  const roots: TreeNode[] = [];

  props.columns.forEach((column) => {
    const node = nodes.get(column.key)!;
    const parent = column.parent_key ? nodes.get(column.parent_key) : undefined;
    if (parent) parent.children.push(node);
    else roots.push(node);
  });

  roots.forEach(countForms);

  return roots;
});

/** 承载字段的那两类节点。仪表盘和报表页也是叶子，但它们不是表单 */
function isForm(nodeType: AiColumn['node_type']): boolean {
  return nodeType === 'form' || nodeType === 'flow_form';
}

/**
 * 每个分组底下有几张表单。
 *
 * 摆出来是因为这是用户判断「这套系统够不够大」最直接的一眼 —— 一个写着
 * 「风险分级管控」却只有 1 张表的分组，一看就知道生浅了。
 */
function countForms(node: TreeNode): number {
  if (node.nodeType !== 'group') {
    node.formCount = isForm(node.nodeType) ? 1 : 0;
    return node.formCount;
  }

  node.formCount = node.children.reduce((sum, child) => sum + countForms(child), 0);
  return node.formCount;
}

const expandedKeys = computed(() => props.columns.map((c) => c.key));

/**
 * 每个栏目在树上的序号，用来给浮现动画排队。
 *
 * 蓝图里的栏目本来就是深度优先顺序，序号直接拿数组下标：目录一到，用户看到的
 * 是自上而下一条条长出来，而不是七十条一起砸上来。
 *
 * 只有新出现的节点会动 —— ElTree 按 key 复用 DOM，AI 后来补一张表单时也只有
 * 那一行浮现，不会整棵树重放一遍。
 */
const orderIndex = computed(
  () => new Map(props.columns.map((column, index) => [column.key, index])),
);

const formTotal = computed(() => props.columns.filter((c) => isForm(c.node_type)).length);

const pageTotal = computed(
  () =>
    props.columns.filter((c) => c.node_type === 'dashboard' || c.node_type === 'aggregate').length,
);

const ICONS = {
  group: Folder,
  form: Document,
  flow_form: Promotion,
  dashboard: DataAnalysis,
  aggregate: Grid,
} as const;

function iconOf(nodeType: AiColumn['node_type']) {
  return ICONS[nodeType] ?? Document;
}
</script>

<template>
  <div ref="rootRef" class="flex flex-col overflow-hidden">
    <div class="flex shrink-0 items-baseline gap-1.5 px-3 py-2.5 text-13px font-600">
      栏目
      <span class="text-12px text-[var(--el-text-color-secondary)] font-400">
        {{ formTotal }} 张表单
        <template v-if="pageTotal">、{{ pageTotal }} 个页面</template>
      </span>
    </div>

    <div ref="scrollRef" class="min-h-0 flex-1 overflow-y-auto px-1.5 pb-3">
      <ElTree
        :data="tree"
        node-key="key"
        :default-expanded-keys="expandedKeys"
        :expand-on-click-node="false"
        :current-node-key="activeKey"
        highlight-current
        @node-click="(node: TreeNode) => emit('pick', node.key)"
      >
        <template #default="{ data }: { data: TreeNode }">
          <div
            class="ai-col min-w-0 flex flex-1 items-center gap-1.5 pr-1.5 text-13px"
            :class="{
              'is-done': done.has(data.key),
              'is-fresh': freshKey === data.key,
              'is-working': !!workingKeys?.[data.key],
            }"
            :style="{ '--ai-i': orderIndex.get(data.key) ?? 0, '--ai-worker': workingKeys?.[data.key] }"
            :data-col-key="data.key"
          >
            <span v-if="workingKeys?.[data.key]" class="ai-col__worker shrink-0" />
            <ElIcon class="shrink-0 text-[var(--el-text-color-secondary)]">
              <component :is="iconOf(data.nodeType)" />
            </ElIcon>
            <span class="truncate">{{ data.name }}</span>
            <ElIcon v-if="done.has(data.key)" class="ai-col__done shrink-0" :size="14">
              <CircleCheckFilled />
            </ElIcon>
            <ElTag v-if="scoped.has(data.key)" size="small" type="primary" effect="dark">
              范围
            </ElTag>
            <span
              v-if="data.nodeType === 'group'"
              class="shrink-0 text-12px text-[var(--el-text-color-placeholder)]"
            >
              {{ data.formCount }}
            </span>
            <ElTag v-if="data.nodeType === 'flow_form'" size="small" type="warning" effect="plain">
              审批
            </ElTag>
            <ElTag v-if="data.nodeType === 'dashboard'" size="small" type="primary" effect="plain">
              看板
            </ElTag>
            <ElTag v-if="data.nodeType === 'aggregate'" size="small" type="success" effect="plain">
              报表
            </ElTag>
            <ElTag v-if="data.failed" size="small" type="danger" effect="plain">空</ElTag>
          </div>
        </template>
      </ElTree>
    </div>
  </div>
</template>

<style scoped lang="scss">
/*
 * 逐条浮现。
 *
 * both 很关键：动画没被触发（DOM 复用）时用的是元素自己的样式，也就是正常可见，
 * 所以这段动效永远不会把节点藏起来。
 */
.ai-col {
  animation: ai-col-in 0.26s ease-out both;

  /* 封顶，否则七十个栏目的最后一条要等快两秒才出现 */
  animation-delay: min(calc(var(--ai-i, 0) * 26ms), 1100ms);
}

@keyframes ai-col-in {
  from {
    opacity: 0;
    transform: translateX(-6px);
  }
}

/* 做好一张打一个勾；勾本身也弹一下，比静态出现更像「刚刚完成」 */
.ai-col__done {
  color: var(--el-color-success);
  animation: ai-col-pop 0.4s cubic-bezier(0.34, 1.56, 0.64, 1) both;
}

/* 刚做好的那一行：蓝紫色扫一下，和画布上的揭示波浪同色 */
.ai-col.is-fresh {
  border-radius: 4px;
  background: linear-gradient(90deg, rgb(64 158 255 / 18%), rgb(139 92 246 / 18%), transparent);
  background-size: 200% 100%;
  animation: ai-col-in 0.26s ease-out both, ai-col-flash 1.2s ease-out both;
}

/* 蜂群里正在被画的那几行：行前一个 worker 颜色的点，整行微微染色 */
.ai-col__worker {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: var(--ai-worker, var(--el-color-primary));
  box-shadow: 0 0 0 2px color-mix(in srgb, var(--ai-worker, var(--el-color-primary)) 22%, transparent);
  animation: ai-col-pop 0.3s cubic-bezier(0.34, 1.56, 0.64, 1) both;
}

.ai-col.is-working {
  border-radius: 4px;
  background: color-mix(in srgb, var(--ai-worker, var(--el-color-primary)) 9%, transparent);
}

@keyframes ai-col-pop {
  from {
    opacity: 0;
    transform: scale(0.4);
  }
}

@keyframes ai-col-flash {
  from {
    background-position: 100% 0;
  }

  to {
    background-position: -100% 0;
  }
}
</style>
