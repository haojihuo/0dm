import { getCloudWebBaseUrl } from '@/utils/core/config.js'

/**
 * 消息「跳转处理」在 PC 浏览器打开的完整地址。
 * 相对路径（如 /basic-settings/cube-system）拼 CLOUD_WEB_BASE_URL。
 */
export function resolvePcWebUrl(pathOrUrl) {
	const raw = String(pathOrUrl || '').trim()
	if (!raw) return ''
	if (/^https?:\/\//i.test(raw)) return raw
	if (/^(javascript|data|blob):/i.test(raw)) return ''

	const base = String(getCloudWebBaseUrl() || '').replace(/\/+$/, '')
	if (!base) return raw

	if (raw.startsWith('/')) return `${base}${raw}`
	return `${base}/${raw}`
}
