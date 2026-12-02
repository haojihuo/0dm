<script setup lang="ts">
import { ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import StandardDialog from '@/components/common/standard-dialog.vue';
import {
  type FormShareMockEntry,
  saveFormShareMockEntry,
} from '@/views/share/form-share-mock-storage';

defineOptions({ name: 'SystemManageShareLinkDialog' });

const visible = defineModel<boolean>('visible', { required: true });

const props = withDefaults(
  defineProps<{
    systemAppId?: number;
    columnId?: number;
    definitionId?: number;
    formTitle?: string;
  }>(),
  {
    systemAppId: undefined,
    columnId: undefined,
    definitionId: undefined,
    formTitle: '',
  },
);

const shareToken = ref('');
const shareUrl = ref('');

function createShareToken(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }
  return `share-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
}

function buildShareUrl(token: string): string {
  return `${location.origin}/share/form/${token}`;
}

function resolveMockEntry(): FormShareMockEntry | null {
  const systemId = props.systemAppId;
  const columnId = props.columnId;
  if (systemId === undefined || columnId === undefined) return null;
  if (!Number.isFinite(systemId) || !Number.isFinite(columnId)) return null;
  if (systemId <= 0 || columnId <= 0) return null;
  return {
    systemId,
    columnId,
    formTitle: props.formTitle?.trim() || '表单分享',
  };
}

function refreshShareLink(): void {
  const entry = resolveMockEntry();
  if (!entry) {
    shareToken.value = '';
    shareUrl.value = '';
    return;
  }
  const token = createShareToken();
  saveFormShareMockEntry(token, entry);
  shareToken.value = token;
  shareUrl.value = buildShareUrl(token);
}

async function copyShareUrl(): Promise<void> {
  if (!shareUrl.value) {
    ElMessage.warning('分享链接尚未就绪');
    return;
  }
  try {
    await navigator.clipboard.writeText(shareUrl.value);
    ElMessage.success('复制成功');
  } catch {
    ElMessage.error('复制失败，请手动复制');
  }
}

watch(
  () => visible.value,
  (open) => {
    if (!open) return;
    refreshShareLink();
  },
);
</script>

<template>
  <StandardDialog
    v-model="visible"
    title="分享链接"
    width="640px"
    :show-fullscreen="false"
    class="system-manage-share-link-dialog"
  >
    <p v-if="props.formTitle" class="system-manage-share-link-dialog__form-title">
      {{ props.formTitle }}
    </p>
    <div
      class="system-manage-share-link-dialog__field"
      :data-system-app-id="props.systemAppId ?? ''"
      :data-column-id="props.columnId ?? ''"
      :data-definition-id="props.definitionId ?? ''"
      :data-share-token="shareToken"
    >
      <ElInput :model-value="shareUrl" readonly placeholder="正在生成分享链接…" />
      <ElButton type="primary" :disabled="!shareUrl" @click="copyShareUrl">复制</ElButton>
    </div>
    <p class="system-manage-share-link-dialog__hint">
      当前为前端 Demo：分享信息保存在本浏览器 localStorage，换设备或清空缓存后链接将失效。
    </p>
    <template #footer>
      <ElButton @click="visible = false">关闭</ElButton>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
.system-manage-share-link-dialog__form-title {
  margin: 0 0 12px;
  color: var(--el-text-color-secondary);
  font-size: 13px;
  line-height: 1.5;
}

.system-manage-share-link-dialog__field {
  display: flex;
  align-items: center;
  gap: 12px;

  :deep(.el-input) {
    flex: 1;
    min-width: 0;
  }
}

.system-manage-share-link-dialog__hint {
  margin: 12px 0 0;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 1.5;
}
</style>
