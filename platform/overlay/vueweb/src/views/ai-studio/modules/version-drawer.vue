<script setup lang="ts">
import { ref, watch } from 'vue';
import { ElButton, ElDrawer, ElEmpty, ElMessage, ElTag } from 'element-plus';
import { resolveAiError } from '@/service/api/ai-generator';
import type { AiStudioVersion } from '@/service/api/ai-studio';
import { fetchStudioVersions } from '@/service/api/ai-studio';

defineOptions({ name: 'AiStudioVersionDrawer' });

const props = defineProps<{
  modelValue: boolean;
  sessionId: number;
  busy: boolean;
  /** 已经落库的那一版，列表里标出来 */
  publishedBlueprintId: number | null;
}>();

const emit = defineEmits<{
  (e: 'update:modelValue', value: boolean): void;
  (e: 'revert', blueprintId: number): void;
}>();

const versions = ref<AiStudioVersion[]>([]);
const loading = ref(false);

async function load() {
  loading.value = true;
  try {
    // 最近的排最前：要回头的时候，目标几乎总是刚刚那几步
    versions.value = (await fetchStudioVersions(props.sessionId)).slice().reverse();
  } catch (error) {
    ElMessage.error(resolveAiError(error, '读取版本历史失败'));
  } finally {
    loading.value = false;
  }
}

watch(
  () => props.modelValue,
  (open) => {
    if (open) load();
  },
);
</script>

<template>
  <ElDrawer
    :model-value="modelValue"
    title="版本历史"
    size="380px"
    @update:model-value="(v: boolean) => emit('update:modelValue', v)"
  >
    <div v-loading="loading" class="min-h-100px">
      <ElEmpty v-if="!versions.length && !loading" description="还没有版本" :image-size="70" />

      <div v-else class="flex flex-col gap-2">
        <div
          v-for="version in versions"
          :key="version.id"
          class="border border-[var(--el-border-color-lighter)] rd-6px border-solid p-2.5 text-13px"
        >
          <div class="mb-1 flex items-center gap-1.5">
            <span class="font-600">v{{ version.version }}</span>
            <ElTag size="small" effect="plain">{{ version.stage_label }}</ElTag>
            <ElTag
              size="small"
              effect="plain"
              :type="version.source === 'human' ? 'warning' : 'info'"
            >
              {{ version.source === 'human' ? '人工' : 'AI' }}
            </ElTag>
            <ElTag
              v-if="version.id === publishedBlueprintId"
              size="small"
              type="success"
              effect="plain"
            >
              已发布
            </ElTag>
          </div>

          <div class="mb-1.5 text-12px text-[var(--el-text-color-secondary)]">
            {{ (version.created_at ?? '').slice(0, 16).replace('T', ' ') }}
          </div>

          <ElButton
            size="small"
            text
            type="primary"
            :disabled="busy"
            @click="emit('revert', version.id)"
          >
            恢复到这一版
          </ElButton>
        </div>
      </div>
    </div>
  </ElDrawer>
</template>
