/** AI 后端（模板 / chat）独立 baseURL，不与主业务 VITE_API_BASE_URL 混用 */
// const DEFAULT_AI_API_BASE_URL = 'http://127.0.0.1:5006';
const DEFAULT_AI_API_BASE_URL = 'http://103.236.97.28:5005';

export function getAiApiBaseURL(): string {
  const fromAiEnv = import.meta.env.VITE_AI_API_BASE_URL;
  if (typeof fromAiEnv === 'string' && fromAiEnv.trim()) {
    return fromAiEnv.trim().replace(/\/$/, '');
  }

  const fromLegacyLlmEnv = import.meta.env.VITE_LLM_CUSTOMER_SERVICE_URL;
  if (typeof fromLegacyLlmEnv === 'string' && fromLegacyLlmEnv.trim()) {
    return fromLegacyLlmEnv.trim().replace(/\/$/, '');
  }

  return DEFAULT_AI_API_BASE_URL;
}
