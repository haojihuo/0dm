/**
 * 登录后初始化消息服务：向 crontab 要短期订阅凭证，再连 MQTT、刷铃铛角标。
 * 首页只需 mymessagebadge；列表由消息中心页拉取，避免进首页连打 list。
 */
import { fetchMyMqttToken } from '../../api/mqtt-token';
import { useMessageStore } from '../../stores/message';
import {
  MQTT_CONFIG,
  markMqttConnecting,
  mqttClient,
  mqttRuntimeStatus,
  sanitizeAdminPushId,
} from './mqtt-client';
import { mqttCredentialRefreshDelayMs } from './mqtt-subscribe-token';

/** 登录瞬间 connect + onConnected 会各触发一次；合并成短窗内一次，减轻 crontab 压力 */
const INBOX_REFRESH_DEBOUNCE_MS = 800;
/** 距上次列表拉取过近则跳过 MQTT 补拉，避免与消息中心 onMounted 叠成两次相同 list */
const INBOX_RELOAD_MIN_GAP_MS = 8_000;
/** 凭证失败后退避，避免接口未上线时打满 crontab */
const CREDENTIAL_RETRY_MS = [1_000, 10_000, 30_000, 60_000];

let inboxRefreshTimer: ReturnType<typeof setTimeout> | null = null;
let credentialTimer: ReturnType<typeof setTimeout> | null = null;
let credentialTask: Promise<void> | null = null;
let credentialTaskGeneration = 0;
let credentialFailures = 0;
/** 当前会话绑定的用户，防止退出后旧定时器仍用旧 adminId 拉收件箱 */
let activeAdminId = '';
/** 退出或切号后作废进行中的签发 */
let connectGeneration = 0;

function devWarn(message: string, detail?: string): void {
  if (!import.meta.env.DEV) return;
  // eslint-disable-next-line no-console
  console.warn(message, detail ?? '');
}

function clearCredentialTimer(): void {
  if (!credentialTimer) return;
  clearTimeout(credentialTimer);
  credentialTimer = null;
}

function isActiveSession(adminId: string, generation: number): boolean {
  return activeAdminId === adminId && generation === connectGeneration;
}

function scheduleCredential(adminId: string, generation: number, delayMs: number): void {
  clearCredentialTimer();
  credentialTimer = setTimeout(() => {
    credentialTimer = null;
    openMqttSession(adminId, generation).catch(() => undefined);
  }, delayMs);
}

function nextRetryDelay(): number {
  const delay = CREDENTIAL_RETRY_MS[Math.min(credentialFailures, CREDENTIAL_RETRY_MS.length - 1)];
  credentialFailures += 1;
  return delay;
}

async function openMqttSession(adminId: string, generation: number): Promise<void> {
  if (!isActiveSession(adminId, generation)) return;
  if (credentialTask && credentialTaskGeneration === generation) {
    await credentialTask;
    return;
  }

  credentialTaskGeneration = generation;
  const task = runOpenMqttSession(adminId, generation).finally(() => {
    if (credentialTaskGeneration === generation) credentialTask = null;
  });
  credentialTask = task;
  await task;
}

async function runOpenMqttSession(adminId: string, generation: number): Promise<void> {
  if (!MQTT_CONFIG.enabled) return;
  if (mqttRuntimeStatus.value !== 'connected') markMqttConnecting();

  const result = await fetchMyMqttToken();
  if (!isActiveSession(adminId, generation)) return;

  if (result.error || !result.data) {
    devWarn('[mqtt] 订阅凭证获取失败', result.error?.message);
    if (mqttRuntimeStatus.value !== 'connected') mqttClient.markUnavailable();
    scheduleCredential(adminId, generation, nextRetryDelay());
    return;
  }

  const url = result.data.url || MQTT_CONFIG.url;
  if (!/^wss?:\/\//i.test(url)) {
    mqttClient.markUnavailable();
    return;
  }

  credentialFailures = 0;
  mqttClient.connect({
    url,
    username: result.data.username,
    password: result.data.password,
    topic: result.data.topic,
  });
  scheduleCredential(adminId, generation, mqttCredentialRefreshDelayMs(result.data.expiresIn));
}

/** 退出/切号：取消待执行的收件箱刷新和续签，避免串账号 */
export function disposeMessageService(): void {
  connectGeneration += 1;
  credentialFailures = 0;
  if (inboxRefreshTimer) {
    clearTimeout(inboxRefreshTimer);
    inboxRefreshTimer = null;
  }
  clearCredentialTimer();
  activeAdminId = '';
  mqttClient.disconnect();
}

export function initMessageService(userId: string, companyCid?: string | number | null): void {
  const adminId = sanitizeAdminPushId(userId);
  if (!adminId) return;

  disposeMessageService();
  const generation = connectGeneration;
  activeAdminId = adminId;

  const messageStore = useMessageStore();
  messageStore.setMessageSession(adminId, companyCid);
  const refreshInbox = () => {
    if (inboxRefreshTimer) clearTimeout(inboxRefreshTimer);
    inboxRefreshTimer = setTimeout(() => {
      inboxRefreshTimer = null;
      if (activeAdminId !== adminId) return;
      // 任意页：铃铛只打 badge（1 次）
      messageStore.refreshServerBadge({ companyCid, refreshOrigins: false }).catch(() => undefined);
      // 未进过消息中心 / 正在拉 / 刚拉过：不叠 list（交给页面 onMounted）
      if (!messageStore.inboxLoaded || messageStore.inboxLoading) return;
      if (Date.now() - messageStore.lastInboxFetchAt < INBOX_RELOAD_MIN_GAP_MS) return;
      // 重连补拉当前筛选；不再扫侧栏三 origin
      messageStore
        .loadInboxFromServer({
          adminId,
          companyCid,
          refreshOrigins: false,
        })
        .catch(() => undefined);
    }, INBOX_REFRESH_DEBOUNCE_MS);
  };

  // 连上（含重连）刷新铃铛；列表仅在已进过收件箱时节流补拉
  mqttClient.onConnected(refreshInbox);
  mqttClient.onAuthFailure(() => {
    if (!isActiveSession(adminId, generation)) return;
    scheduleCredential(adminId, generation, nextRetryDelay());
  });
  if (MQTT_CONFIG.enabled) {
    openMqttSession(adminId, generation).catch(() => undefined);
  }
  refreshInbox();
}

export {
  mqttClient,
  mqttRuntimeStatus,
  mqttRuntimeHint,
  type MqttRuntimeStatus,
} from './mqtt-client';
