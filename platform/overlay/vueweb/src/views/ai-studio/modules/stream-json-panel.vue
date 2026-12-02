<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { ElIcon } from 'element-plus';
import { ArrowDown, Check, Close } from '@element-plus/icons-vue';
import type { TurnJsonStream } from '../composables/use-turn';

/**
 * 逐字打印的 JSON 小面板。
 *
 * 规划目录时模型的原始输出一边流一边打在这里：用户看得到「它真的在写」。
 * 专家模式一个模块一列并排流。全部流完自动收起成一行「查看原始输出」。
 */
const props = defineProps<{
  streams: TurnJsonStream[];
}>();

const allDone = computed(() => props.streams.length > 0 && props.streams.every((s) => s.done));
const expanded = ref(true);
const bodies = ref<HTMLElement[]>([]);

watch(allDone, (done) => {
  if (done) expanded.value = false;
});

/** 开始新一轮流时重新展开 */
watch(
  () => props.streams.length,
  (now, before) => {
    if (now > 0 && before === 0) expanded.value = true;
  },
);

const totalChars = computed(() => props.streams.reduce((n, s) => n + s.text.length, 0));

watch(totalChars, async () => {
  if (!expanded.value) return;
  await nextTick();
  bodies.value.forEach((el) => {
    // eslint-disable-next-line no-param-reassign
    el.scrollTop = el.scrollHeight;
  });
});
</script>

<template>
  <div v-if="streams.length" class="ai-json" :class="{ 'is-open': expanded, 'is-done': allDone }">
    <button type="button" class="ai-json__head" @click="expanded = !expanded">
      <span class="ai-json__title">
        <template v-if="allDone">查看原始输出</template>
        <template v-else>正在生成目录结构</template>
      </span>
      <span class="ai-json__meta">
        {{ streams.filter((s) => s.done).length }}/{{ streams.length }}
      </span>
      <ElIcon class="ai-json__chevron" :size="12"><ArrowDown /></ElIcon>
    </button>

    <div v-show="expanded" class="ai-json__grid" :class="{ 'is-multi': streams.length > 1 }">
      <section v-for="stream in streams" :key="stream.key" class="ai-json__col">
        <div v-if="streams.length > 1 || stream.label" class="ai-json__label">
          <span class="truncate">{{ stream.label || stream.key }}</span>
          <ElIcon v-if="stream.done && stream.ok" class="ai-json__ok" :size="12"><Check /></ElIcon>
          <ElIcon v-else-if="stream.done" class="ai-json__bad" :size="12"><Close /></ElIcon>
          <span v-else class="ai-json__cursor" />
        </div>
        <pre ref="bodies" class="ai-json__body">{{ stream.text }}<span v-if="!stream.done" class="ai-json__caret">▍</span></pre>
        <div v-if="stream.done && !stream.ok && stream.error" class="ai-json__error">{{ stream.error }}</div>
      </section>
    </div>
  </div>
</template>

<style scoped lang="scss">
.ai-json {
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: var(--el-fill-color-lighter);
  overflow: hidden;
}

.ai-json__head {
  display: flex;
  align-items: center;
  gap: 6px;
  width: 100%;
  padding: 6px 10px;
  border: 0;
  background: none;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  text-align: left;
  cursor: pointer;

  &:hover {
    color: var(--el-text-color-regular);
  }
}

.ai-json__title {
  font-weight: 500;
}

.ai-json__meta {
  margin-left: auto;
  color: var(--el-text-color-placeholder);
  font-variant-numeric: tabular-nums;
}

.ai-json__chevron {
  transition: transform 0.2s;

  .is-open & {
    transform: rotate(180deg);
  }
}

.ai-json__grid {
  display: grid;
  gap: 1px;
  background: var(--el-border-color-lighter);
  border-top: 1px solid var(--el-border-color-lighter);

  &.is-multi {
    grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
  }
}

.ai-json__col {
  min-width: 0;
  background: var(--el-fill-color-lighter);
}

.ai-json__label {
  display: flex;
  align-items: center;
  gap: 4px;
  padding: 4px 10px 0;
  font-size: 11px;
  font-weight: 500;
  color: var(--el-text-color-secondary);
}

.ai-json__ok {
  color: var(--el-color-success);
}

.ai-json__bad {
  color: var(--el-color-danger);
}

.ai-json__cursor {
  width: 5px;
  height: 5px;
  border-radius: 50%;
  background: var(--el-color-primary);
  animation: ai-json-blink 1s step-end infinite;
}

.ai-json__body {
  max-height: 180px;
  margin: 0;
  padding: 6px 10px 8px;
  overflow: auto;
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 11px;
  line-height: 1.55;
  color: var(--el-text-color-regular);
  white-space: pre-wrap;
  word-break: break-all;
}

.ai-json__caret {
  color: var(--el-color-primary);
  animation: ai-json-blink 1s step-end infinite;
}

.ai-json__error {
  padding: 0 10px 8px;
  font-size: 11px;
  color: var(--el-color-danger);
}

@keyframes ai-json-blink {
  50% {
    opacity: 0;
  }
}
</style>
