/**
 * 获取后端服务 base URL（`VITE_API_BASE_URL`）
 */
export function getServiceBaseURL() {
  return import.meta.env.VITE_API_BASE_URL || 'http://103.236.97.28:8061';
}
