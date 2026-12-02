<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import type { AiToolDefinition, AiToolRunStep, AiToolsMeta } from '@/service/api/ai-tools';
import LogicEditor from './logic-editor.vue';
import WorkflowEditor from './workflow/workflow-editor.vue';
import { ocrToWorkflow, promptToWorkflow } from './workflow/model';

/**
 * 「处理方式」页签：顶上选「单步处理」还是「工作流」。
 *   单步处理 = 原来的一次模型调用 / 一次证照识别（logic-editor）；
 *   工作流   = 把处理拆成几步，中间可以按规则分支、计算（workflow-editor）。
 * 两种方式的内容在这个页面里各留一份，来回切不丢；保存时只存当前选中的那一种。
 */

defineOptions({ name: 'LogicTab' });

const props = defineProps<{
  definition: AiToolDefinition;
  meta: AiToolsMeta | null;
  /** 页签是否正在显示：画布要在看得见的时候才初始化，否则量不到尺寸 */
  active: boolean;
  lastSteps: AiToolRunStep[] | null;
}>();

const emit = defineEmits<{
  (e: 'goto-params'): void;
}>();

/** 父组件持有的 reactive 定义；这里就是要改它 */
const def = computed(() => props.definition);
const isWorkflow = computed(() => def.value.logic.mode === 'workflow');

/** 切到工作流之前是哪种单步方式，切回来时还原 */
const singleMode = ref<'prompt' | 'ocr'>('prompt');

watch(
  () => def.value.logic.mode,
  (mode) => {
    if (mode !== 'workflow') singleMode.value = mode;
  },
  { immediate: true },
);

function toWorkflow() {
  if (isWorkflow.value) return;
  if (def.value.dynamic_outputs) {
    ElMessage.warning('这个工具开了「动态出参」，工作流要在结束节点里给每个输出指定来源。先到进阶设置里关掉动态出参，再切换。');
    return;
  }
  const { logic } = def.value;
  // 之前在这个页面里搭过的流程还在，就接着用；没有就按现在的单步设置生成一条最简单的
  if (!logic.workflow?.nodes.length) logic.workflow = logic.mode === 'ocr' ? ocrToWorkflow(def.value) : promptToWorkflow(def.value);
  logic.mode = 'workflow';
}

function toSingle() {
  if (!isWorkflow.value) return;
  def.value.logic.mode = singleMode.value === 'ocr' && def.value.logic.ocr_template ? 'ocr' : 'prompt';
}

// 画布第一次要显示的时候才创建，之后切走页签只是藏起来
const canvasReady = ref(false);

watch(
  () => props.active && isWorkflow.value,
  (v) => {
    if (v) canvasReady.value = true;
  },
  { immediate: true },
);

const editor = ref<InstanceType<typeof WorkflowEditor> | null>(null);

/** 从测试页点「在画布上查看这个节点」过来 */
function focusNode(nodeId: string) {
  editor.value?.select(nodeId);
}

defineExpose({ focusNode });
</script>

<template>
  <div class="lt">
    <div class="lt-bar">
      <div class="atx-seg" role="group" aria-label="处理方式">
        <button type="button" class="atx-seg__item" :class="{ 'is-active': !isWorkflow }" :aria-pressed="!isWorkflow" @click="toSingle">单步处理</button>
        <button type="button" class="atx-seg__item" :class="{ 'is-active': isWorkflow }" :aria-pressed="isWorkflow" @click="toWorkflow">工作流</button>
      </div>
      <p class="atx-hint lt-bar__hint">
        <template v-if="!isWorkflow">一次模型调用（或一次证照识别）直接给出全部结果。大多数识别、提取、分类用这个就够。</template>
        <template v-else>把处理拆成几步：先识别、再按规则分情况、再算日期或补充内容。两种方式的内容在这里各留一份，保存时只存当前这一种。</template>
      </p>
    </div>

    <div v-show="!isWorkflow" class="lt-pane">
      <LogicEditor :definition="definition" :meta="meta" />
    </div>
    <div v-if="canvasReady" v-show="isWorkflow" class="lt-pane">
      <WorkflowEditor ref="editor" :definition="definition" :meta="meta" :last-steps="lastSteps" @goto-params="emit('goto-params')" />
    </div>
  </div>
</template>

<style scoped lang="scss">
.lt {
  display: flex;
  flex-direction: column;
  gap: 12px;
  height: 100%;
  min-height: 0;
}

.lt-bar {
  display: flex;
  flex: 0 0 auto;
  gap: 16px;
  align-items: center;
}

.lt-bar__hint {
  min-width: 0;
  margin: 0;
  font-size: 13px;
}

.lt-pane {
  flex: 1;
  min-height: 0;
}
</style>
