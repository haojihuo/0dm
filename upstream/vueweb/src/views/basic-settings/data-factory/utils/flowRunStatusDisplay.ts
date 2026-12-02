export type FlowRunStatusTagType = 'success' | 'info' | 'warning' | 'danger';

/**
 * 将 `df_flow_runs.status` 等后端枚举转为中文标签 + Tag 类型，用于列表与详情统一展示。
 */
export function castWarningMessages(summary: unknown): string[] {
  if (!summary || typeof summary !== 'object') return [];
  const raw = (summary as { cast_warnings?: unknown }).cast_warnings;
  if (!Array.isArray(raw)) return [];
  const messages: string[] = [];
  for (const item of raw) {
    if (!item || typeof item !== 'object') continue;
    const message = String((item as { message?: unknown }).message ?? '').trim();
    if (message) messages.push(message);
  }
  return messages;
}

export function getRunStatusDisplay(
  status: unknown,
  summary?: unknown,
): {
  label: string;
  type: FlowRunStatusTagType;
} {
  const raw = String(status ?? '')
    .trim()
    .toLowerCase();
  if (raw === '') return { label: '-', type: 'info' };
  if (raw === 'success' && castWarningMessages(summary).length > 0) {
    return { label: '成功（有警告）', type: 'warning' };
  }

  const map: Record<string, { label: string; type: FlowRunStatusTagType }> = {
    success: { label: '成功', type: 'success' },
    failed: { label: '失败', type: 'danger' },
    running: { label: '运行中', type: 'warning' },
    pending: { label: '待执行', type: 'info' },
    cancelled: { label: '已取消', type: 'info' },
  };

  if (map[raw]) return map[raw];

  return { label: String(status).trim() || '-', type: 'info' };
}
