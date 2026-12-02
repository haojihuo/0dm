<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElButton, ElIcon, ElTag } from 'element-plus';
import { ArrowDown, ArrowUp, Check } from '@element-plus/icons-vue';
import type { AiStudioProposal } from '@/service/api/ai-studio';
import { describeOps } from '../composables/describe-ops';
import QuestionCard from './question-card.vue';

defineOptions({ name: 'AiStudioProposalCard' });

const props = defineProps<{
  proposal: AiStudioProposal;
  busy: boolean;
  /** 栏目 key → 栏目名，把操作集说成人话 */
  formNames: Record<string, string>;
}>();

const emit = defineEmits<{
  (e: 'accept'): void;
  (e: 'reject'): void;
  (e: 'answer', answers: Record<string, string>): void;
}>();

/** 操作集的人话版，默认折叠：方案条目已经说清要改什么，这个给想核对细节的人 */
const showOps = ref(false);
const opsText = computed(() => describeOps(props.proposal.ops, props.formNames));

const hasOpenQuestions = computed(() => props.proposal.open_questions.length > 0);
</script>

<template>
  <div class="ai-proposal rd-8px p-3 text-13px">
    <div class="mb-1.5 flex items-center gap-2">
      <span class="font-600">{{ proposal.plan.summary || '我的方案' }}</span>
      <ElTag v-if="proposal.version > 1" size="small" effect="plain" type="info">
        第 {{ proposal.version }} 版
      </ElTag>
    </div>

    <p class="m-0 mb-2 text-[var(--el-text-color-regular)] leading-relaxed whitespace-pre-wrap">
      {{ proposal.analysis }}
    </p>

    <ol class="ai-proposal__plan m-0 mb-2 pl-5">
      <li v-for="(item, index) in proposal.plan.items" :key="index" class="mb-1 leading-relaxed">
        <span class="font-600">{{ item.title }}</span>
        <span v-if="item.detail" class="text-[var(--el-text-color-regular)]">：{{ item.detail }}</span>
      </li>
    </ol>

    <div v-if="proposal.assumptions.length" class="mb-2 text-12px text-[var(--el-text-color-secondary)]">
      <div class="mb-0.5">我默认了这些，不对的话直接告诉我：</div>
      <ul class="m-0 pl-4 leading-relaxed">
        <li v-for="(a, index) in proposal.assumptions" :key="index">{{ a }}</li>
      </ul>
    </div>

    <QuestionCard
      v-if="hasOpenQuestions"
      class="mb-2"
      :questions="proposal.open_questions"
      :busy="busy"
      @submit="(answers) => emit('answer', answers)"
    />

    <button
      v-if="opsText.length"
      type="button"
      class="ai-proposal__toggle mb-2 flex items-center gap-1 border-none bg-transparent p-0 text-12px"
      @click="showOps = !showOps"
    >
      <ElIcon :size="12"><component :is="showOps ? ArrowUp : ArrowDown" /></ElIcon>
      {{ showOps ? '收起' : '查看' }}具体会改哪些地方（{{ opsText.length }} 处）
    </button>
    <ul v-if="showOps" class="ai-proposal__ops m-0 mb-2 rd-6px py-1.5 pl-5 pr-2">
      <li v-for="(line, index) in opsText" :key="index" class="text-12px leading-6">{{ line }}</li>
    </ul>

    <div class="flex flex-wrap items-center gap-2">
      <ElButton size="small" type="primary" :disabled="busy" @click="emit('accept')">
        <ElIcon class="mr-1"><Check /></ElIcon>
        {{ hasOpenQuestions ? '按推荐答案，同意并执行' : '同意，开始执行' }}
      </ElButton>
      <ElButton size="small" :disabled="busy" @click="emit('reject')">先不改</ElButton>
      <span class="text-12px text-[var(--el-text-color-placeholder)]">想调整？在下面直接说</span>
    </div>
  </div>
</template>

<style scoped lang="scss">
.ai-proposal {
  border: 1px solid var(--el-color-primary-light-7);
  background: var(--el-color-primary-light-9);
}

.ai-proposal__plan {
  list-style: decimal;
}

.ai-proposal__toggle {
  color: var(--el-color-primary);
  cursor: pointer;
}

.ai-proposal__ops {
  background: var(--el-bg-color);
  color: var(--el-text-color-regular);
  list-style: disc;
}
</style>
