import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/** 审批流版本状态（仅三种）：draft=设计中、active=启用中、history=历史 */
export type ApprovalFlowStatus = 'draft' | 'active' | 'history';

/** 流程结构（节点由设计器定义，这里不约束具体节点形状） */
export interface ApprovalFlowPayload {
  nodes: unknown[];
  [key: string]: unknown;
}

/** 审批流版本（列表项，不含流程结构） */
export interface ApprovalFlowVersion {
  id: number;
  system_id: number;
  column_id: number;
  version: number;
  status: ApprovalFlowStatus;
  node_count: number;
  created_by: number;
  published_by: number | null;
  published_at: string | null;
  created_at: string | null;
  updated_at: string | null;
  /** 该版本下未完结（审批中/挂起）的实例数，大于 0 时不可删除；仅版本列表返回 */
  running_instance_count?: number;
}

/** 版本详情（含流程结构） */
export interface ApprovalFlowDetail extends ApprovalFlowVersion {
  flow: ApprovalFlowPayload;
}

/** 当前版本：该栏目从未配置时 id 为 null、flow 为空流程 */
export type ApprovalFlowCurrent = Partial<ApprovalFlowVersion> & {
  id: number | null;
  flow: ApprovalFlowPayload;
};

function headers(): Record<string, string> {
  const h: Record<string, string> = { 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) h.Authorization = Authorization;
  return h;
}

function apiUrl(path = ''): string {
  return `${getServiceBaseURL()}/api/v1/approval-flows${path}`;
}

/** GET /api/v1/approval-flows 版本列表（按版本号倒序） */
export async function fetchApprovalFlowVersions(
  systemId: number,
  columnId: number,
): Promise<ApprovalFlowVersion[]> {
  const res = await axios.get<{ items: ApprovalFlowVersion[] }>(apiUrl(), {
    params: { system_id: systemId, column_id: columnId },
    headers: headers(),
  });
  return res.data?.items ?? [];
}

/** GET /api/v1/approval-flows/current 进入设计器时取当前应打开的版本 */
export async function fetchCurrentApprovalFlow(
  systemId: number,
  columnId: number,
): Promise<ApprovalFlowCurrent> {
  const res = await axios.get<ApprovalFlowCurrent>(apiUrl('/current'), {
    params: { system_id: systemId, column_id: columnId },
    headers: headers(),
  });
  return res.data;
}

/** GET /api/v1/approval-flows/{id} 版本详情（含流程结构） */
export async function fetchApprovalFlowVersion(
  id: number,
  systemId: number,
): Promise<ApprovalFlowDetail> {
  const res = await axios.get<ApprovalFlowDetail>(apiUrl(`/${id}`), {
    params: { system_id: systemId },
    headers: headers(),
  });
  return res.data;
}

/** POST /api/v1/approval-flows 保存流程结构（设计中版本） */
export async function saveApprovalFlow(input: {
  systemId: number;
  columnId: number;
  /** 指定版本 id；不传则更新现有设计中版本，没有则新建版本 */
  id?: number | null;
  flow: ApprovalFlowPayload;
}): Promise<ApprovalFlowDetail> {
  const body: Record<string, unknown> = {
    system_id: input.systemId,
    column_id: input.columnId,
    flow: input.flow,
  };
  if (input.id) body.id = input.id;

  const res = await axios.post<ApprovalFlowDetail>(apiUrl(), body, { headers: headers() });
  return res.data;
}

/** POST /api/v1/approval-flows/versions 新增版本（可从指定版本复制） */
export async function createApprovalFlowVersion(input: {
  systemId: number;
  columnId: number;
  copyFromId?: number | null;
}): Promise<ApprovalFlowDetail> {
  const body: Record<string, unknown> = {
    system_id: input.systemId,
    column_id: input.columnId,
  };
  if (input.copyFromId) body.copy_from_id = input.copyFromId;

  const res = await axios.post<ApprovalFlowDetail>(apiUrl('/versions'), body, {
    headers: headers(),
  });
  return res.data;
}

/** POST /api/v1/approval-flows/{id}/enable 启用该版本（原启用版本降为历史） */
export async function enableApprovalFlow(
  id: number,
  systemId: number,
): Promise<ApprovalFlowDetail> {
  const res = await axios.post<ApprovalFlowDetail>(
    apiUrl(`/${id}/enable`),
    { system_id: systemId },
    { headers: headers() },
  );
  return res.data;
}

/** DELETE /api/v1/approval-flows/{id} 删除版本（启用中的版本不可删除） */
export async function deleteApprovalFlowVersion(id: number, systemId: number): Promise<void> {
  await axios.delete(apiUrl(`/${id}`), {
    params: { system_id: systemId },
    headers: headers(),
  });
}

const HTTP_MESSAGES: Record<number, string> = {
  401: '未登录或登录已过期，请重新登录',
  404: '审批流版本不存在',
  500: '服务器内部错误，请稍后重试',
  501: '后端未启用 remote 模式（atomic.mode），审批流接口不可用',
  503: '租户库未就绪或 workflow-service 不可用，请联系管理员',
};

export function extractApprovalFlowErrorMessage(error: unknown): string {
  const err = error as {
    response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } };
    message?: string;
  };
  const data = err?.response?.data;
  if (data?.errors) {
    const first = Object.values(data.errors).flat()[0];
    if (first) return first;
  }
  const status = err?.response?.status;
  if (status !== undefined && HTTP_MESSAGES[status]) return HTTP_MESSAGES[status];
  if (data?.message) return data.message;
  return err?.message || '请求失败';
}
