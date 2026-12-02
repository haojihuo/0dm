/** 只允许订本人的单层主题，拒绝通配和多级路径 */
const OWN_ADMIN_PUSH_TOPIC = /^admin\/push\/[A-Za-z0-9_-]+$/;
const WS_BROKER_URL = /^wss?:\/\/\S+$/i;

export interface MqttSubscribeToken {
  username: string;
  password: string;
  /** 秒 */
  expiresIn: number;
  topic: string;
  /** 空字符串表示响应没给地址，调用方改用环境变量 */
  url: string;
}

function readText(value: unknown): string {
  if (typeof value === 'string') return value.trim();
  if (typeof value === 'number' && Number.isFinite(value)) return String(value);
  return '';
}

function readExpiresIn(value: unknown): number {
  const parsed = typeof value === 'number' ? value : Number(readText(value));
  if (!Number.isFinite(parsed) || parsed <= 0) return 0;
  return Math.floor(parsed);
}

/**
 * 解析 `Api.mymqtttoken` 成功体里的 data。
 * 主题必须是 `admin/push/{adminid}`，不接受 `#` / `+`。
 */
export function parseMqttSubscribeToken(raw: unknown): MqttSubscribeToken | null {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return null;
  const obj = raw as Record<string, unknown>;
  const username = readText(obj.username);
  const password = readText(obj.password);
  const topic = readText(obj.topic);
  const expiresIn = readExpiresIn(obj.expiresin ?? obj.expiresIn);
  if (!username || !password || !topic || !OWN_ADMIN_PUSH_TOPIC.test(topic) || expiresIn <= 0) {
    return null;
  }
  const urlRaw = readText(obj.url);
  return {
    username,
    password,
    expiresIn,
    topic,
    url: WS_BROKER_URL.test(urlRaw) ? urlRaw : '',
  };
}

/** 过期前再签一次。长有效期提前 1 分钟，短有效期提前一半。 */
export function mqttCredentialRefreshDelayMs(expiresInSec: number): number {
  const ttlMs = Math.floor(expiresInSec) * 1000;
  if (ttlMs <= 10_000) return Math.max(500, Math.floor(ttlMs * 0.5));
  const lead = Math.min(60_000, Math.floor(ttlMs * 0.2));
  return ttlMs - lead;
}
