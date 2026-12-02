import { type Ref, ref } from 'vue';
import mqtt, { type IClientOptions, type MqttClient as MqttJsClient } from 'mqtt';
import { handleMqttMessage } from './mqtt-handler';

/**
 * 浏览器站内信：登录后用短期凭证连 WSS，只订阅接口返回的 `admin/push/{adminid}`。
 * 这里只订阅，不发布。TCP 1883 仅服务端。
 */
function readEnv(key: string, fallback = ''): string {
  const value = import.meta.env[key];
  return typeof value === 'string' ? value.trim() : fallback;
}

function isMqttEnabled(): boolean {
  const raw = readEnv('VITE_MQTT_ENABLED', 'false').toLowerCase();
  return raw === 'true' || raw === '1';
}

/** 仅开发环境打日志，线上控制台保持干净 */
function mqttDevLog(level: 'log' | 'warn' | 'error', ...args: unknown[]): void {
  if (!import.meta.env.DEV) return;
  // eslint-disable-next-line no-console
  console[level](...args);
}

/** 供铃铛 / 消息中心展示轻量状态，不弹骚扰 Toast */
export type MqttRuntimeStatus = 'disabled' | 'connecting' | 'connected' | 'error' | 'offline';

/** 未发起 connect 前不要显示 connecting（审查 P2-UX-01） */
export const mqttRuntimeStatus: Ref<MqttRuntimeStatus> = ref(
  isMqttEnabled() ? 'offline' : 'disabled',
);

function setMqttRuntimeStatus(next: MqttRuntimeStatus) {
  mqttRuntimeStatus.value = next;
}

export function mqttRuntimeHint(status: MqttRuntimeStatus = mqttRuntimeStatus.value): string {
  switch (status) {
    case 'disabled':
      return '新消息提醒未开启';
    case 'connecting':
      return '正在连接…';
    case 'connected':
      return '';
    case 'error':
      return '暂时无法接收新消息提醒，可稍后刷新重试';
    case 'offline':
      return '未连接，登录后将自动重试';
    default:
      return '';
  }
}

export const MQTT_CONFIG = {
  get enabled() {
    return isMqttEnabled();
  },
  get url() {
    return readEnv('VITE_MQTT_URL', 'wss://crontab.jdyclouds.com/mqtt');
  },
};

/** 正在向服务端要凭证，尚未建连 */
export function markMqttConnecting(): void {
  if (!MQTT_CONFIG.enabled) {
    setMqttRuntimeStatus('disabled');
    return;
  }
  if (mqttRuntimeStatus.value !== 'connected') {
    setMqttRuntimeStatus('connecting');
  }
}

export interface MqttBrokerSession {
  url: string;
  username: string;
  password: string;
  topic: string;
}

const OWN_ADMIN_PUSH_TOPIC = /^admin\/push\/[A-Za-z0-9_-]+$/;

function isMqttAuthError(error: unknown): boolean {
  const text = error instanceof Error ? error.message : String(error ?? '');
  return /not authorized|not authorised|bad user ?name or password/i.test(text);
}

function createClientId(): string {
  return `message-service_${Date.now()}_${Math.random().toString(36).slice(2, 8)}`;
}

/** apidoc：adminid 仅字母、数字、下划线、连字符 */
export function sanitizeAdminPushId(userId: string): string {
  return userId.trim().replace(/[^a-zA-Z0-9_-]/g, '');
}

function sessionFingerprint(session: MqttBrokerSession): string {
  return `${session.url}\n${session.username}\n${session.password}\n${session.topic}`;
}

export class MqttClient {
  private client: MqttJsClient | null = null;
  private pendingTopic: string | null = null;
  private subscribedTopic: string | null = null;
  private fingerprint = '';
  /** 主动断开时忽略后续 error，避免退出后又去续签 */
  private closing = false;
  /** 连接成功（含重连）时回调；后写覆盖前写，避免重复 init 叠多层 */
  private onConnectedHook: (() => void) | null = null;
  private onAuthFailureHook: (() => void) | null = null;

  onConnected(hook: () => void): void {
    this.onConnectedHook = hook;
  }

  onAuthFailure(hook: () => void): void {
    this.onAuthFailureHook = hook;
  }

  /** 凭证拿不到且当前没有可用连接 */
  markUnavailable(): void {
    this.closing = true;
    this.pendingTopic = null;
    this.fingerprint = '';
    this.destroyClient();
    setMqttRuntimeStatus(MQTT_CONFIG.enabled ? 'error' : 'disabled');
  }

