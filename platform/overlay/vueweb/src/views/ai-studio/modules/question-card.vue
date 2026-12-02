<script setup lang="ts">
import { computed, reactive, watch } from 'vue';
import { ElButton, ElRadio, ElRadioGroup } from 'element-plus';
import type { AiStudioProposalQuestion } from '@/service/api/ai-studio';

defineOptions({ name: 'AiStudioQuestionCard' });

const props = defineProps<{
  questions: AiStudioProposalQuestion[];
  busy: boolean;
}>();

const emit = defineEmits<{
  (e: 'submit', answers: Record<string, string>): void;
}>();

/**
 * 每题默认落在 AI 推荐的选项上。
 *
 * 这些问题是 AI 拿不准才问的，但多数客户对「过程控制人要不要审批工单」同样没有
 * 强烈意见 —— 推荐项就是他要的答案，一路点「按这些答案继续」比逐题作答自然得多。
 */
const answers = reactive<Record<string, string>>({});

watch(
  () => props.questions,
  (next) => {
    Object.keys(answers).forEach((key) => {
      delete answers[key];
    });
    next.forEach((q) => {
      answers[q.id] = q.recommended || q.options[0] || '';
    });
  },
  { immediate: true },
);

const complete = computed(() => props.questions.every((q) => (answers[q.id] ?? '') !== ''));

function submit() {
  if (!complete.value) return;
  emit('submit', { ...answers });
}
</script>

<template>
  <div class="ai-qcard rd-8px p-3 text-13px">
    <div class="mb-1 font-600">有 {{ questions.length }} 个地方想和你确认</div>
    <p class="m-0 mb-2 text-12px text-[var(--el-text-color-secondary)] leading-relaxed">
      已经按推荐答案选好了，不改直接继续也行；选完 AI 会据此调整方案。
    </p>

    <div v-for="(q, index) in questions" :key="q.id" class="ai-qcard__q mb-2.5">
      <div class="mb-1 leading-relaxed">{{ index + 1 }}. {{ q.text }}</div>
      <ElRadioGroup v-model="answers[q.id]" class="ai-qcard__opts" :disabled="busy">
        <ElRadio v-for="opt in q.options" :key="opt" :value="opt" class="ai-qcard__opt">
          {{ opt }}
          <span v-if="opt === q.recommended" class="ai-qcard__rec">推荐</span>
        </ElRadio>
      </ElRadioGroup>
    </div>

    <ElButton size="small" type="primary" :disabled="busy || !complete" @click="submit">
      按这些答案继续
    </ElButton>
  </div>
</template>

<style scoped lang="scss">
.ai-qcard {
  border: 1px solid var(--el-color-warning-light-7);
  background: var(--el-color-warning-light-9);
}

.ai-qcard__opts {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 2px;
}

.ai-qcard__opt {
  height: auto;
  margin-right: 0;
  padding: 2px 0;
  white-space: normal;

  :deep(.el-radio__label) {
    line-height: 1.5;
  }
}

.ai-qcard__rec {
  margin-left: 6px;
  padding: 0 5px;
  border-radius: 8px;
  background: var(--el-color-primary-light-8);
  color: var(--el-color-primary);
  font-size: 11px;
}
</style>
