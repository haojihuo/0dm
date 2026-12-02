<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ElButton, ElOption, ElSelect, ElTag } from 'element-plus';
import type { AiExpert } from '@/service/api/ai-expert';
import { fetchExperts } from '@/service/api/ai-expert';
import type { AiStudioExpert } from '@/service/api/ai-studio';

defineOptions({ name: 'AiStudioExpertRouteCard' });

const props = defineProps<{
  expert: AiStudioExpert | null;
  /** 目录确认之后就不能换了 */
  switchable: boolean;
  busy: boolean;
}>();

const emit = defineEmits<{ (e: 'choose', expertId: number | null): void }>();

/** 低于这个分就不敢认，后端也是按这个阈值退回通用生成的 */
const CONFIDENCE_FLOOR = 0.6;

/** 下拉里「不用专家」这一项的值。ElOption 不收 null，只好用一个不可能的 id */
const NO_EXPERT = 0;

const experts = ref<AiExpert[]>([]);
const switching = ref(false);
const picked = ref<number>(NO_EXPERT);

const matched = computed(() => (props.expert?.id ?? null) !== null);
const routing = computed(() => props.expert?.routing ?? {});
const confidence = computed(() => Number(routing.value.confidence ?? 0));
const manual = computed(() => routing.value.source === 'manual');

const confidenceType = computed(() => {
  if (confidence.value >= 0.8) return 'success';
  return confidence.value >= CONFIDENCE_FLOOR ? 'warning' : 'info';
});

const options = computed(() => experts.value.filter((e) => e.status === 'active'));

function beginSwitch() {
  picked.value = props.expert?.id ?? NO_EXPERT;
  switching.value = true;
}

function apply() {
  switching.value = false;
  if (picked.value === (props.expert?.id ?? NO_EXPERT)) return;
  emit('choose', picked.value === NO_EXPERT ? null : picked.value);
}

onMounted(async () => {
  // 拉不到就只展示判断结果，不给换 —— 空下拉框比没有下拉框更让人困惑
  experts.value = await fetchExperts(true).catch(() => []);
});
</script>

<template>
  <div class="ai-expert-card rd-8px p-3 text-13px">
    <div class="mb-2 flex items-center gap-2">
      <span class="font-600">
        {{ matched ? `这一单交给「${expert?.name}」` : '没有匹配到专家' }}
      </span>
      <ElTag v-if="matched && !manual" size="small" effect="plain" :type="confidenceType">
        把握 {{ Math.round(confidence * 100) }}%
      </ElTag>
      <ElTag v-else-if="manual" size="small" effect="plain">你指定的</ElTag>
    </div>

    <p v-if="routing.system_type" class="m-0 mb-1 text-[var(--el-text-color-regular)]">
      判断这是一套
      <b>{{ routing.system_type }}</b>
    </p>

    <p v-if="routing.reason" class="m-0 mb-2 text-[var(--el-text-color-secondary)] leading-relaxed">
      {{ routing.reason }}
    </p>

    <p v-if="!matched" class="m-0 mb-2 text-[var(--el-text-color-secondary)] leading-relaxed">
      会按通用方式生成。如果这是某个行业的专业系统，指定一位专家能把模块和字段做得深得多。
    </p>

    <div v-if="switching" class="flex items-center gap-2">
      <ElSelect v-model="picked" size="small" class="w-200px" placeholder="选一位专家">
        <ElOption :value="NO_EXPERT" label="不用专家，通用生成" />
        <ElOption v-for="item in options" :key="item.id" :value="item.id" :label="item.name" />
      </ElSelect>
      <ElButton size="small" type="primary" :disabled="busy" @click="apply">换成这位</ElButton>
      <ElButton size="small" text @click="switching = false">取消</ElButton>
    </div>

    <ElButton v-else-if="switchable" size="small" :disabled="busy" @click="beginSwitch">
      {{ matched ? '换一位专家' : '指定专家' }}
    </ElButton>

    <span v-else class="text-12px text-[var(--el-text-color-placeholder)]">
      {{ busy ? 'AI 正在干活，等这一轮跑完再换专家' : '目录已经定下来了，这时换专家等于推倒重来，所以锁住了' }}
    </span>
  </div>
</template>

<style scoped lang="scss">
.ai-expert-card {
  background: var(--el-color-info-light-9);
}
</style>
