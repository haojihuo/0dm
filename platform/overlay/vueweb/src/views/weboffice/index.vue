<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ElButton, ElEmpty, ElIcon, ElMessage, ElTag, ElTooltip } from 'element-plus';
import { Download, Loading, Refresh } from '@element-plus/icons-vue';
import WebOfficeSDK, { type IWps } from '@/vendor/wps/web-office-sdk-solution.es';
import {
  type WebOfficeConfig,
  type WebOfficeDocumentWithToken,
  downloadWebOfficeDocument,
  fetchWebOfficeConfig,
  issueWebOfficeToken,
} from '@/service/api/weboffice';

/**
 * WPS WebOffice 在线文档页（blank 布局，全屏）。
 *
 *   /weboffice?file=<fileId>&edit=1
 *
 * 1. 向 weboffice-service 签一个 token（经网关，带登录态）；
 * 2. 用官方 JS-SDK 把 WPS 编辑器 iframe 挂到页面上；
 * 3. token 快过期时 SDK 回调 refreshToken，再签一个。
 * 文档内容与保存都在 WPS 集群 ↔ weboffice-service 之间走回调，浏览器不经手文件字节。
 */
defineOptions({ name: 'WebOfficePage' });

const route = useRoute();
const fileId = String(route.query.file ?? '').trim();
const wantEdit = String(route.query.edit ?? '1') !== '0';

const config = ref<WebOfficeConfig | null>(null);
const doc = ref<WebOfficeDocumentWithToken | null>(null);
const loading = ref(true);
const error = ref('');
const saving = ref(false);
const mount = ref<HTMLElement | null>(null);

let instance: IWps | null = null;

const OFFICE_TYPE: Record<string, string> = {
  w: WebOfficeSDK.OfficeType.Writer,
  s: WebOfficeSDK.OfficeType.Spreadsheet,
  p: WebOfficeSDK.OfficeType.Presentation,
  f: WebOfficeSDK.OfficeType.Pdf,
};

function fail(message: string) {
  error.value = message;
  loading.value = false;
}

async function refreshToken() {
  const fresh = await issueWebOfficeToken(fileId, wantEdit);
  doc.value = fresh;
  return { token: fresh.token.token, timeout: fresh.token.timeout_ms };
}

async function boot() {
  if (!fileId) {
    fail('缺少 file 参数');
    return;
  }
  try {
    config.value = await fetchWebOfficeConfig();
  } catch (e: any) {
    fail(e?.response?.data?.message || e?.message || 'WebOffice 服务不可用');
    return;
  }
  if (!config.value.enabled) {
    fail('WebOffice 尚未配置：请在服务器 .env 里填好 WPS_APP_ID / WPS_APP_SECRET / WEBOFFICE_PUBLIC_BASE');
    return;
  }
  let first: WebOfficeDocumentWithToken;
  try {
    first = await issueWebOfficeToken(fileId, wantEdit);
  } catch (e: any) {
    fail(e?.response?.status === 404 ? '文档不存在或无权访问' : e?.response?.data?.message || e?.message || '获取文档失败');
    return;
  }
  doc.value = first;
  document.title = `${first.name} - 在线文档`;

  try {
    instance = WebOfficeSDK.init({
      appId: config.value.app_id,
      fileId,
      officeType: OFFICE_TYPE[first.office_type] ?? WebOfficeSDK.OfficeType.Writer,
      token: { token: first.token.token, timeout: first.token.timeout_ms },
      endpoint: config.value.endpoint,
      mount: mount.value ?? undefined,
      refreshToken,
      onToast: ({ msg }) => {
        if (msg) ElMessage.info(msg);
      },
      onHyperLinkOpen: ({ linkUrl }) => {
        if (linkUrl) window.open(linkUrl, '_blank', 'noopener');
      },
    });
    await instance.ready();
    loading.value = false;
  } catch (e: any) {
    fail(e?.message || 'WPS 编辑器加载失败');
  }
}

async function save() {
  if (!instance) return;
  saving.value = true;
  try {
    await instance.save();
    ElMessage.success('已保存');
  } catch (e: any) {
    ElMessage.error(e?.message || '保存失败');
  } finally {
    saving.value = false;
  }
}

async function download() {
  if (!doc.value) return;
  try {
    await downloadWebOfficeDocument(doc.value);
  } catch (e: any) {
    ElMessage.error(e?.response?.data?.message || e?.message || '下载失败');
  }
}

function reload() {
  window.location.reload();
}

onMounted(boot);

onBeforeUnmount(() => {
  instance?.destroy().catch(() => {});
  instance = null;
});
</script>

<template>
  <div class="weboffice-page">
    <header class="weboffice-page__bar">
      <div class="weboffice-page__title">
        <span class="truncate">{{ doc?.name || '在线文档' }}</span>
        <ElTag v-if="doc" size="small" effect="plain" round>
          {{ doc.token.can_edit ? '可编辑' : '只读' }} · v{{ doc.version }}
        </ElTag>
        <ElTooltip
          v-if="doc?.lock_footer && doc.token.can_edit"
          content="页脚右下角的二维码与「扫码查看详情」已锁定：在编辑器里改动或删除，保存时都会自动恢复"
          placement="bottom"
        >
          <ElTag size="small" type="warning" effect="plain" round>页脚已锁定</ElTag>
        </ElTooltip>
      </div>
      <div class="weboffice-page__actions">
        <ElButton v-if="doc?.token.can_edit && !error" size="small" :loading="saving" @click="save">
          保存
        </ElButton>
        <ElButton v-if="doc" size="small" @click="download">
          <ElIcon class="mr-4px"><Download /></ElIcon>
          下载
        </ElButton>
        <ElButton size="small" @click="reload">
          <ElIcon><Refresh /></ElIcon>
        </ElButton>
      </div>
    </header>

    <div v-if="error" class="weboffice-page__state">
      <ElEmpty :description="error">
        <ElButton @click="reload">重试</ElButton>
      </ElEmpty>
    </div>

    <div v-show="!error" class="weboffice-page__body">
      <div v-if="loading" class="weboffice-page__loading">
        <ElIcon class="is-loading" :size="22"><Loading /></ElIcon>
        正在加载 WPS 编辑器…
      </div>
      <div ref="mount" class="weboffice-page__mount" />
    </div>
  </div>
</template>

<style scoped lang="scss">
.weboffice-page {
  display: flex;
  flex-direction: column;
  width: 100vw;
  height: 100vh;
  background: var(--el-bg-color-page);
}

.weboffice-page__bar {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: space-between;
  height: 44px;
  padding: 0 14px;
  border-bottom: 1px solid var(--el-border-color-lighter);
  background: var(--el-bg-color);
}

.weboffice-page__title {
  display: flex;
  flex: 1;
  align-items: center;
  gap: 8px;
  min-width: 0;
  font-size: 14px;
  font-weight: 600;
}

.weboffice-page__actions {
  display: flex;
  flex-shrink: 0;
  gap: 6px;
}

.weboffice-page__body {
  position: relative;
  flex: 1;
  min-height: 0;
}

.weboffice-page__mount {
  width: 100%;
  height: 100%;

  :deep(iframe) {
    display: block;
    width: 100%;
    height: 100%;
    border: 0;
  }
}

.weboffice-page__loading,
.weboffice-page__state {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 10px;
  font-size: 13px;
  color: var(--el-text-color-secondary);
  pointer-events: none;
}

.weboffice-page__state {
  position: static;
  flex: 1;
  pointer-events: auto;
}
</style>
