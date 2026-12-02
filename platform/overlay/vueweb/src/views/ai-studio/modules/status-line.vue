<script setup lang="ts">
import { ElIcon } from 'element-plus';
import { Check, Close, Loading } from '@element-plus/icons-vue';
import type { AiStudioStatusLine } from '@/service/api/ai-studio';

/**
 * 状态行：「正在理解您的需求…」「调用专家能力分析完成」这一类。
 *
 * 跑着的那条带转圈，完成的打勾。一个回合里会有好几条，按发生顺序排。
 */
defineProps<{
  lines: AiStudioStatusLine[];
}>();
</script>

<template>
  <ul v-if="lines.length" class="ai-status">
    <li v-for="line in lines" :key="line.key" class="ai-status__line" :class="`is-${line.state}`">
      <ElIcon v-if="line.state === 'running'" class="ai-status__icon is-spin" :size="13">
        <Loading />
      </ElIcon>
      <ElIcon v-else-if="line.state === 'failed'" class="ai-status__icon" :size="13"><Close /></ElIcon>
      <ElIcon v-else class="ai-status__icon" :size="13"><Check /></ElIcon>
      <span class="ai-status__text">{{ line.text }}</span>
    </li>
  </ul>
</template>

<style scoped lang="scss">
.ai-status {
  margin: 0;
  padding: 0;
  list-style: none;
}

.ai-status__line {
  display: flex;
  align-items: center;
  gap: 6px;
  min-height: 22px;
  font-size: 12px;
  color: var(--el-text-color-secondary);

  &.is-running {
    color: var(--el-text-color-regular);
  }
}

.ai-status__icon {
  flex-shrink: 0;
  color: var(--el-color-success);

  .is-running & {
    color: var(--el-color-primary);
  }

  .is-failed & {
    color: var(--el-color-danger);
  }

  &.is-spin {
    animation: ai-status-spin 1s linear infinite;
  }
}

.ai-status__text {
  line-height: 1.5;
}

@keyframes ai-status-spin {
  to {
    transform: rotate(360deg);
  }
}
</style>
