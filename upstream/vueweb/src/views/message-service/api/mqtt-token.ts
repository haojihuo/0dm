/**
 * 登录后向 crontab 要一把短期订阅凭证。
 * adminid 由服务端从登录用户决定，请求体不传 adminid / cid。
 */
import {
  type MqttSubscribeToken,
  parseMqttSubscribeToken,
} from '../modules/mqtt/mqtt-subscribe-token';
import { type CrontabResponse, crontabRequest, getCrontabBaseURL } from './crontab';

export type { MqttSubscribeToken };

export async function fetchMyMqttToken(): Promise<CrontabResponse<MqttSubscribeToken>> {
  let base: string;
  try {
    base = getCrontabBaseURL();
  } catch (err) {
    return { data: null, error: err instanceof Error ? err : new Error(String(err)) };
  }

  const res = await crontabRequest<unknown>({
    url: `${base}/Api.mymqtttoken`,
    method: 'post',
    data: {},
    headers: { 'Content-Type': 'application/json' },
  });
  if (res.error) return { data: null, error: res.error };

  const token = parseMqttSubscribeToken(res.data);
  if (!token) {
    return { data: null, error: new Error('订阅凭证无效') };
  }
  return { data: token, error: null };
}
