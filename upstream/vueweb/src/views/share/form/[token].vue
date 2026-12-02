<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElMessage } from 'element-plus';
import { getFormDefinitionSchema, saveFormInstance } from '@/service/api/form-designer';
import { extractSystemAppErrorMessage, isSystemAppAuthError } from '@/service/api/system-app';
import FormRuntime from '@/views/form-designer/modules/runtime/form-runtime.vue';
import type { RuntimeScope } from '@/views/form-designer/modules/runtime/context';
import type { FormSchema, PersistedFieldSchema } from '@/views/form-designer/types/schema';
import { defaultFormSchema } from '@/views/form-designer/types/schema';
import {
  cubeModelToRuntimeModel,
  runtimeModelToCubeModel,
} from '@/views/cube/system-manage/runtime/form-runtime-adapter';
import { buildEmptyRowDialogModelFromSchema } from '@/views/cube/system-manage/runtime/dialog-values';
import { buildInstanceCreatePayloadFromSchema } from '@/views/cube/system-manage/runtime/instance';
import { getFormShareMockEntry } from '../form-share-mock-storage';

defineOptions({ name: 'ShareFormPage' });

const route = useRoute();
const router = useRouter();

const pageLoading = ref(true);
const loadError = ref('');
const formTitle = ref('表单分享');
const runtimeModel = ref<Record<string, unknown>>({});
const formRuntimeSchema = ref<FormSchema | null>(null);
const definitionId = ref<number | null>(null);
const systemId = ref<number | null>(null);
const columnId = ref<number | null>(null);
const formRuntimeRef = ref<InstanceType<typeof FormRuntime> | null>(null);
const submitting = ref(false);

const shareToken = computed(() => String(route.params.token ?? '').trim());

const usesFormRuntime = computed(() => {
  const fieldSchema = formRuntimeSchema.value?.fieldSchema;
  return Array.isArray(fieldSchema) && fieldSchema.length > 0;
});

const runtimeScope = computed((): RuntimeScope | undefined => {
  const sid = systemId.value;
  const cid = columnId.value;
  if (sid === null || cid === null) return undefined;
  return {
    systemId: String(sid),
    columnId: String(cid),
  };
});

function getFieldSchema(): PersistedFieldSchema[] {
  return (formRuntimeSchema.value?.fieldSchema || []) as PersistedFieldSchema[];
}

function initShareRuntimeModel(): void {
  const fieldSchema = getFieldSchema();
  if (!fieldSchema.length) {
    runtimeModel.value = {};
    return;
  }
  const cubeModel = buildEmptyRowDialogModelFromSchema(fieldSchema);
  runtimeModel.value = cubeModelToRuntimeModel(cubeModel, fieldSchema);
}

function handleApiAuthError(error: unknown): boolean {
  if (!isSystemAppAuthError(error)) return false;
  ElMessage.warning('登录已失效，请重新登录');
  router.push({ name: 'login' }).catch(() => undefined);
  return true;
}

function validateBeforeSubmit(): boolean {
  const result = formRuntimeRef.value?.validate() ?? {
    valid: false,
    errors: [{ fieldId: '', label: '', message: '表单尚未就绪' }],
  };
  if (!result.valid) {
    ElMessage.warning(result.errors[0]?.message ?? '请完善必填项');
    return false;
  }
  return true;
}

async function loadShareForm(): Promise<void> {
  const token = shareToken.value;
  if (!token) {
    loadError.value = '分享链接无效';
    pageLoading.value = false;
    return;
  }

  const mockEntry = getFormShareMockEntry(token);
  if (!mockEntry) {
    loadError.value = '未找到分享信息，请在本机 create-only 页面重新生成分享链接';
    pageLoading.value = false;
    return;
  }

  pageLoading.value = true;
  loadError.value = '';
  formRuntimeSchema.value = null;
  definitionId.value = null;
  systemId.value = mockEntry.systemId;
  columnId.value = mockEntry.columnId;
  formTitle.value = mockEntry.formTitle || '表单分享';

  try {
    const res = await getFormDefinitionSchema({
      system_id: mockEntry.systemId,
      column_id: mockEntry.columnId,
    });
    const defId = res.definition?.id;
    if (!defId || defId <= 0) {
      loadError.value = '未找到该栏目的表单定义';
      return;
    }
    definitionId.value = defId;
    const schema = (res.schema || defaultFormSchema) as FormSchema;
    formRuntimeSchema.value = schema;
    const titleFromSchema = schema.formSchema?.title;
    if (typeof titleFromSchema === 'string' && titleFromSchema.trim()) {
      formTitle.value = titleFromSchema.trim();
    }
    initShareRuntimeModel();
  } catch (error) {
    if (handleApiAuthError(error)) return;
    loadError.value = extractSystemAppErrorMessage(error) || '加载表单失败';
  } finally {
    pageLoading.value = false;
  }
}