  connect(session: MqttBrokerSession): void {
    if (!MQTT_CONFIG.enabled) {
      setMqttRuntimeStatus('disabled');
      return;
    }
    const url = session.url.trim();
    const topic = session.topic.trim();
    if (
      !/^wss?:\/\//i.test(url) ||
      !session.username ||
      !session.password ||
      !OWN_ADMIN_PUSH_TOPIC.test(topic)
    ) {
      mqttDevLog('warn', '[mqtt] 订阅凭证不完整，跳过连接');
      this.markUnavailable();
      return;
    }

    const next: MqttBrokerSession = {
      url,
      username: session.username,
      password: session.password,
      topic,
    };
    this.pendingTopic = topic;
    const nextFingerprint = sessionFingerprint(next);
    if (this.client && this.fingerprint === nextFingerprint) {
      this.subscribePending();
      return;
    }

    this.closing = true;
    this.destroyClient();
    this.closing = false;
    this.fingerprint = nextFingerprint;
    setMqttRuntimeStatus('connecting');

    const options: IClientOptions = {
      clientId: createClientId(),
      username: next.username,
      password: next.password,
      reconnectPeriod: 5000,
      clean: true,
    };
    const client = mqtt.connect(url, options);
    this.client = client;

    client.on('connect', () => {
      if (this.client !== client || this.closing) return;
      mqttDevLog('log', '[mqtt] connected', url);
      setMqttRuntimeStatus('connected');
      this.subscribePending();
      // 重连后补拉收件箱：MQTT qos0 离线会丢推送，站内信以列表接口为准
      try {
        this.onConnectedHook?.();
      } catch {
        /* ignore */
      }
    });

    client.on('reconnect', () => {
      if (this.client !== client || this.closing) return;
      mqttDevLog('log', '[mqtt] reconnecting');
      setMqttRuntimeStatus('connecting');
    });

    client.on('error', (error) => {
      if (this.client !== client || this.closing) return;
      mqttDevLog('error', '[mqtt] error', error);
      if (isMqttAuthError(error)) {
        this.rejectUnauthorized(client);
        return;
      }
      setMqttRuntimeStatus('error');
    });

    client.on('offline', () => {
      if (this.client !== client || this.closing) return;
      mqttDevLog('log', '[mqtt] offline');
      setMqttRuntimeStatus('offline');
    });

    client.on('message', (receivedTopic, payload) => {
      if (this.client !== client || this.closing) return;
      handleMqttMessage(payload, receivedTopic, this.pendingTopic);
    });
  }

  disconnect(): void {
    this.closing = true;
    this.pendingTopic = null;
    this.fingerprint = '';
    this.onAuthFailureHook = null;
    this.destroyClient();
    setMqttRuntimeStatus(MQTT_CONFIG.enabled ? 'offline' : 'disabled');
  }

  private rejectUnauthorized(client: MqttJsClient): void {
    if (this.client !== client || this.closing) return;
    this.closing = true;
    this.fingerprint = '';
    this.destroyClient();
    setMqttRuntimeStatus('error');
    try {
      this.onAuthFailureHook?.();
    } catch {
      /* ignore */
    }
  }

  private destroyClient(): void {
    const current = this.client;
    this.client = null;
    this.subscribedTopic = null;
    if (!current) return;
    current.removeAllListeners();
    current.end(true);
  }

  private subscribePending(): void {
    const client = this.client;
    if (!client || !this.pendingTopic) return;
    const topic = this.pendingTopic;
    if (!OWN_ADMIN_PUSH_TOPIC.test(topic)) {
      this.rejectUnauthorized(client);
      return;
    }

    if (this.subscribedTopic && this.subscribedTopic !== topic) {
      client.unsubscribe(this.subscribedTopic, (err) => {
        if (err) mqttDevLog('warn', '[mqtt] unsubscribe failed', this.subscribedTopic, err);
      });
      this.subscribedTopic = null;
    }

    client.subscribe(topic, { qos: 0 }, (err) => {
      if (this.client !== client) return;
      if (err) {
        mqttDevLog('error', '[mqtt] subscribe failed', topic, err);
        this.rejectUnauthorized(client);
        return;
      }
      this.subscribedTopic = topic;
      mqttDevLog('log', '[mqtt] subscribed', topic);
    });
  }
}

export const mqttClient = new MqttClient();
