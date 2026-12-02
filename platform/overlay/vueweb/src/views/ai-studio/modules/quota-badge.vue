<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { ElTag, ElTooltip } from 'element-plus';
import { AI_QUOTA_CHANGED, fetchAiQuota, formatPoints } from '@/service/api/ai-quota';
import type { AiQuotaSummary } from '@/service/api/ai-quota';

/**
 * 「本月 AI 额度 1,250 / 5,000 点」徽章。
 *
 * 工作台顶栏和问数侧栏共用。80% 变橙、用完变红、不限额显示「不限」；套餐里没有 AI（额度 0）也显示出来，
 * 让用户在动手前就知道，而不是点了生成才看到 403。点击跳套餐中心。
 * 数据来源 GET /api/v1/ai-generator/quota；写请求成功 / 被拒后 ai-quota.ts 广播事件，这里刷新；兜底 60 s 轮询。
 */
// 根节点是 ElTooltip（渲染成片段），class / style 透传到标签本身
defineOptions({ name: 'AiQuotaBadge', inheritAttrs: false });

const props = withDefaults(defineProps<{ compact?: boolean }>(), { compact: false });

const router = useRouter();
const quota = ref<AiQuotaSummary | null>(null);
const failed = ref(false);
let timer: ReturnType<typeof setInterval> | null = null;
let inflight: Promise<void> | null = null;

async function refresh() {
  if (inflight) return inflight;
  inflight = fetchAiQuota()
    .then((q) => {
      quota.value = q;
      failed.value = false;
    })
    .catch(() => {
      failed.value = true;
    })
    .finally(() => {
      inflight = null;
    });
  return inflight;
}

const onChanged = () => {
  // 账本写入与接口返回有先后，稍等再取，避免拿到旧值
  window.setTimeout(refresh, 800);
};

onMounted(() => {
  refresh();
  window.addEventListener(AI_QUOTA_CHANGED, onChanged);
  timer = setInterval(refresh, 60 * 1000);
});

onBeforeUnmount(() => {
  window.removeEventListener(AI_QUOTA_CHANGED, onChanged);
  if (timer) clearInterval(timer);
});

const visible = computed(() => quota.value !== null && !failed.value);

const tagType = computed<'info' | 'success' | 'warning' | 'danger'>(() => {
  const q = quota.value;
  if (!q) return 'info';
  if (q.unlimited || !q.enforced) return 'info';
  if (!q.in_plan || q.exhausted) return 'danger';
  if (q.warn) return 'warning';
  return 'success';
});

const label = computed(() => {
  const q = quota.value;
  if (!q) return '';
  if (q.unlimited || !q.enforced) return props.compact ? 'AI 额度 不限' : `本月 AI 已用 ${formatPoints(q.used)} 点 · 不限额`;
  if (!q.in_plan) return '套餐不含 AI';
  const body = `${formatPoints(q.used)} / ${formatPoints(q.limit)} 点`;
  return props.compact ? body : `本月 AI 额度 ${body}`;
});

const tip = computed(() => {
  const q = quota.value;
  if (!q) return '';
  const lines: string[] = [];
  if (q.unlimited || !q.enforced) {
    lines.push(q.unlimited ? '当前企业 AI 额度不限。' : '当前未启用额度限制。');
  } else if (!q.in_plan) {
    lines.push('当前套餐不包含 AI 能力，升级套餐后即可使用 AI 生成 / 问数 / 报告。');
  } else {
    lines.push(`本月已用 ${formatPoints(q.used)} 点，上限 ${formatPoints(q.limit)} 点（${q.percent}%），${q.resets_at_label}重置。`);
  }
  const scenes = Object.entries(q.scenes ?? {}).filter(([, v]) => (v ?? 0) > 0);
  if (scenes.length) {
    lines.push(
      scenes.map(([k, v]) => `${q.scene_labels?.[k] ?? k} ${formatPoints(v ?? 0)} 点`).join(' · '),
    );
  }
  lines.push(`1 点 ≈ ${q.tokens_per_point.toLocaleString('zh-CN')} token（推理模型加权）。点击查看套餐中心。`);
  return lines.join('\n');
});

function goPlanCenter() {
  router.push({ name: 'plan-center' as never }).catch(() => undefined);
}

defineExpose({ refresh });
</script>

<template>
  <ElTooltip v-if="visible" placement="bottom">
    <template #content>
      <div class="ai-quota-badge__tip">{{ tip }}</div>
    </template>
    <ElTag
      v-bind="$attrs"
      size="small"
      effect="plain"
      round
      :type="tagType"
      class="ai-quota-badge cursor-pointer whitespace-nowrap"
      @click="goPlanCenter"
    >
      {{ label }}
    </ElTag>
  </ElTooltip>
</template>

<style scoped>
.ai-quota-badge {
  user-select: none;
}

.ai-quota-badge__tip {
  max-width: 320px;
  white-space: pre-line;
  line-height: 1.6;
}
</style>