async function submitShareForm(): Promise<void> {
  if (submitting.value) return;
  const defId = definitionId.value;
  const sid = systemId.value;
  const cid = columnId.value;
  if (!defId || !sid || !cid) {
    ElMessage.warning('表单尚未就绪');
    return;
  }
  if (!validateBeforeSubmit()) return;
  if (!(await formRuntimeRef.value?.confirmUnfinishedRichTextUpload())) return;

  const fieldSchema = getFieldSchema();
  const submitModel = runtimeModelToCubeModel(runtimeModel.value, fieldSchema);
  const { root_values, subform_values } = buildInstanceCreatePayloadFromSchema(
    fieldSchema,
    submitModel,
  );

  submitting.value = true;
  try {
    await saveFormInstance({
      system_id: sid,
      column_id: cid,
      definition_id: defId,
      submit_mode: 'submit',
      root_values,
      subform_values,
    });
    ElMessage.success('提交成功');
    initShareRuntimeModel();
  } catch (error) {
    if (handleApiAuthError(error)) return;
    ElMessage.error(extractSystemAppErrorMessage(error));
  } finally {
    submitting.value = false;
  }
}

watch(
  shareToken,
  () => {
    loadShareForm().catch(() => undefined);
  },
  { immediate: true },
);
</script>

<template>
  <div class="share-form-page">
    <div v-if="pageLoading" v-loading="true" class="share-form-page__loading" />

    <ElEmpty v-else-if="loadError" :description="loadError" class="share-form-page__empty" />

    <div v-else-if="usesFormRuntime && formRuntimeSchema" class="share-form-page__body">
      <header class="share-form-page__header">
        <h1 class="share-form-page__title">{{ formTitle }}</h1>
      </header>
      <p class="cube-form-preview-notice share-form-page__notice">
        请完善字段信息后保存，带
        <span class="cube-form-preview-notice__emphasis">*</span>
        的字段建议优先填写。
      </p>
      <div class="cube-form-preview-shell share-form-page__form-shell">
        <FormRuntime
          ref="formRuntimeRef"
          v-model="runtimeModel"
          :schema="formRuntimeSchema"
          mode="create"
          :scope="runtimeScope"
        />
      </div>
      <footer
        class="cube-form-action-footer cube-form-action-footer--separated share-form-page__footer"
      >
        <ElButton
          type="primary"
          :loading="submitting"
          :disabled="submitting"
          @click="submitShareForm"
        >
          提交
        </ElButton>
      </footer>
    </div>

    <ElEmpty v-else description="当前表单暂无可展示字段" class="share-form-page__empty" />
  </div>
</template>

<style scoped lang="scss">
.share-form-page {
  display: flex;
  flex-direction: column;
  min-height: 100vh;
  background: var(--cube-form-preview-chrome-bg, var(--el-bg-color));
}

.share-form-page__loading {
  flex: 1;
  min-height: 240px;
}

.share-form-page__empty {
  flex: 1;
  padding: 48px 24px;
}

.share-form-page__body {
  display: flex;
  flex: 1;
  flex-direction: column;
  width: 100%;
  max-width: 960px;
  min-height: 0;
  margin: 0 auto;
  padding: 24px 24px 32px;
  gap: 16px;
}

.share-form-page__header {
  flex: none;
}

.share-form-page__title {
  margin: 0;
  font-size: 20px;
  font-weight: 650;
  line-height: 1.4;
  color: var(--el-text-color-primary);
}

.share-form-page__notice {
  flex: none;
  margin-bottom: 0;
}

.share-form-page__form-shell {
  flex: 1;
  min-height: 0;
  overflow: auto;
}
</style>
